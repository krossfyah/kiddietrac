<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AgencyTime;
use App\Support\Audit;
use App\Support\PrivacyBreachAlerts;
use App\Support\UserRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PRIVACY BREACH REGISTER (2026-11-06, Anthony: "add a breach section in the portal to record these types of
 * events - fully wire this up"), after the 2026-09-23 immunization emails reached provider staff they were never meant for.
 *
 * PIPEDA, as it applies here:
 *   - s. 10.3 + Breach of Security Safeguards Regulations s. 6: EVERY breach of security safeguards involving personal
 *     information is recorded, and the record is kept 24 months after the day the organization decides a breach
 *     occurred - reported or not. So nothing here deletes; retain_until only ever moves later.
 *   - s. 10.1: where there is a real risk of significant harm (RROSH: sensitivity x likelihood of misuse), report to
 *     the Privacy Commissioner and notify each affected person as soon as feasible. The register holds the assessment,
 *     the reasoning, and the dates both were done - what the Commissioner may ask to see.
 *
 * PLATFORM ONLY (2026-11-29, Anthony: "move the privacy breaches section to platform and only super admins have access
 * to this section"). The register - list, record, edit, steps, export, alert settings - is Platform -> Privacy
 * breaches (routes platform/privacy-breaches*, role:platform_admin, and platformOnly() here as well: fails closed).
 * It spans every agency; each row still belongs to its agency (agency_id), and its ref (PB-YYYY-NNN) is numbered per agency.
 * Agency admins and centre directors keep ONE door: report() (POST compliance/privacy-breaches/report, with
 * reportForm() for the form's centre list), in their ACTIVE agency, a director for their own centres or agency-wide.
 * It creates the row, alerts the platform (PrivacyBreachAlerts), and answers with the reference only - they never see
 * the register or any record, their own report included.
 * Kept out of the global search on purpose (SearchRegistry::NOT_SEARCHABLE) and out of EnforcePlanFeatures: a legal
 * duty is never a paid feature. Every write is audited by reference only - never the personal details; register
 * work is audited at platform level (no agency), so it never shows in an agency's audit log.
 */
class PrivacyBreachController extends Controller
{
    public const INFO_TYPES = [
        'names' => 'Names', 'contact' => 'Contact details (email, phone, address)', 'children' => 'Children\'s information',
        'health' => 'Health or immunization information', 'financial' => 'Financial or payment information',
        'government_id' => 'Government ID (SIN, health card)', 'photos' => 'Photos or video', 'attendance' => 'Attendance or location',
        'credentials' => 'Sign-in credentials', 'other' => 'Other',
    ];

    private const STATUSES = ['open' => 'Open', 'assessing' => 'Assessing', 'reported' => 'Reported', 'closed' => 'Closed'];
    private const LEVELS = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'];
    private const RROSH = ['undetermined' => 'Not decided yet', 'yes' => 'Yes - real risk of significant harm', 'no' => 'No real risk of significant harm'];

    /** Field => label, for the timeline's "what changed" line. */
    private const LABELS = [
        'title' => 'Title', 'status' => 'Status', 'centre_id' => 'Centre', 'occurred_on' => 'Happened on', 'occurred_to' => 'Happened until',
        'discovered_on' => 'Discovered on', 'determined_on' => 'Confirmed as a breach on', 'contained_on' => 'Contained on',
        'description' => 'What happened', 'cause' => 'Cause', 'info_types' => 'Information involved', 'info_detail' => 'Information detail',
        'individuals_affected' => 'People affected', 'children_affected' => 'Children affected', 'recipients' => 'Who received it',
        'containment' => 'Steps to contain', 'sensitivity' => 'Sensitivity', 'misuse_likelihood' => 'Likelihood of misuse',
        'rrosh' => 'Real risk of significant harm', 'rrosh_reasoning' => 'Reasoning', 'opc_reported_on' => 'Reported to the Commissioner on',
        'opc_reference' => 'Commissioner file number', 'individuals_notified_on' => 'People notified on',
        'notification_method' => 'How people were notified', 'others_notified' => 'Others notified',
    ];

    /* ── THE AGENCY'S ONE DOOR: REPORT A BREACH ───────────────────────────────────────────────────────────── */

    /** What the report form needs: today and the centres this person may report for. No breach data. */
    public function reportForm(Request $request): JsonResponse
    {
        [$agencyId, $centreIds] = $this->reporter($request);
        $q = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->orderBy('name');
        if ($centreIds !== null) $q->whereIn('id', $centreIds ?: [0]);

        return response()->json([
            'today' => AgencyTime::today($agencyId),
            'centres' => $q->get(['id', 'name']),
            'info_types' => self::INFO_TYPES,
        ]);
    }

    /** Report a breach to KiddieTrac's privacy team. Answers with the reference only. */
    public function report(Request $request): JsonResponse
    {
        [$agencyId, $centreIds] = $this->reporter($request);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:8000'],
            'discovered_on' => ['required', 'date_format:Y-m-d'],
            'occurred_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'centre_id' => ['sometimes', 'nullable', 'integer'],
            'info_types' => ['sometimes', 'nullable', 'array'],
            'info_types.*' => ['string', 'in:' . implode(',', array_keys(self::INFO_TYPES))],
            'individuals_affected' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'children_affected' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'recipients' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'containment' => ['sometimes', 'nullable', 'string', 'max:8000'],
        ]);
        abort_if($data['discovered_on'] > AgencyTime::today($agencyId), 422, 'Discovered on cannot be in the future.');
        if (! empty($data['centre_id'])) {
            $ok = DB::table('centres')->where('id', $data['centre_id'])->where('agency_id', $agencyId)->whereNull('deleted_at')->exists()
                && ($centreIds === null || in_array((int) $data['centre_id'], $centreIds, true));
            abort_unless($ok, 422, 'Choose one of your centres, or the whole agency.');
        }
        $uid = (int) $request->user()->id;
        [$id, $ref] = $this->insert($agencyId, $data, $uid, 'Reported from the agency portal by ' . $this->who($request, $agencyId) . '.');
        $this->audit($request, $agencyId, 'privacy_breach.reported', $id, 'Reported a privacy breach to KiddieTrac (' . $ref . ')');
        PrivacyBreachAlerts::recorded((int) $id, $uid, true);

        return response()->json(['ref' => $ref, 'message' => 'Thank you. KiddieTrac\'s privacy team has your report.']);
    }

    /**
     * The reporter's ACTIVE agency and the centres they may report for (null = any centre of the agency).
     * agency_admin of that agency: any centre. centre_director: their own centres (null centre on the role =
     * agency-wide). Anyone else (educators, parents, other agencies): 403. Fails closed: no agency, no report.
     */
    private function reporter(Request $request): array
    {
        $uid = (int) $request->user()->id;
        $activeId = (int) $request->header('X-Active-Agency-Id');
        abort_unless($activeId > 0, 403, 'Choose your agency first.');
        $roles = collect(UserRoles::all($request))->filter(fn ($r) => (int) ($r->agency_id ?? 0) === $activeId);
        if ($roles->contains(fn ($r) => $r->role === 'agency_admin')) return [$activeId, null];
        $dir = $roles->filter(fn ($r) => $r->role === 'centre_director');
        if ($dir->isEmpty()) {
            // A platform admin acting in the agency may report too (the register itself is on Platform).
            abort_unless($this->isPlatform($request), 403, 'Only agency admins and centre directors can report a privacy breach.');
            return [$activeId, null];
        }
        if ($dir->contains(fn ($r) => $r->centre_id === null)) return [$activeId, null];

        return [$activeId, $dir->pluck('centre_id')->map(fn ($v) => (int) $v)->unique()->values()->all()];
    }

    /** "Jane (centre director)" - first name and role only, for the register's timeline. */
    private function who(Request $request, int $agencyId): string
    {
        $u = $request->user();
        $roles = collect(UserRoles::all($request))->filter(fn ($r) => (int) ($r->agency_id ?? 0) === $agencyId)->pluck('role')->all();
        $role = in_array('agency_admin', $roles, true) ? 'agency admin' : (in_array('centre_director', $roles, true) ? 'centre director' : 'platform admin');

        return trim((string) ($u->first_name ?? '')) . ' (' . $role . ')';
    }

    /* ── PLATFORM -> PRIVACY BREACHES ─────────────────────────────────────────────────────────────────────── */

    public function index(Request $request): JsonResponse
    {
        $this->platformOnly($request);
        $one = (int) $request->query('agency_id');
        $q = DB::table('privacy_breaches as b')->leftJoin('agencies as a', 'a.id', '=', 'b.agency_id')
            ->select('b.*', 'a.name as agency_name');
        if ($one) $q->where('b.agency_id', $one);
        $rows = $q->orderByDesc('b.discovered_on')->orderByDesc('b.id')->get();
        $names = DB::table('centres')->whereIn('id', $rows->pluck('centre_id')->filter()->unique()->all() ?: [0])->pluck('name', 'id');
        $today = AgencyTime::today(null);
        $with = DB::table('privacy_breaches')->distinct()->pluck('agency_id')->map(fn ($v) => (int) $v)->all();

        return response()->json([
            'today' => $today,
            'can_edit' => true,
            'breaches' => $rows->map(fn ($b) => $this->shape($b, $names, AgencyTime::today((int) $b->agency_id)))->values(),
            // Every agency, for the filter and the "Record a breach" agency choice; the ones with breaches first.
            'agencies' => DB::table('agencies')->orderBy('name')->get(['id', 'name'])
                ->map(fn ($a) => ['id' => (int) $a->id, 'name' => (string) $a->name, 'has' => in_array((int) $a->id, $with, true)])->values(),
            'info_types' => self::INFO_TYPES,
            'counts' => [
                'open' => $rows->where('status', '!=', 'closed')->count(),
                'needs_decision' => $rows->filter(fn ($b) => $b->status !== 'closed' && $b->rrosh === 'undetermined')->count(),
                'report_due' => $rows->filter(fn ($b) => $b->rrosh === 'yes' && (! $b->opc_reported_on || ! $b->individuals_notified_on))->count(),
                'kept' => $rows->count(),
            ],
        ]);
    }

    /** One agency's centres, for the record form's Centre list. */
    public function centres(Request $request, int $agency): JsonResponse
    {
        $this->platformOnly($request);
        abort_unless(DB::table('agencies')->where('id', $agency)->exists(), 404, 'That agency was not found.');

        return response()->json(['centres' => DB::table('centres')->where('agency_id', $agency)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']),
            'today' => AgencyTime::today($agency)]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->platformOnly($request);
        $b = $this->find($id);
        $agencyId = (int) $b->agency_id;
        $centres = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->orderBy('name')->get(['id', 'name']);
        $names = DB::table('centres')->where('agency_id', $agencyId)->pluck('name', 'id');
        $events = DB::table('privacy_breach_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.breach_id', $b->id)->orderBy('e.id')
            ->get(['e.id', 'e.kind', 'e.body', 'e.created_at', 'u.first_name']);
        $tz = AgencyTime::tz($agencyId);

        return response()->json([
            'can_edit' => true,
            'breach' => $this->shape($b, $names, AgencyTime::today($agencyId)),
            'centres' => $centres,
            'events' => $events->map(fn ($e) => [
                'id' => (int) $e->id, 'kind' => $e->kind, 'body' => $e->body, 'by' => $e->first_name ?: 'KiddieTrac',
                'at' => $e->created_at ? Carbon::parse($e->created_at, 'UTC')->setTimezone($tz)->format('M j, Y g:i A') : null,
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->platformOnly($request);
        $agencyId = (int) $request->input('agency_id');
        abort_unless($agencyId > 0 && DB::table('agencies')->where('id', $agencyId)->exists(), 422, 'Choose the agency the breach belongs to.');
        $data = $this->validated($request, $agencyId, true);
        $uid = (int) $request->user()->id;
        [$id, $ref] = $this->insert($agencyId, $data, $uid, 'Recorded the breach.');
        $this->audit($request, null, 'privacy_breach.created', $id, 'Recorded privacy breach ' . $ref . ' (agency ' . $agencyId . ')');
        PrivacyBreachAlerts::recorded((int) $id, $uid);

        return $this->show($request, $id);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->platformOnly($request);
        $b = $this->find($id);
        $agencyId = (int) $b->agency_id;
        $data = $this->validated($request, $agencyId, false);
        $uid = (int) $request->user()->id;
        $cols = $this->columns($data);
        if (array_key_exists('status', $data)) $cols['status'] = $data['status'];
        $names = DB::table('centres')->where('agency_id', $agencyId)->pluck('name', 'id');
        $changes = [];
        foreach ($cols as $k => $v) {
            $old = $b->{$k};
            if ($k === 'info_types') {
                $o = json_decode((string) $old, true) ?: [];
                $nv = json_decode((string) $v, true) ?: [];
                sort($o); sort($nv);
                if ($o === $nv) { unset($cols[$k]); continue; }
                $changes[] = self::LABELS[$k] . ': ' . ($nv ? implode(', ', array_map(fn ($x) => self::INFO_TYPES[$x] ?? $x, $nv)) : 'none');
                continue;
            }
            if ((string) ($old ?? '') === (string) ($v ?? '')) { unset($cols[$k]); continue; }
            $changes[] = self::LABELS[$k] . ': ' . $this->said($k, $v, $names);
        }
        if (! $cols) return $this->show($request, $id);
        $merged = array_merge((array) $b, $cols);
        $cols['retain_until'] = $this->retainUntil($merged, (string) $b->retain_until);
        if (($cols['status'] ?? null) === 'closed') $cols['closed_at'] = now();
        elseif (isset($cols['status'])) $cols['closed_at'] = null;
        $cols['updated_by_id'] = $uid;
        $cols['updated_at'] = now();
        DB::table('privacy_breaches')->where('id', $b->id)->where('agency_id', $agencyId)->update($cols);
        DB::table('privacy_breach_events')->insert(['breach_id' => $b->id, 'user_id' => $uid, 'kind' => 'changed',
            'body' => mb_substr(implode("\n", $changes), 0, 8000), 'created_at' => now()]);
        $this->audit($request, null, 'privacy_breach.updated', (int) $b->id, 'Updated privacy breach ' . $b->ref . ' (agency ' . $agencyId . '; '
            . implode(', ', array_map(fn ($c) => strtok($c, ':'), $changes)) . ')');
        PrivacyBreachAlerts::changed($b, $uid);

        return $this->show($request, $id);
    }

    public function note(Request $request, int $id): JsonResponse
    {
        $this->platformOnly($request);
        $b = $this->find($id);
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        DB::table('privacy_breach_events')->insert(['breach_id' => $b->id, 'user_id' => (int) $request->user()->id, 'kind' => 'note',
            'body' => trim($data['body']), 'created_at' => now()]);
        DB::table('privacy_breaches')->where('id', $b->id)->update(['updated_at' => now(), 'updated_by_id' => (int) $request->user()->id]);
        $this->audit($request, null, 'privacy_breach.note', (int) $b->id, 'Added a step to privacy breach ' . $b->ref . ' (agency ' . $b->agency_id . ')');

        return $this->show($request, $id);
    }

    /** Who on the platform gets the breach alerts, and when (PrivacyBreachAlerts::PLATFORM_DEFAULTS). */
    public function alertSettings(Request $request): JsonResponse
    {
        $this->platformOnly($request);

        return response()->json(['settings' => PrivacyBreachAlerts::platformSettings(), 'defaults' => PrivacyBreachAlerts::PLATFORM_DEFAULTS,
            'people' => PrivacyBreachAlerts::platformPeople(), 'timezone' => PrivacyBreachAlerts::PLATFORM_TZ]);
    }

    public function saveAlertSettings(Request $request): JsonResponse
    {
        $this->platformOnly($request);
        $in = $request->validate([
            'email' => ['sometimes', 'boolean'], 'bell' => ['sometimes', 'boolean'], 'reminders' => ['sometimes', 'boolean'],
            'muted' => ['sometimes', 'array', 'max:500'], 'muted.*' => ['integer'],
            'extra_emails' => ['sometimes', 'array', 'max:5'], 'extra_emails.*' => ['email:rfc', 'max:190'],
            'events' => ['sometimes', 'array'], 'events.recorded' => ['sometimes', 'boolean'], 'events.risk' => ['sometimes', 'boolean'],
            'events.reported' => ['sometimes', 'boolean'], 'events.closed' => ['sometimes', 'boolean'],
            'reminder_hour' => ['sometimes', 'integer', 'min:0', 'max:23'], 'overdue_days' => ['sometimes', 'integer', 'min:1', 'max:30'],
        ]);
        // Only platform admins can be muted.
        if (isset($in['muted'])) {
            $ok = array_column(PrivacyBreachAlerts::platformPeople(), 'user_id');
            $in['muted'] = array_values(array_intersect(array_map('intval', $in['muted']), $ok));
        }
        $before = PrivacyBreachAlerts::platformSettings();
        $after = PrivacyBreachAlerts::savePlatform($in);
        $changed = [];
        foreach ($after as $k => $v) if ($v != ($before[$k] ?? null)) $changed[] = $k;
        $this->audit($request, null, 'privacy_breach.alert_settings', null, 'Changed the platform privacy breach alert settings'
            . ($changed ? ' (' . implode(', ', $changed) . ')' : ''));

        return response()->json(['settings' => $after, 'defaults' => PrivacyBreachAlerts::PLATFORM_DEFAULTS,
            'people' => PrivacyBreachAlerts::platformPeople(), 'timezone' => PrivacyBreachAlerts::PLATFORM_TZ]);
    }

    /** The register as a CSV (every agency, or ?agency_id= one) - what the Commissioner may ask to see. */
    public function export(Request $request)
    {
        $this->platformOnly($request);
        $one = (int) $request->query('agency_id');
        $q = DB::table('privacy_breaches')->orderBy('agency_id')->orderBy('discovered_on');
        if ($one) $q->where('agency_id', $one);
        $rows = $q->get();
        $agencies = DB::table('agencies')->whereIn('id', $rows->pluck('agency_id')->unique()->all() ?: [0])->pluck('name', 'id');
        $names = DB::table('centres')->whereIn('id', $rows->pluck('centre_id')->filter()->unique()->all() ?: [0])->pluck('name', 'id');
        $cols = array_merge(['ref' => 'Reference'], self::LABELS, ['retain_until' => 'Keep record until']);
        $out = fopen('php://temp', 'w+');
        fputcsv($out, array_merge(['Agency'], array_values($cols), ['Steps and changes']));
        foreach ($rows as $b) {
            $line = [(string) ($agencies[$b->agency_id] ?? '')];
            foreach (array_keys($cols) as $k) {
                $v = $b->{$k} ?? null;
                $line[] = $k === 'info_types'
                    ? implode('; ', array_map(fn ($x) => self::INFO_TYPES[$x] ?? $x, json_decode((string) $v, true) ?: []))
                    : ($k === 'ref' || $k === 'retain_until' ? (string) $v : $this->said($k, $v, $names));
            }
            $line[] = DB::table('privacy_breach_events')->where('breach_id', $b->id)->orderBy('id')->get(['created_at', 'body'])
                ->map(fn ($e) => substr((string) $e->created_at, 0, 10) . ': ' . str_replace("\n", '; ', $e->body))->implode(' | ');
            fputcsv($out, $line);
        }
        rewind($out);
        $csv = stream_get_contents($out);
        $this->audit($request, null, 'privacy_breach.exported', null, 'Downloaded the privacy breach register (' . $rows->count()
            . ($one ? ', agency ' . $one : ', every agency') . ')');

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="privacy-breach-register-' . AgencyTime::today(null) . '.csv"']);
    }

    /* ── helpers ──────────────────────────────────────────────────────────────────────────────────────────── */

    private function isPlatform(Request $request): bool
    {
        return UserRoles::has($request, 'platform_admin');
    }

    /** The register is the platform's: a platform admin, or 403 (the route's role gate says the same). */
    private function platformOnly(Request $request): void
    {
        abort_unless($this->isPlatform($request), 403, 'Only KiddieTrac platform admins can open the privacy breach register.');
    }

    private function find(int $id): object
    {
        $b = DB::table('privacy_breaches')->where('id', $id)->first();
        abort_unless($b, 404, 'That breach record was not found.');

        return $b;
    }

    /** Insert a breach and its first timeline line. Returns [id, ref]; ref is numbered per agency and year. */
    private function insert(int $agencyId, array $data, int $uid, string $firstLine): array
    {
        $id = null; $ref = null;
        DB::transaction(function () use ($agencyId, $data, $uid, $firstLine, &$id, &$ref) {
            $year = substr((string) $data['discovered_on'], 0, 4);
            $n = DB::table('privacy_breaches')->where('agency_id', $agencyId)->where('ref', 'like', "PB-{$year}-%")->lockForUpdate()->count();
            do {
                $n++;
                $ref = sprintf('PB-%s-%03d', $year, $n);
            } while (DB::table('privacy_breaches')->where('agency_id', $agencyId)->where('ref', $ref)->exists());
            $row = $this->columns($data) + [
                'agency_id' => $agencyId, 'ref' => $ref, 'status' => $data['status'] ?? 'open',
                'retain_until' => $this->retainUntil($data, null),
                'created_by_id' => $uid, 'updated_by_id' => $uid, 'created_at' => now(), 'updated_at' => now(),
            ];
            if (($row['status'] ?? '') === 'closed') $row['closed_at'] = now();
            $id = DB::table('privacy_breaches')->insertGetId($row);
            DB::table('privacy_breach_events')->insert(['breach_id' => $id, 'user_id' => $uid, 'kind' => 'created',
                'body' => $firstLine, 'created_at' => now()]);
        });

        return [(int) $id, (string) $ref];
    }

    private function validated(Request $request, int $agencyId, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'title' => [$req, 'string', 'max:200'],
            'description' => [$req, 'string', 'max:8000'],
            'discovered_on' => [$req, 'date_format:Y-m-d'],
            'status' => ['sometimes', 'in:' . implode(',', array_keys(self::STATUSES))],
            'centre_id' => ['sometimes', 'nullable', 'integer'],
            'occurred_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'occurred_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'determined_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'contained_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'cause' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'info_types' => ['sometimes', 'nullable', 'array'],
            'info_types.*' => ['string', 'in:' . implode(',', array_keys(self::INFO_TYPES))],
            'info_detail' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'individuals_affected' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'children_affected' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'recipients' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'containment' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'sensitivity' => ['sometimes', 'nullable', 'in:' . implode(',', array_keys(self::LEVELS))],
            'misuse_likelihood' => ['sometimes', 'nullable', 'in:' . implode(',', array_keys(self::LEVELS))],
            'rrosh' => ['sometimes', 'in:' . implode(',', array_keys(self::RROSH))],
            'rrosh_reasoning' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'opc_reported_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'opc_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
            'individuals_notified_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'notification_method' => ['sometimes', 'nullable', 'string', 'max:200'],
            'others_notified' => ['sometimes', 'nullable', 'string', 'max:4000'],
        ]);
        if (! empty($data['centre_id'])) {
            abort_unless(DB::table('centres')->where('id', $data['centre_id'])->where('agency_id', $agencyId)->exists(), 422, 'That centre is not in this agency.');
        }

        return $data;
    }

    /** Validated input -> table columns (status handled by the caller). */
    private function columns(array $data): array
    {
        $cols = [];
        foreach (array_keys(self::LABELS) as $k) {
            if ($k === 'status' || ! array_key_exists($k, $data)) continue;
            $v = $data[$k];
            if ($k === 'info_types') $v = json_encode(array_values(array_unique($v ?? [])));
            elseif (is_string($v)) $v = trim($v) === '' ? null : trim($v);
            $cols[$k] = $v;
        }

        return $cols;
    }

    /** 24 months from the day it was confirmed as a breach (else discovered). Never earlier than it already was. */
    private function retainUntil(array $b, ?string $current): string
    {
        $from = $b['determined_on'] ?? null ?: ($b['discovered_on'] ?? null);
        $until = Carbon::parse((string) $from)->addMonths(24)->toDateString();

        return $current && $current > $until ? $current : $until;
    }

    private function said(string $k, $v, $names): string
    {
        if ($v === null || $v === '') return 'blank';
        return match ($k) {
            'status' => self::STATUSES[$v] ?? (string) $v,
            'sensitivity', 'misuse_likelihood' => self::LEVELS[$v] ?? (string) $v,
            'rrosh' => self::RROSH[$v] ?? (string) $v,
            'centre_id' => (string) ($names[$v] ?? 'a centre'),
            default => mb_strlen((string) $v) > 140 ? mb_substr((string) $v, 0, 140) . '…' : (string) $v,
        };
    }

    private function shape(object $b, $names, string $today): array
    {
        $a = (array) $b;
        $a['id'] = (int) $b->id;
        $a['agency_id'] = (int) $b->agency_id;
        $a['info_types'] = json_decode((string) $b->info_types, true) ?: [];
        $a['centre_name'] = $b->centre_id ? ($names[$b->centre_id] ?? null) : null;
        $a['status_label'] = self::STATUSES[$b->status] ?? $b->status;
        $a['rrosh_label'] = self::RROSH[$b->rrosh] ?? $b->rrosh;
        // What still has to happen, in words, for the list and the record.
        $a['to_do'] = PrivacyBreachAlerts::toDo($b);
        $a['days_open'] = (int) Carbon::parse((string) $b->discovered_on)->diffInDays(Carbon::parse($today));
        unset($a['created_by_id'], $a['updated_by_id']);

        return $a;
    }

    private function audit(Request $request, ?int $agencyId, string $action, ?int $id, string $summary): void
    {
        try {
            Audit::write(['user_id' => (int) $request->user()->id, 'agency_id' => $agencyId, 'action' => $action,
                'entity_type' => 'privacy_breach', 'entity_id' => $id, 'payload' => json_encode(['summary' => $summary]), 'created_at' => now()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
