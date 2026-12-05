<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * v15: Feature flag management for platform admin + agency admin.
 *
 * Platform admin can set flags on any agency.
 * Agency admin can VIEW their own flags but not change them.
 */
final class FeatureFlagController extends Controller
{
    /**
     * Catalog of features that can be flagged. Add new ones here as
     * we ship features that should be gateable.
     */
    /* THE CATALOG IS THE CONTRACT (rewritten 2026-09-17).
     *
     * The v15 list below had fourteen entries and the portal has since grown to 134
     * screens, so most of what an agency can be sold could not be switched off, and
     * several of the entries named things that no longer exist under those words.
     * Anthony: "feature flags section make sure this is updated with the current
     * options and the wiring works".
     *
     * `hashes` is the new part and the load-bearing one: the portal screens a feature
     * owns. The shell hides those nav items when the flag is off, and it is what makes a
     * flag testable — switch it off, and you can SEE which screens went. A flag with no
     * hashes gates an API or a behaviour rather than a screen, and says so.
     *
     * Every original key is kept with its original meaning. A stored flag is a decision
     * somebody made about a paying agency; renaming a key silently re-enables whatever
     * it used to switch off.
     *
     * DEFAULT IS ON. An absent flag means allowed — see CheckFeatureFlag. Adding a
     * feature here therefore changes nothing for anybody until it is explicitly
     * switched off for an agency.
     */
    public const FEATURES = [
        // ── Daily care ────────────────────────────────────────────────────────────
        'lesson_plans'      => ['label' => 'Lesson plans & curriculum',    'plan_min' => 'starter',    'group' => 'Daily care',
            'hashes' => ['lesson-plans', 'curriculum', 'hdlh-gaps', 'play-spark']],   // + Play Spark: the weekly plan lives in it (2026-11-24)
        'observations'      => ['label' => 'Observations & portfolios',    'plan_min' => 'starter',    'group' => 'Daily care',
            'hashes' => ['observations', 'photos', 'videos', 'photo-tagging', 'observation-new', 'portfolio', 'milestones']],
        'daily_log'         => ['label' => 'Daily log & care records',     'plan_min' => 'free',       'group' => 'Daily care',
            'hashes' => ['care-log', 'menu']],
        'attendance'        => ['label' => 'Check-in, attendance & ratios', 'plan_min' => 'free',      'group' => 'Daily care',
            'hashes' => ['checkin', 'attendance-pattern', 'room-ratios', 'late-pickups', 'late-events']],
        'field_trips'       => ['label' => 'Walks, field trips & GPS',     'plan_min' => 'starter',    'group' => 'Daily care',
            'hashes' => ['field-trips', 'trip-gps', 'bus-routes', 'zones', 'walks', 'walk']],   // + Walk Watch: the parent and educator tiles (2026-11-26)
        'conferences'       => ['label' => 'Parent conferences',           'plan_min' => 'starter',    'group' => 'Daily care',
            'hashes' => ['conferences']],

        // ── Health & safety ───────────────────────────────────────────────────────
        'immunizations'     => ['label' => 'Immunization tracking',        'plan_min' => 'starter',    'group' => 'Health & safety',
            'hashes' => ['immunizations', 'immun-schedule']],
        'medications'       => ['label' => 'Medication administration',    'plan_min' => 'starter',    'group' => 'Health & safety',
            'hashes' => ['medications']],
        'incidents'         => ['label' => 'Incident reporting',           'plan_min' => 'free',       'group' => 'Health & safety',
            'hashes' => ['incidents']],
        'allergy_alerts'    => ['label' => 'Allergy alerts',               'plan_min' => 'free',       'group' => 'Health & safety',
            'hashes' => ['allergy-alerts']],
        'wellness'          => ['label' => 'Wellness screening & digest',  'plan_min' => 'starter',    'group' => 'Health & safety',
            'hashes' => ['wellness-digest', 'wellness']],

        // ── Family engagement ─────────────────────────────────────────────────────
        'chat'              => ['label' => 'Parent ↔ provider messaging',  'plan_min' => 'free',       'group' => 'Family engagement',
            'hashes' => ['chat', 'messages']],
        'announcements'     => ['label' => 'Announcements & news',         'plan_min' => 'free',       'group' => 'Family engagement',
            'hashes' => ['announcements']],
        'push_notifications' => ['label' => 'Push notifications',          'plan_min' => 'free',       'group' => 'Family engagement',
            'hashes' => []],   // no screen — gates the push transport itself
        'awards'            => ['label' => 'Child awards & certificates',  'plan_min' => 'starter',    'group' => 'Family engagement',
            'hashes' => ['awards']],
        'parent_feedback'   => ['label' => 'Parent feedback & NPS',        'plan_min' => 'starter',    'group' => 'Family engagement',
            'hashes' => ['parent-feedback', 'nps']],
        'sms'               => ['label' => 'SMS & voice, Safe Arrival & phone line',    'plan_min' => 'addon',      'group' => 'Family engagement',
            'hashes' => ['sms', 'sms-settings', 'safe-arrival']],   // + Safe Arrival (2026-11-26)

        // ── Staff ─────────────────────────────────────────────────────────────────
        'staff_scheduling'  => ['label' => 'Staff scheduling',             'plan_min' => 'starter',    'group' => 'Staff',
            'hashes' => ['schedule', 'staff-calendar', 'substitutes', 'cover-requests', 'room-rotations', 'educator-rooms']],   // + cover-requests: a substitute taking open cover (2026-11-28)
        'timesheets'        => ['label' => 'Time clock & timesheets',      'plan_min' => 'starter',    'group' => 'Staff',
            'hashes' => ['timesheets', 'time-clock', 'time-off']],
        'payroll'           => ['label' => 'Payroll documents & payslips', 'plan_min' => 'growth',     'group' => 'Staff',
            'hashes' => ['payroll', 'payroll-settings', 'my-pay', 'payroll-report']],
        'certifications'    => ['label' => 'Certifications & background checks', 'plan_min' => 'starter', 'group' => 'Staff',
            'hashes' => ['certifications', 'background-checks', 'my-certificates']],
        /* KIDDIETRAC HR (2026-11-27): an add-on on every plan. Time off, scheduling, timesheets, certifications and
           payroll stay in the plans; this adds leave balances, the employee file and the absence report. */
        'hr'                => ['label' => 'KiddieTrac HR — leave, employee files, hiring, onboarding, reviews & courses', 'plan_min' => 'addon', 'group' => 'Staff',
            'hashes' => ['hr', 'my-hr', 'hr-people', 'hr-hiring', 'hr-performance', 'hr-safety', 'hr-documents', 'hr-reports', 'hr-settings',
                'hr-time-off', 'hr-rota', 'hr-timesheets', 'hr-payroll', 'adp']],   // + Settings -> ADP (2026-12-05)   // + My HR (phase 2); + the Human Resources entries and HR-only twins (nav restructure, 2026-11-27)
        'tasks'             => ['label' => 'Task assignment',              'plan_min' => 'free',       'group' => 'Staff',
            'hashes' => ['tasks', 'my-tasks']],
        'home_visits'       => ['label' => 'Home visits & inspection forms', 'plan_min' => 'starter',  'group' => 'Staff',
            'hashes' => ['home-visits', 'home-visit-reports', 'new-home-visit', 'hcc-forms', 'inspection',
                'edit-home-visit', 'home-visit-view', 'inspection-forms', 'inspection-form', 'hcc-form-view']],

        // ── Billing & payments ────────────────────────────────────────────────────
        'billing'           => ['label' => 'Invoicing & billing',          'plan_min' => 'starter',    'group' => 'Billing & payments',
            'hashes' => ['billing', 'bulk-invoices', 'billing-schedule', 'billing-settings',
                'payment-plans', 'tuition-increases', 'refunds', 'account-ledgers', 'tuition-plans', 'vacation-holds',
                'billing-setup', 'sibling-discounts', 'etransfer-requests']],
        'autopay'           => ['label' => 'Card & bank autopay',          'plan_min' => 'growth',     'group' => 'Billing & payments',
            'hashes' => ['payment-providers', 'payment-run', 'autopay', 'autopay-card', 'ach-pay']],   // + the parent autopay screens (2026-11-26)
        'expenses'          => ['label' => 'Expenses, suppliers & POs',    'plan_min' => 'growth',     'group' => 'Billing & payments',
            'hashes' => ['expenses']],
        'accounting_sync'   => ['label' => 'Accounting: QuickBooks, Xero & Sage', 'plan_min' => 'growth',   'group' => 'Billing & payments',
            'hashes' => ['external-billing', 'quickbooks', 'xero', 'sage']],
        'white_label'       => ['label' => 'White-label branding & site',  'plan_min' => 'addon',      'group' => 'Billing & payments',
            'hashes' => ['admin-branding']],

        // ── Compliance & reporting ────────────────────────────────────────────────
        'forms'             => ['label' => 'Forms, e-signatures & documents', 'plan_min' => 'starter', 'group' => 'Compliance & reporting',
            'hashes' => ['forms', 'forms-manager', 'my-forms', 'edocuments', 'signed-docs',
                'doc-workflows', 'document-templates']],
        'compliance'        => ['label' => 'Compliance dashboard',         'plan_min' => 'starter',    'group' => 'Compliance & reporting',
            'hashes' => ['compliance']],
        'cwelcc_reporting'  => ['label' => 'CWELCC & CACFP reporting',     'plan_min' => 'starter',    'group' => 'Compliance & reporting',
            'hashes' => ['cwelcc', 'cacfp', 'subsidy-roa', 'workforce-funding']],
        'reports'           => ['label' => 'Reports & scheduled exports',  'plan_min' => 'starter',    'group' => 'Compliance & reporting',
            'hashes' => ['reports']],
        'audit_log'         => ['label' => 'Audit log',                    'plan_min' => 'starter',    'group' => 'Compliance & reporting',
            'hashes' => ['audit-logs']],
        'data_retention'    => ['label' => 'Data retention & archiving',   'plan_min' => 'growth',     'group' => 'Compliance & reporting',
            'hashes' => ['data-retention']],

        // ── Growth ────────────────────────────────────────────────────────────────
        'waitlist'          => ['label' => 'Waitlist',                     'plan_min' => 'starter',    'group' => 'Growth',
            'hashes' => ['synced-waitlist', 'waitlist']],
        'tours'             => ['label' => 'Tours & enquiries',            'plan_min' => 'starter',    'group' => 'Growth',
            'hashes' => ['tours']],
        'marketing'         => ['label' => 'Marketing & drip campaigns',   'plan_min' => 'growth',     'group' => 'Growth',
            'hashes' => ['marketing-campaigns', 'drip-campaigns']],
        /* The hashes here were checked against the nav the portal actually builds, not
           guessed from the names: `sales-plans`, `sales-lead` and `sales-chat` are real
           screens and `sales-invoices` belongs to the platform's own billing. Testing on
           Test Agency is what caught it — the flag was off and the menu still had six
           sales items in it. */
        'sales_crm'         => ['label' => 'Enquiries & enrolment pipeline', 'plan_min' => 'growth',   'group' => 'Growth',
            'hashes' => ['reenrollment', 'renewals']],
        'analytics'         => ['label' => 'Analytics & forecasting',      'plan_min' => 'enterprise', 'group' => 'Growth',
            'hashes' => ['forecast', 'engagement', 'anomalies', 'retention', 'trends']],   // + the parent's Trends tile (analytics/trends) (2026-11-26)
        /* THE AI BUNDLE (2026-10-28, KT-ADD-0006, $25/month): no plan includes it - Anthony: "bundle required on every
           plan". Everything AI hangs off this key: the routes below in EnforcePlanFeatures, and App\Support\AiBundle
           for the AI inside shared endpoints and nightly jobs (parent end-of-day note, day story, photo tagging). */
        'ai_tools'          => ['label' => 'AI Bundle — summaries, writing help & report cards', 'plan_min' => 'addon', 'group' => 'Growth',
            'hashes' => ['ai-churn', 'ai-docs', 'report-cards', 'digest-status', 'lesson-plans-ai', 'photo-tagging', 'lesson-plan-new']],   // Play Spark's AI tabs: hidden in the screen, refused by the API (2026-11-24)

        // ── Platform ──────────────────────────────────────────────────────────────
        'multi_centre'      => ['label' => 'Multiple centres per agency',  'plan_min' => 'starter',    'group' => 'Platform',
            'hashes' => ['admin-centres']],
        'mrr_dashboard'     => ['label' => 'MRR / billing dashboard',      'plan_min' => 'enterprise', 'group' => 'Platform',
            'hashes' => ['admin-mrr']],
    ];

    /**
     * Plan tiers (informational — actual gating is per-flag).
     */
    public const PLANS = [
        'free'       => ['label' => 'Free',       'monthly_cents' => 0],
        'starter'    => ['label' => 'Starter',    'monthly_cents' => 4900],
        'growth'     => ['label' => 'Growth',     'monthly_cents' => 14900],
        'enterprise' => ['label' => 'Enterprise', 'monthly_cents' => 34900],
    ];

    /**
     * GET /api/v1/admin/features/catalog
     * Returns the full catalog of features + plans.
     */
    public function catalog(): JsonResponse
    {
        return response()->json([
            'features' => self::FEATURES,
            'plans'    => self::PLANS,
        ]);
    }

    /**
     * EVERY feature, resolved to a yes/no for one agency. ONE definition, used by the
     * admin screen, the API gate (CheckFeatureFlag) and the portal shell — three places
     * that were each free to disagree about what "off" meant, and a flag that hides a
     * menu but not its endpoint is worse than no flag.
     *
     * Absent means ALLOWED, deliberately: agencies have been using these features for
     * months without a flags row, and a default of "deny" would switch the product off
     * for all of them the moment this shipped.
     *
     * @return array<string,bool>
     */
    public static function effectiveFor(?int $agencyId): array
    {
        $stored = [];
        if ($agencyId) {
            $raw = DB::table('agencies')->where('id', $agencyId)->value('feature_flags');
            if ($raw) {
                try { $stored = json_decode((string) $raw, true) ?: []; } catch (\Throwable $e) { $stored = []; }
            }
        }

        /* LICENSED AGENCIES FOLLOW THEIR LICENCE (2026-10-24, App\Support\Licences): the plan level
           (each feature's plan_min) plus add-ons, explicit On/Off still winning. An agency with
           no licence keeps the old rule exactly: on unless switched off. */
        if ($agencyId && \App\Support\Licences::managed($agencyId)) {
            return \App\Support\Licences::effectiveFlags($agencyId, self::FEATURES, $stored);
        }

        $out = [];
        foreach (self::FEATURES as $key => $meta) {
            $out[$key] = array_key_exists($key, $stored) ? (bool) $stored[$key] : true;
        }

        return $out;
    }

    /**
     * The nav hashes an agency may NOT see, from the same source of truth.
     *
     * The shell asks for this rather than reimplementing the catalog in JavaScript —
     * a second copy of the mapping is a second thing to forget when a screen is added.
     *
     * @return list<string>
     */
    /** Features that are KiddieTrac's own tools, never an agency's: a superadmin always has them (2026-10-25). */
    public const PLATFORM_WIDE = ['mrr_dashboard'];

    /** The staff roles that have Play Spark (2026-11-30, Anthony: not home visitors). Parents have Play at home. The
     *  provider/play-spark routes carry the same four (routes/api.php). */
    public const PLAY_SPARK_STAFF = ['educator', 'centre_director', 'agency_admin', 'platform_admin'];

    public static function hiddenHashesFor(?int $agencyId, bool $platformAdmin = false, ?array $roles = null): array
    {
        $hidden = [];
        foreach (self::effectiveFor($agencyId) as $key => $on) {
            if ($on || ($platformAdmin && in_array($key, self::PLATFORM_WIDE, true))) {
                continue;
            }
            foreach (self::FEATURES[$key]['hashes'] ?? [] as $h) {
                $hidden[] = $h;
            }
        }

        /* Play Spark is the weekly plan AND the AI play ideas (2026-11-24). With lesson plans off but the AI Bundle
           on it still has its AI tabs, so it stays. */
        $eff = self::effectiveFor($agencyId);
        if (empty($eff['lesson_plans']) && ! empty($eff['ai_tools'])) {
            $hidden = array_values(array_diff($hidden, ['play-spark']));
        }

        /* A PARENT'S PLAY SPARK ("Play at home") IS AI BUNDLE ONLY (2026-11-26, moved here from app-v2-shell.js
           aiOnlyHidden so the server's list is the one answer). For staff it also holds the weekly plan, so it
           stays for them; for a parent with no Play Spark staff role it goes without the AI Bundle LICENCE
           (AiBundle::licensed - Play at home shows saved ideas and pictures, no AI call, so AI switched off keeps it).
           Home visitors have no Play Spark at all since 2026-11-30 (Anthony). That is their ROLE, not the plan, so it
           is not listed here (hidden_screens would tell them "Not included in this plan"): the shell registers no
           screen for them and the API refuses them (routes/api.php). */
        if ($roles && in_array('guardian', $roles, true) && ! array_intersect($roles, self::PLAY_SPARK_STAFF) && ! in_array('play-spark', $hidden, true)
            && ! rescue(fn () => \App\Support\AiBundle::licensed($agencyId), true, false)) {
            $hidden[] = 'play-spark';
        }

        return array_values(array_unique($hidden));
    }

    /**
     * GET /api/v1/admin/agencies/{id}/features
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $agency = DB::table('agencies')->where('id', $id)->first();
        if (! $agency) return response()->json(['message' => 'Agency not found'], 404);

        $this->authorizeAccess($request, $agency);

        $flags = [];
        if (! empty($agency->feature_flags)) {
            $flags = json_decode($agency->feature_flags, true) ?: [];
        }

        // Compute effective flags: every feature in catalog gets an explicit value
        // (either from DB or defaulted to "on" because unset = allow)
        $effective = [];
        foreach (self::FEATURES as $key => $meta) {
            $effective[$key] = array_key_exists($key, $flags) ? (bool) $flags[$key] : true;
        }

        // Raw flags as stored (for the admin UI's "Auto / On / Off" tri-state)
        $rawFlags = $flags;

        return response()->json([
            'agency_id'   => $agency->id,
            'plan_code'   => $agency->plan_code ?? 'free',
            'plan_amount_cents' => (int) ($agency->plan_amount_cents ?? 0),
            'plan_currency'     => $agency->plan_currency ?? 'CAD',
            'billing_status'    => $agency->billing_status ?? 'trial',
            'billing_starts_at' => $agency->billing_starts_at ?? null,
            'flags'         => $effective,   // effective {feature: bool}
            'region'        => \App\Support\PlatformRegion::forAgency((int) $agency->id),
            'included'      => \App\Support\PlatformRegion::included($effective),
            'feature_flags' => $rawFlags,    // raw {feature: bool} (only explicit ones)
            'catalog'       => self::FEATURES,
            'branding'      => [
                'brand_name'          => $agency->name ?? null,
                'brand_logo_url'      => $agency->brand_logo_url ?? null,
                'brand_primary_color' => $agency->brand_primary_color ?? null,
                'brand_support_email' => $agency->brand_support_email ?? null,
                'brand_bank_info'     => $agency->brand_bank_info ?? null,
                'brand_address'       => $this->agencySetting($agency, 'brand_address'),
                /* THE INVOICE STYLE. It belongs with the logo, the colour and the
                   business address — an invoice's look IS the agency's brand, and
                   Anthony asked for it here rather than buried in a reminders tab:
                   "there should be a drop down to choose invoice style types for brand
                   settings". Served with the catalogue so the screen never keeps its own
                   copy of the options. (2026-09-17) */
                'invoice_template'    => \App\Services\InvoiceDocument::templateFor((int) $agency->id),
                'invoice_templates'   => \App\Services\InvoiceDocument::templates(),
                /* HOW THE NUMBERS THEMSELVES ARE SHAPED. Beside the invoice's look,
                   because a number on an invoice is as much the agency's identity as
                   the logo above it: "invoice numbering naming convention should be
                   definable for each agency ... wire this up under the branding for
                   invoices". Served with the presets and a live sample so the screen
                   never has to guess what a format produces. (2026-09-17) */
                'invoice_number_format'   => \App\Services\InvoiceNumber::config((int) $agency->id)['format'],
                'invoice_number_start'    => \App\Services\InvoiceNumber::config((int) $agency->id)['seq_start'],
                'invoice_number_presets'  => \App\Services\InvoiceNumber::presets(),
                'invoice_number_sample'   => \App\Services\InvoiceNumber::preview((int) $agency->id,
                    \App\Services\InvoiceNumber::config((int) $agency->id)['format']),
                'brand_privacy_url'   => $this->agencySetting($agency, 'brand_privacy_url'),
                'brand_terms_url'     => $this->agencySetting($agency, 'brand_terms_url'),
                'powered_by_visible'  => isset($agency->powered_by_visible) ? (int) $agency->powered_by_visible : 1,
            ],
        ]);
    }

    /* WHAT A FORMAT WOULD PRODUCE, without consuming a number (2026-09-17).

       The Branding screen shows a live sample as you type the format. It is rendered
       HERE rather than in JavaScript so the sample and the real invoice number come out
       of the same class - a second implementation in the browser would drift the moment
       either side gained a token, and the person choosing the format would be shown a
       promise the server does not keep.

       Read-only: InvoiceNumber::preview() touches no counter. A preview that took a
       sequence number would burn one on every keystroke. */
    public function invoiceNumberPreview(Request $request, int $id): JsonResponse
    {
        $agency = DB::table('agencies')->where('id', $id)->first();
        if (! $agency) return response()->json(['message' => 'Agency not found'], 404);
        // The same guard show() uses - this reads an agency's own setting.
        $this->authorizeAccess($request, $agency);

        $format = trim((string) $request->query('format', ''));
        $start = (int) $request->query('start', 0);

        return response()->json([
            'sample' => \App\Services\InvoiceNumber::preview(
                (int) $agency->id,
                $format !== '' ? $format : \App\Services\InvoiceNumber::DEFAULT_FORMAT,
                $start > 0 ? $start : null
            ),
        ]);
    }

    /**
     * Read a free-form branding value stored in the agency's settings JSON
     * (used for fields that have no dedicated column — brand_address,
     * brand_privacy_url, brand_terms_url).
     */
    private function agencySetting($agency, string $key): ?string
    {
        if (empty($agency->settings)) return null;
        $s = json_decode((string) $agency->settings, true);
        return (is_array($s) && !empty($s[$key])) ? (string) $s[$key] : null;
    }

    /**
     * PATCH /api/v1/admin/agencies/{id}/features
     * Body: { flags: { feature_key: bool, ... } }   (partial — merges with existing)
     *       optional: { plan_code, plan_amount_cents, billing_status }
     *
     * Only platform admins can change flags. Agency admins can read but not write.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated'], 401);
        }

        $agency = DB::table('agencies')->where('id', $id)->first();
        if (! $agency) return response()->json(['message' => 'Agency not found'], 404);

        $isPlatform = $this->isPlatformAdmin($user);
        // Only an agency admin of THIS agency changes its branding and invoice settings.
        $isAgencyOwner = $this->holdsRole($user, (int) $agency->id, ['agency_admin']);

        if (! $isPlatform && ! $isAgencyOwner) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            // Platform-admin-only fields
            'flags'             => ['nullable', 'array'],
            'flags.*'           => ['nullable', 'boolean'],
            'feature_flags'     => ['nullable', 'array'],   // alias accepted from new UI
            'feature_flags.*'   => ['nullable', 'boolean'],
            'plan_code'         => ['nullable', 'string', 'in:free,starter,growth,enterprise'],
            'plan_amount_cents' => ['nullable', 'integer', 'min:0'],
            'billing_status'    => ['nullable', 'string', 'in:trial,active,past_due,cancelled'],
            // Agency-owner-editable branding fields
            'brand_logo_url'      => ['nullable', 'string', 'max:500'],
            'brand_primary_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'brand_support_email' => ['nullable', 'email', 'max:255'],
            'brand_bank_info'     => ['nullable', 'string', 'max:2000'],
            'brand_address'       => ['nullable', 'string', 'max:500'],
            'invoice_template'    => ['nullable', 'string', 'in:' . implode(',', array_keys(\App\Services\InvoiceDocument::templates()))],
            /* Free text, because the whole point is that an agency invents its own
               prefix. Bounded and stripped of anything that would break a filename or an
               email subject; unknown {TOKENS} are dropped at render time rather than
               printed raw on a parent's invoice. */
            'invoice_number_format' => ['nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9 _.\\/#{}-]*$/'],
            'invoice_number_start'  => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'brand_privacy_url'   => ['nullable', 'string', 'max:500'],
            'brand_terms_url'     => ['nullable', 'string', 'max:500'],
            'powered_by_visible'  => ['nullable', 'integer', 'in:0,1'],
        ]);

        // A licence-managed agency's billing status comes from its licence (Licences::derivedStatus), never a form.
        if (\App\Support\Licences::managed((int) $id)) unset($data['billing_status']);

        $update = [];

        // ─── Platform-admin-only writes ────────────────────────────
        if ($isPlatform) {
            $flagInput = $data['feature_flags'] ?? $data['flags'] ?? null;
            if (is_array($flagInput)) {
                $existing = [];
                if (! empty($agency->feature_flags)) {
                    $existing = json_decode($agency->feature_flags, true) ?: [];
                }
                // Allow caller to send {} to mean "wipe all overrides" — replace entirely
                // when they sent a complete payload from the UI.
                $existing = [];
                foreach ($flagInput as $k => $v) {
                    if (! array_key_exists($k, self::FEATURES)) continue;
                    $existing[$k] = (bool) $v;
                }
                $update['feature_flags'] = json_encode($existing);
            }

            if (isset($data['plan_code'])) {
                $update['plan_code'] = $data['plan_code'];
                if (! isset($data['plan_amount_cents']) && isset(self::PLANS[$data['plan_code']])) {
                    $update['plan_amount_cents'] = self::PLANS[$data['plan_code']]['monthly_cents'];
                }
            }
            if (isset($data['plan_amount_cents'])) {
                $update['plan_amount_cents'] = $data['plan_amount_cents'];
            }
            if (isset($data['billing_status'])) {
                $update['billing_status'] = $data['billing_status'];
                if ($data['billing_status'] === 'cancelled' && empty($agency->cancelled_at)) {
                    $update['cancelled_at'] = now();
                }
                if ($data['billing_status'] === 'active' && empty($agency->billing_starts_at)) {
                    $update['billing_starts_at'] = \App\Support\AgencyTime::today();
                }
            }
        } else {
            // Agency owner tried to set flag/plan/status fields — silently ignore them
            // but reject the request if those were the ONLY thing they sent (to avoid
            // surprising "Saved" responses with no effect).
            $sentPrivileged = isset($data['flags']) || isset($data['feature_flags'])
                || isset($data['plan_code']) || isset($data['plan_amount_cents'])
                || isset($data['billing_status']);
            if ($sentPrivileged) {
                $brandKeys = ['brand_logo_url','brand_primary_color','brand_support_email','brand_bank_info','brand_address','brand_privacy_url','brand_terms_url','powered_by_visible'];
                $sentBrand = false;
                foreach ($brandKeys as $bk) { if (array_key_exists($bk, $data)) { $sentBrand = true; break; } }
                if (! $sentBrand) {
                    return response()->json(['message' => 'Forbidden — only platform admins can change plans or flags'], 403);
                }
            }
        }

        // ─── Branding fields (both roles) ──────────────────────────
        foreach (['brand_logo_url', 'brand_primary_color', 'brand_support_email', 'brand_bank_info'] as $bk) {
            if (array_key_exists($bk, $data)) {
                $update[$bk] = $data[$bk] !== '' ? $data[$bk] : null;
            }
        }
        /* powered_by_visible = 0 IS the white-label licence: it swaps the portal chrome,
           emails, invoices and forms to the agency's own brand. It is sold, so only a
           platform admin sets it. An agency admin's Branding save still sends the field;
           it is ignored here rather than refused so the rest of their save goes through.
           (Anthony, 2026-10-15: "based on the type of license that is being sold") */
        if (array_key_exists('powered_by_visible', $data) && $isPlatform) {
            $update['powered_by_visible'] = (int) $data['powered_by_visible'];
        }

        // brand_address / brand_privacy_url / brand_terms_url have no columns —
        // store them in the settings JSON (v22p88: address; v22p90: privacy/terms).
        $jsonKeys = ['brand_address', 'brand_privacy_url', 'brand_terms_url', 'invoice_template',
            'invoice_number_format', 'invoice_number_start'];
        $touchesJson = false;
        foreach ($jsonKeys as $jk) { if (array_key_exists($jk, $data)) { $touchesJson = true; break; } }
        if ($touchesJson) {
            $settings = [];
            if (! empty($agency->settings)) { $x = json_decode($agency->settings, true); if (is_array($x)) $settings = $x; }
            foreach ($jsonKeys as $jk) {
                if (array_key_exists($jk, $data)) {
                    $settings[$jk] = $data[$jk] !== '' ? $data[$jk] : null;
                }
            }
            $update['settings'] = json_encode($settings);
        }

        if (empty($update)) {
            return response()->json(['message' => 'No changes'], 200);
        }

        DB::table('agencies')->where('id', $id)->update($update);

        // Audit trail (if audit_logs table exists)
        try {
            \App\Support\Audit::write([
                'user_id'     => $user->id,
                'agency_id'   => (int) $id,
                'action'      => 'agency.settings_updated',
                'entity_type' => 'agency',
                'entity_id'   => (int) $id,
                'payload'     => json_encode([
                    'changes' => array_keys($update),
                    'by_role' => $isPlatform ? 'platform_admin' : 'agency_admin',
                    'summary' => 'Changed agency settings: ' . implode(', ', array_map(fn ($k) => str_replace('_', ' ', $k), array_keys($update))),
                ]),
                'created_at'  => now(),
            ]);
        } catch (\Throwable $e) { /* audit is best-effort */ }

        return $this->show($request, $id);
    }

    /**
     * Was the request made by someone with the right to read flags for this agency?
     */
    private function authorizeAccess(Request $request, $agency): void
    {
        $user = $request->user();
        if (! $user) abort(401);
        if ($this->isPlatformAdmin($user)) return;
        // Agency admins and centre directors of THIS agency can read.
        if ($this->holdsRole($user, (int) $agency->id, ['agency_admin', 'centre_director'])) {
            return;
        }
        abort(403, 'Not authorized to view this agency');
    }

    /* ROLES LIVE IN role_assignments (2026-10-05). This read $user->agency_id and
       $user->primary_role, neither of which is a column on users, so every agency admin
       was refused their own Branding screen (and invoice numbering/style with it) and
       only the platform admin could open it. Scoped to the one agency being asked for. */
    private function holdsRole($user, int $agencyId, array $roles): bool
    {
        return DB::table('role_assignments')->where('user_id', $user->id)->where('active', 1)
            ->where('agency_id', $agencyId)->whereIn('role', $roles)->exists();
    }

    private function isPlatformAdmin($user): bool
    {
        // Platform admin = role 'platform_admin' OR a specific user_id from .env
        if (($user->primary_role ?? null) === 'platform_admin') return true;
        if (DB::table('role_assignments')->where('user_id', $user->id)->where('active', 1)->where('role', 'platform_admin')->exists()) return true;
        $superId = (int) env('PLATFORM_ADMIN_USER_ID', 1);
        if ($superId && (int) $user->id === $superId) return true;
        return false;
    }
}
