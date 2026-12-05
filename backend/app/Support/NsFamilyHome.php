<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA FAMILY HOME AGENCIES (2026-12-05, Phase 3). Ministerial Requirements for Family Home Child-Care (Section E,
 * May 2021) and the Early Learning and Child Care Regulations s.14 / 14A / 41-43:
 *
 *   ns_consultant_visit     the family home consultant visits every home at least once every 30 days; each visit is
 *                           documented and kept at the agency; the report of the most recent visit is posted in the home
 *                           (Section E 7.2, Section G 4.2(vi))
 *   ns_provider_assessment  the yearly assessment of each care provider and home (Section E 7.1, Reg. 14(b))
 *   ns_play_group           the monthly play group record: adults, children, activities (Section E 4.1-4.3) - agency-wide
 *   ns_inspection_report    a Licensing Officer's inspection report, kept on file while the agency manages the home and
 *                           posted in the home (Section E 5.4-5.5)
 *   ns_substitute_care      substitute care: who, the checks and first aid, parents told; no more than 20 days a year
 *                           (Section E 8.1-8.3)
 *   ns_visitor_declaration  the care provider's Visitor Declaration (Section E 11, Appendix A)
 *   ns_overnight_approval   the agency's advance approval of extended hours / overnight care (Section E 9.1-9.3)
 *
 * Plus, from attendance: no child in care more than 65 hours in a week (Section E 9.2(i)).
 *
 * They ride the same inspection-forms machinery as the Ontario and Alberta forms (HccFormSchemas block types,
 * hcc_inspection_forms, screen-hcc-forms.js, HccFormRenderer) and are our own checklists, not the Department's forms.
 * Alberta's (App\Support\AlbertaFdhForms) are untouched: these keys only exist for a Nova Scotia agency with a family home.
 */
final class NsFamilyHome
{
    public const KEYS = ['ns_consultant_visit', 'ns_provider_assessment', 'ns_play_group', 'ns_inspection_report', 'ns_substitute_care',
        'ns_visitor_declaration', 'ns_overnight_approval'];

    public const HOME_TYPES = ['ns_fh_home'];

    private const NOT_GOV = 'Agency monitoring record — our own checklist, built from the Nova Scotia Ministerial Requirements for Family Home Child-Care. Not a government form.';

    public static function label(string $key): ?string
    {
        return [
            'ns_consultant_visit'    => 'Family Home Consultant Visit (Nova Scotia)',
            'ns_provider_assessment' => 'Yearly Care Provider and Home Assessment (Nova Scotia)',
            'ns_play_group'          => 'Monthly Play Group Record (Nova Scotia)',
            'ns_inspection_report'   => 'Licensing Inspection Report on File (Nova Scotia)',
            'ns_substitute_care'     => 'Substitute Care Record (Nova Scotia)',
            'ns_visitor_declaration' => 'Family Home Child Care Visitor Declaration (Nova Scotia)',
            'ns_overnight_approval'  => 'Extended Hours and Overnight Care Approval (Nova Scotia)',
        ][$key] ?? null;
    }

    public static function short(string $key): ?string
    {
        return ['ns_consultant_visit' => 'Consultant visit', 'ns_provider_assessment' => 'Yearly assessment', 'ns_play_group' => 'Play group',
            'ns_inspection_report' => 'Inspection report', 'ns_substitute_care' => 'Substitute care', 'ns_visitor_declaration' => 'Visitor declaration',
            'ns_overnight_approval' => 'Overnight approval'][$key] ?? null;
    }

    public static function rules(): array
    {
        return (array) (Jurisdictions::profile('CA-NS')['monitoring'] ?? []);
    }

    /** A Nova Scotia agency with at least one open family child-care home. */
    public static function applies(?int $agencyId): bool
    {
        if (! $agencyId || Jurisdictions::codeFor($agencyId) !== 'CA-NS') return false;

        return Live::centres(DB::table('centres'))->where('agency_id', $agencyId)->whereIn('license_type', self::rules()['only'] ?? self::HOME_TYPES)->exists();
    }

    public static function homes(int $agencyId, ?array $only = null): array
    {
        $q = Live::centres(DB::table('centres'))->where('agency_id', $agencyId)->whereIn('license_type', self::rules()['only'] ?? self::HOME_TYPES);
        if ($only !== null) $q->whereIn('id', $only ?: [0]);

        return $q->orderBy('name')->get(['id', 'name', 'created_at'])->all();
    }

    /** The care providers of a home: an educator / director role placed there, or a room there assigned to them. */
    public static function providersOf(int $agencyId, int $centreId): array
    {
        $role = DB::table('role_assignments')->where('active', true)->where('agency_id', $agencyId)->where('centre_id', $centreId)
            ->whereIn('role', ['educator', 'centre_director'])->pluck('user_id')->all();
        $rooms = DB::table('educator_rooms as er')->join('rooms as r', 'r.id', '=', 'er.room_id')->where('r.centre_id', $centreId)->pluck('er.user_id')->all();

        return array_values(array_unique(array_map('intval', array_merge($role, $rooms))));
    }

    /** Is this person a care provider in a Nova Scotia family home of this agency (5 hours of PD a year, Section E 10.1)? */
    public static function isProvider(int $agencyId, int $userId): bool
    {
        $homes = Live::centres(DB::table('centres'))->where('agency_id', $agencyId)->whereIn('license_type', self::HOME_TYPES)->pluck('id')->all();
        if (! $homes) return false;
        if (DB::table('role_assignments')->where('active', true)->where('agency_id', $agencyId)->where('user_id', $userId)
            ->whereIn('role', ['educator', 'centre_director'])->whereIn('centre_id', $homes)->exists()) return true;

        return DB::table('educator_rooms as er')->join('rooms as r', 'r.id', '=', 'er.room_id')->where('er.user_id', $userId)->whereIn('r.centre_id', $homes)->exists();
    }

    /** The homes a family home consultant (home_visitor role) looks after. */
    public static function consultantHomes(int $agencyId, int $userId): array
    {
        return AlbertaFdhForms::visitorHomes($agencyId, $userId);
    }

    /**
     * Per home: each checklist's state (ok | due_soon | overdue | missing | log), substitute-care days this calendar year
     * against the 20-day limit, the overnight approval in force, children over the 65-hour week. Plus the agency's play
     * group for this month. Agency-local calendar dates.
     */
    public static function cycle(int $agencyId, ?array $only = null): array
    {
        $rules = self::rules();
        $forms = (array) ($rules['forms'] ?? []);
        $soon = (int) ($rules['due_soon_days'] ?? 7);
        $tz = AgencyTime::tz($agencyId) ?: 'America/Halifax';
        $today = Carbon::now($tz)->startOfDay();
        $yearStart = $today->copy()->startOfYear()->toDateString();
        $homes = self::homes($agencyId, $only);
        $ids = array_map(fn ($h) => (int) $h->id, $homes);

        $filed = DB::table('hcc_inspection_forms')->where('agency_id', $agencyId)->whereIn('centre_id', $ids ?: [0])
            ->whereIn('form_type', array_keys($forms))->where('status', 'submitted')->whereNull('deleted_at')
            ->orderBy('visit_date')->orderBy('id')->get(['centre_id', 'form_type', 'visit_date', 'answers']);
        $by = [];
        foreach ($filed as $f) $by[(int) $f->centre_id][$f->form_type][] = $f;
        $hours = self::weekHours($agencyId, $ids, $tz);
        $limit = (int) ($rules['substitute_days_per_year'] ?? 20);
        $cap = (float) ($rules['week_hours_cap'] ?? 65);

        $out = [];
        foreach ($homes as $h) {
            $start = Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->startOfDay();
            $items = [];
            foreach ($forms as $key => $r) {
                if (! empty($r['agency_wide'])) continue;
                $list = $by[(int) $h->id][$key] ?? [];
                $lastRow = $list ? end($list) : null;
                $last = $lastRow ? Carbon::parse($lastRow->visit_date, $tz)->startOfDay() : null;
                $item = ['key' => $key, 'label' => $r['label'] ?? $key, 'rule' => $r['rule'] ?? '', 'last' => $last?->toDateString(),
                    'count' => count($list), 'next_due' => null, 'state' => 'ok'];
                if ($key === 'ns_substitute_care') {
                    $days = 0;
                    foreach ($list as $f) {
                        if ($f->visit_date < $yearStart) continue;
                        $a = json_decode((string) $f->answers, true) ?: [];
                        $days += max(0, (int) ($a['days'] ?? 0));
                    }
                    $item['days_year'] = $days;
                    $item['limit'] = $limit;
                    $item['state'] = $days > $limit ? 'overdue' : ($days >= $limit - 4 ? 'due_soon' : 'ok');
                } elseif ($key === 'ns_overnight_approval') {
                    $a = $lastRow ? (json_decode((string) $lastRow->answers, true) ?: []) : [];
                    $ok = $lastRow && ($a['decision'] ?? '') === 'Approved' && (empty($a['until']) || $a['until'] >= $today->toDateString());
                    $item['approved'] = (bool) $ok;
                    $item['until'] = $ok ? ($a['until'] ?? null) : null;
                    $item['state'] = 'log';
                } elseif (! empty($r['log'])) {
                    $item['state'] = 'log';
                } elseif (! empty($r['once'])) {
                    $item['state'] = $last ? 'ok' : 'missing';
                } else {
                    $due = ! empty($r['every_days']) ? ($last ?: $start)->copy()->addDays((int) $r['every_days'])
                        : ($last ?: $start)->copy()->addMonthsNoOverflow((int) ($r['every_months'] ?? 12));
                    $item['next_due'] = $due->toDateString();
                    $item['state'] = $today->gt($due) ? 'overdue' : ($today->diffInDays($due, false) <= $soon ? 'due_soon' : 'ok');
                    $item['days'] = (int) $today->diffInDays($due, false);
                }
                $items[$key] = $item;
            }
            $kids = $hours[(int) $h->id] ?? [];
            $over = array_values(array_filter($kids, fn ($k) => $k['hours'] > $cap));
            $near = array_values(array_filter($kids, fn ($k) => $k['hours'] > $cap - 5 && $k['hours'] <= $cap));
            $items['week_hours'] = ['key' => 'week_hours', 'label' => 'Hours this week', 'rule' => 'No child in care more than ' . (int) $cap . ' hours a week — Section E 9.2(i)',
                'state' => $over ? 'overdue' : ($near ? 'due_soon' : 'ok'), 'over' => $over, 'near' => $near, 'cap' => $cap];
            $out[] = ['centre_id' => (int) $h->id, 'name' => $h->name, 'items' => $items];
        }

        return ['homes' => $out, 'play_group' => self::playGroup($agencyId, $tz), 'today' => $today->toDateString(), 'due_soon_days' => $soon];
    }

    /** The agency's play group this month (Section E 4.1-4.3): filed at least once this calendar month? */
    public static function playGroup(int $agencyId, string $tz): array
    {
        $r = (array) ((self::rules()['forms'] ?? [])['ns_play_group'] ?? []);
        $today = Carbon::now($tz)->startOfDay();
        $month = $today->format('Y-m');
        $rows = DB::table('hcc_inspection_forms')->where('agency_id', $agencyId)->where('form_type', 'ns_play_group')->where('status', 'submitted')
            ->whereNull('deleted_at')->where('visit_date', '>=', $today->copy()->subMonthsNoOverflow(12)->startOfMonth()->toDateString())->orderBy('visit_date')->pluck('visit_date')->all();
        $inMonth = array_values(array_filter($rows, fn ($d) => substr((string) $d, 0, 7) === $month));
        $prev = $today->copy()->subMonthNoOverflow()->format('Y-m');
        $hadPrev = (bool) array_filter($rows, fn ($d) => substr((string) $d, 0, 7) === $prev);
        $months = count(array_unique(array_map(fn ($d) => substr((string) $d, 0, 7), $rows)));
        $endOfMonth = $today->copy()->endOfMonth()->startOfDay();
        $state = $inMonth ? 'ok' : ($today->diffInDays($endOfMonth, false) <= (int) (self::rules()['due_soon_days'] ?? 7) ? 'due_soon' : 'ok');

        return ['key' => 'ns_play_group', 'label' => $r['label'] ?? 'Play group', 'rule' => $r['rule'] ?? '', 'this_month' => count($inMonth),
            'last' => $rows ? (string) end($rows) : null, 'last_month_missed' => ! $hadPrev, 'months_12' => $months, 'state' => $state,
            'next_due' => $inMonth ? null : $endOfMonth->toDateString()];
    }

    /**
     * Hours in care this week (Monday to today, agency time) per child, per home: centre id => [[child_id, name, hours]].
     * From sign-in / sign-out (App\Support\ChildVisits); an open visit counts up to now.
     */
    public static function weekHours(int $agencyId, array $homeIds, string $tz): array
    {
        if (! $homeIds) return [];
        $from = Carbon::now($tz)->startOfWeek(Carbon::MONDAY)->utc();
        $now = Carbon::now('UTC');
        $rooms = DB::table('rooms')->whereIn('centre_id', $homeIds)->pluck('centre_id', 'id');
        $ev = DB::table('check_events')->whereIn('room_id', $rooms->keys()->all() ?: [0])->where('occurred_at', '>=', $from->toDateTimeString())
            ->whereIn('event_type', ['check_in', 'check_out'])->orderBy('occurred_at')->orderBy('id')->get(['child_id', 'room_id', 'event_type', 'occurred_at']);
        $byKid = [];
        foreach ($ev as $e) $byKid[(int) $e->child_id][] = $e;
        $names = DB::table('children')->whereIn('id', array_keys($byKid) ?: [0])->whereNull('deleted_at')->pluck('first_name', 'id');
        $out = [];
        foreach ($byKid as $cid => $list) {
            if (! isset($names[$cid])) continue;
            $home = (int) $rooms[(int) end($list)->room_id];
            $min = ChildVisits::minutes(ChildVisits::pair($list), $now);
            $out[$home][] = ['child_id' => $cid, 'name' => $names[$cid], 'hours' => round($min / 60, 1)];
        }
        foreach ($out as &$l) usort($l, fn ($a, $b) => $b['hours'] <=> $a['hours']);

        return $out;
    }

    /**
     * Provider grants for a month (estimates - the Department's figures are final):
     *   Infant Toddler Grant: each enrolled child 0-35 months, per scheduled care day, at the agency's rate (to be confirmed
     *   with the Department until entered); the classification grant and retirement / benefits as recorded for the home.
     */
    public static function grants(int $agencyId, array $homes, string $month, string $tz): array
    {
        $p = (array) (Jurisdictions::profile('CA-NS')['home_grants'] ?? []);
        $rate = self::itgRate($agencyId);
        $from = Carbon::parse($month . '-01', $tz)->startOfDay();
        $to = $from->copy()->endOfMonth()->startOfDay();
        $out = [];
        $total = 0.0;
        foreach ($homes as $h) {
            $s = self::homeSettings((int) $h->id);
            $kids = Live::enrolledChildren(DB::table('children'))->join('enrollments as e', 'e.child_id', '=', 'children.id')
                ->join('rooms as r', 'r.id', '=', 'e.room_id')->where('r.centre_id', $h->id)
                ->where(fn ($w) => $w->whereNull('e.end_date')->orWhere('e.end_date', '>=', $from->toDateString()))
                ->where(fn ($w) => $w->whereNull('e.start_date')->orWhere('e.start_date', '<=', $to->toDateString()))
                ->whereNotNull('children.date_of_birth')->where('children.date_of_birth', '>', $from->copy()->subMonths(36)->toDateString())
                ->distinct()->orderBy('children.first_name')->get(['children.id', 'children.first_name', 'children.last_name', 'children.date_of_birth']);
            $lines = [];
            $days = 0;
            foreach ($kids as $k) {
                $last = Carbon::parse($k->date_of_birth, $tz)->addMonths(36)->subDay();   // 35 months and some days
                $until = $last->lt($to) ? $last : $to;
                if ($until->lt($from)) continue;
                $d = SubsidyAmount::scheduledDays((int) $k->id, $from->toDateString(), $until->toDateString());
                if ($d <= 0) continue;
                $days += $d;
                $lines[] = ['child_id' => (int) $k->id, 'name' => trim($k->first_name . ' ' . mb_substr((string) $k->last_name, 0, 1) . '.'), 'days' => $d,
                    'turns_3' => $last->lt($to) ? $last->copy()->addDay()->toDateString() : null];
            }
            $itg = $rate !== null ? round($days * $rate, 2) : null;
            $cls = isset($s['classification_grant']) && $s['classification_grant'] !== null ? (float) $s['classification_grant'] : null;
            $total += (float) $itg + (float) $cls;
            $prov = self::providersOf($agencyId, (int) $h->id);
            $lv = $prov ? StaffCompliance::eceLevels($agencyId, $prov) : [];
            $level = null;
            foreach ($lv as $l) if (! $level || ($l['level'] ?? 0) > ($level['level'] ?? 0)) $level = $l;
            $out[] = ['centre_id' => (int) $h->id, 'name' => $h->name, 'children' => $lines, 'itg_days' => $days, 'itg' => $itg,
                'classification' => $level['label'] ?? null, 'classification_grant' => $cls,
                'retirement' => (bool) ($s['retirement'] ?? false), 'benefits' => (bool) ($s['benefits'] ?? false), 'since' => $s['since'] ?? null, 'notes' => $s['notes'] ?? null];
        }

        return ['month' => $month, 'rate' => $rate, 'rate_note' => $p['infant_toddler']['note'] ?? null, 'homes' => $out, 'total' => round($total, 2),
            'notes' => (array) ($p['notes'] ?? [])];
    }

    public static function itgRate(int $agencyId): ?float
    {
        $s = json_decode((string) DB::table('agencies')->where('id', $agencyId)->value('settings'), true) ?: [];
        $v = $s['ns_home_grants']['itg_rate'] ?? null;
        if ($v !== null && $v !== '') return (float) $v;
        $p = (array) (Jurisdictions::profile('CA-NS')['home_grants']['infant_toddler'] ?? []);

        return isset($p['rate']) && $p['rate'] !== null ? (float) $p['rate'] : null;
    }

    public static function homeSettings(int $centreId): array
    {
        $s = json_decode((string) DB::table('centres')->where('id', $centreId)->value('settings'), true) ?: [];

        return (array) ($s['ns_home_grants'] ?? []);
    }

    // ── the checklists ──────────────────────────────────────────────────

    public static function schemas(): array
    {
        return [
            'ns_consultant_visit'    => self::visit(),
            'ns_provider_assessment' => self::assessment(),
            'ns_play_group'          => self::playGroupForm(),
            'ns_inspection_report'   => self::inspection(),
            'ns_substitute_care'     => self::substitute(),
            'ns_visitor_declaration' => self::declaration(),
            'ns_overnight_approval'  => self::overnight(),
        ];
    }

    private static function ck(string $desc, array $extra = []): array
    {
        return array_merge(['desc' => $desc], $extra);
    }

    private static function base(string $key, string $title, string $title2, bool $needsCentre = true): array
    {
        return ['key' => $key, 'brand' => 'agency', 'title' => $title, 'title2' => $title2, 'confidential' => self::NOT_GOV,
            'accent' => '#1F6080', 'needs_centre' => $needsCentre];
    }

    private static function sign(string $who = 'Family home consultant'): array
    {
        return ['key' => 'sign', 'bar' => 'dark', 'title' => 'SIGNATURES', 'blocks' => [
            ['type' => 'sign', 'columns' => [
                ['id' => 'provider_sig', 'label' => 'Care provider', 'type' => 'text'],
                ['id' => 'provider_sig_date', 'label' => 'Date', 'type' => 'date'],
                ['id' => 'hv_sig', 'label' => $who, 'type' => 'text'],
                ['id' => 'hv_sig_date', 'label' => 'Date', 'type' => 'date'],
            ]],
        ]];
    }

    private static function nonCompliance(): array
    {
        return ['key' => 'nc', 'bar' => 'dark', 'title' => 'NON-COMPLIANCES FOUND', 'blocks' => [
            ['type' => 'intro', 'text' => 'Record every non-compliance, even one fixed during the visit, and how and when it will be put right.'],
            ['type' => 'table', 'columns' => [
                ['id' => 'standard', 'label' => 'Requirement'],
                ['id' => 'found', 'label' => 'What was found', 'w' => 'wide'],
                ['id' => 'action', 'label' => 'Action required', 'w' => 'wide'],
                ['id' => 'due', 'label' => 'Due by'],
                ['id' => 'resolved', 'label' => 'Resolved on'],
            ], 'rows' => 4],
        ]];
    }

    private static function visit(): array
    {
        return self::base('ns_consultant_visit', 'Family Home Consultant Visit', 'Monthly visit — at least once every 30 days') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Care provider / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'visit_kind', 'label' => 'Visit', 'type' => 'select', 'options' => ['Scheduled', 'Unscheduled', 'Designate (consultant away)'], 'w' => 'quarter'],
                    ['id' => 'time_in', 'label' => 'Time in', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'time_out', 'label' => 'Time out', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'children_present', 'label' => 'Children present (number and ages, own children included)', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'adults_present', 'label' => 'Other adults in the home during care (residents, visitors, guests)', 'type' => 'text', 'w' => 'full'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => '1 — NUMBERS, SUPERVISION AND PROGRAM', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Within the family home limits for numbers and ages (the provider\'s own children under 13 count)', ['ref' => 'Reg. 34(1)']),
                    self::ck('Children supervised at all times; no child left alone with a visitor or guest', ['ref' => 'Sec. E 11.3']),
                    self::ck('Daily program and routine suit the children\'s ages; the daily program plan is posted', ['ref' => 'Sec. F']),
                    self::ck('Positive behaviour guidance; the behaviour guidance policy is posted', ['ref' => 'Sec. A']),
                    self::ck('Meals and snacks meet the children\'s needs; the current menu is posted', ['ref' => 'Sec. G 4.2(viii)']),
                    self::ck('Infant and toddler daily records kept and shared with parents (kept 6 months)', ['ref' => 'Sec. G 5.1']),
                ]],
            ]],
            ['key' => 's2', 'bar' => 'dark', 'title' => '2 — HEALTH, SAFETY AND THE HOME', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Home clean, in good repair, safe indoors and out', ['ref' => 'Reg.']),
                    self::ck('No smoking or vaping of tobacco or cannabis in the home or in the children\'s presence while children are in care', ['ref' => 'Sec. E 6.3']),
                    self::ck('Emergency plan, fire drills recorded, working phone and emergency numbers', ['ref' => 'Reg.']),
                    self::ck('Medications and hazardous products locked away', ['ref' => 'Reg.']),
                    self::ck('Incidents and notable situations since the last visit recorded and reported', ['ref' => 'Reg. 30A']),
                    self::ck('Records checks on file for everyone who lives or volunteers in the home; Visitor Declaration signed', ['ref' => 'Reg. 43, Sec. E 11']),
                ]],
            ]],
            ['key' => 's3', 'bar' => 'dark', 'title' => '3 — RECORDS AND POSTINGS', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Each child\'s file complete (application, health questionnaire, consents, emergency contacts, pick-up list)', ['ref' => 'Reg. 30']),
                    self::ck('Most recent Licensing Officer inspection report posted in a visible place', ['ref' => 'Sec. E 5.4']),
                    self::ck('Report of the previous consultant visit posted in a visible place', ['ref' => 'Sec. G 4.2(vi)']),
                    self::ck('Parent committee members and the latest minutes posted; licence, handbook and funding notice posted', ['ref' => 'Sec. G 4.2']),
                    self::ck('Extended hours / overnight care only as approved by the agency; no child over 65 hours a week', ['ref' => 'Sec. E 9']),
                    self::ck('Substitute care arranged only as approved, parents told in advance, within 20 days a year', ['ref' => 'Sec. E 8']),
                    self::ck('Professional development: on track for 5 hours this year', ['ref' => 'Sec. E 10.1']),
                ]],
            ]],
            self::nonCompliance(),
            ['key' => 'support', 'bar' => 'dark', 'title' => 'SUPPORT GIVEN, FOLLOW-UP AND POSTING', 'blocks' => [
                ['type' => 'textareas', 'items' => [
                    ['id' => 'support_given', 'label' => 'Services, advice or resources given during the visit:', 'rows' => 3],
                    ['id' => 'follow_up', 'label' => 'Follow-up needed (what, by whom, by when):', 'rows' => 3],
                ]],
                ['type' => 'head', 'fields' => [
                    ['id' => 'posted_in_home', 'label' => 'A copy of this report left to post in the home', 'type' => 'select', 'options' => ['Yes', 'No — to send'], 'w' => 'half'],
                    ['id' => 'posted_on', 'label' => 'Posted on', 'type' => 'date', 'w' => 'quarter'],
                ]],
            ]],
            self::sign(),
        ]];
    }

    private static function assessment(): array
    {
        return self::base('ns_provider_assessment', 'Yearly Care Provider and Home Assessment', 'Family home child care — annual assessment') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Care provider / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'period_from', 'label' => 'Year from', 'type' => 'date', 'w' => 'quarter'],
                    ['id' => 'period_to', 'label' => 'to', 'type' => 'date', 'w' => 'quarter'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'ASSESSMENT (REG. 14(b), SECTION E 7.1)', 'blocks' => [
                ['type' => 'intro', 'text' => 'Yes = satisfactory; No = a concern (say what in the comments).'],
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Compliance with the Regulations and Ministerial Requirements this year (consultant visits, inspections)'),
                    self::ck('Professional development: at least 5 hours of workshops this year', ['prompts' => ['Hours'], 'ref' => 'Sec. E 10.1']),
                    self::ck('First aid and infant CPR current', ['prompts' => ['Expires']]),
                    self::ck('Records checks current — provider and everyone 18+ living or volunteering in the home', ['ref' => 'Reg. 43']),
                    self::ck('Visitor Declaration on file', ['ref' => 'Sec. E 11']),
                    self::ck('Home safe and suitable; space, equipment and materials suit the children'),
                    self::ck('Program and interactions with children; parent communication'),
                    self::ck('Incidents and complaints this year handled and reported'),
                    self::ck('Substitute care days within 20 this year', ['ref' => 'Sec. E 8.3']),
                ]],
                ['type' => 'head', 'fields' => [
                    ['id' => 'approval', 'label' => 'Outcome', 'type' => 'select', 'options' => ['Continue approval', 'Continue with conditions', 'Do not continue'], 'w' => 'half'],
                ]],
                ['type' => 'textareas', 'items' => [
                    ['id' => 'strengths', 'label' => 'Strengths:', 'rows' => 2],
                    ['id' => 'goals', 'label' => 'Goals and professional development plan for next year:', 'rows' => 3],
                ]],
            ]],
            self::sign('Family home consultant'),
        ]];
    }

    private static function playGroupForm(): array
    {
        return self::base('ns_play_group', 'Monthly Play Group Record', 'Agency play group — Section E 4', false) + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Play group (name or theme)', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'where', 'label' => 'Where', 'type' => 'select', 'options' => ['Agency approved play space', 'A care provider\'s home (weather or road conditions)'], 'w' => 'half'],
                    ['id' => 'time_in', 'label' => 'From', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'time_out', 'label' => 'To', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'adults', 'label' => 'Adults present (number)', 'type' => 'text', 'w' => 'quarter'],
                    ['id' => 'children', 'label' => 'Children present (number)', 'type' => 'text', 'w' => 'quarter'],
                    ['id' => 'providers', 'label' => 'Care providers who came', 'type' => 'text', 'w' => 'full'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'SUMMARY OF PLAY ACTIVITIES', 'blocks' => [
                ['type' => 'textareas', 'items' => [
                    ['id' => 'activities', 'label' => 'Age-appropriate activities:', 'rows' => 4],
                    ['id' => 'notes', 'label' => 'Notes (anything unusual, follow-up):', 'rows' => 2],
                ]],
            ]],
        ]];
    }

    private static function inspection(): array
    {
        return self::base('ns_inspection_report', 'Licensing Inspection Report on File', 'A Licensing Officer\'s inspection of the home — kept while the agency manages it') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Care provider / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'officer', 'label' => 'Licensing Officer', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'kind', 'label' => 'Inspection', 'type' => 'select', 'options' => ['Annual sample (25% of homes)', 'New home - first year', 'Follow-up', 'Complaint', 'Other'], 'w' => 'half'],
                    ['id' => 'result', 'label' => 'Result', 'type' => 'select', 'options' => ['In compliance', 'Non-compliances found'], 'w' => 'quarter'],
                    ['id' => 'posted_on', 'label' => 'Report posted in the home on', 'type' => 'date', 'w' => 'quarter'],
                ]],
            ]],
            self::nonCompliance(),
            ['key' => 'notes', 'bar' => 'dark', 'title' => 'NOTES', 'blocks' => [
                ['type' => 'textareas', 'items' => [
                    ['id' => 'where_kept', 'label' => 'Where the original report is kept (agency file reference):', 'rows' => 1],
                    ['id' => 'notes', 'label' => 'Notes:', 'rows' => 3],
                ]],
            ]],
        ]];
    }

    private static function substitute(): array
    {
        return self::base('ns_substitute_care', 'Substitute Care Record', 'Temporary closure / substitute care — Section E 8') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Care provider / home on leave', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'reason', 'label' => 'Reason', 'type' => 'select', 'options' => ['Illness', 'Family emergency', 'Vacation', 'Appointment', 'Training', 'Other'], 'w' => 'quarter'],
                    ['id' => 'days', 'label' => 'Days of substitute care', 'type' => 'text', 'w' => 'quarter'],
                    ['id' => 'from', 'label' => 'From', 'type' => 'date', 'w' => 'quarter'],
                    ['id' => 'to', 'label' => 'To', 'type' => 'date', 'w' => 'quarter'],
                    ['id' => 'arrangement', 'label' => 'Arrangement', 'type' => 'select', 'options' => ['Substitute care provider in this home', 'Another approved family child-care home', 'Alternate care approved by the agency'], 'w' => 'half'],
                    ['id' => 'substitute', 'label' => 'Substitute (name, or the other home)', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'first_aid_expires', 'label' => 'Substitute\'s first aid and infant CPR expire', 'type' => 'date', 'w' => 'half'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'REQUIREMENTS (SECTION E 8.1-8.3)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Substitute designated by the care provider or the agency and approved by the agency', ['ref' => '8.1(b)(i)']),
                    self::ck('Substitute is at least 18 years old', ['ref' => '8.1(b)(ii)']),
                    self::ck('All records checks required of care providers completed and submitted', ['ref' => '8.1(b)(iii)']),
                    self::ck('Proof of current First Aid and infant CPR on file', ['ref' => '8.1(b)(iv)']),
                    self::ck('Another home: its ratios still comply with Reg. 34(1)', ['ref' => '8.1(a)(i)']),
                    self::ck('Another home: children\'s files moved there, parents told in advance', ['ref' => '8.1(a)(ii)']),
                    self::ck('Parents and the agency told in advance of the substitute and the arrangement', ['ref' => '8.2']),
                ]],
            ]],
            self::sign('Agency (approved by)'),
        ]];
    }

    private static function declaration(): array
    {
        return self::base('ns_visitor_declaration', 'Family Home Child Care Visitor Declaration', 'Section E, Appendix A — signed by the care provider') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Full name', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'address', 'label' => 'Address', 'type' => 'text', 'w' => 'half'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'I DECLARE THAT', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('I have reviewed the requirements for records checks for people who live or volunteer in a family child-care home in the Early Learning and Child Care Regulations.'),
                    self::ck('If I have visitors or overnight guests at my home at any time that children under my care are present, I will never, under any circumstances, leave the children unattended with the visitor or overnight guest.'),
                    self::ck('I will notify the Agency if any regular visitor or overnight guest will be staying at the family child-care home for an extended period when the children will be present.'),
                    self::ck('If a regular visitor or overnight guest will be staying at the family child-care home for more than 6 months, that person must obtain all records checks required under Section 43 of the Regulations and provide a copy of the results to the Agency.'),
                    self::ck('I acknowledge the contents of this Declaration and the information in it is accurate and true.'),
                ]],
                ['type' => 'textareas', 'items' => [
                    ['id' => 'regular_visitors', 'label' => 'Regular visitors or long-stay guests the agency should know about (optional):', 'rows' => 2],
                ]],
            ]],
            ['key' => 'sign', 'bar' => 'dark', 'title' => 'SIGNATURE', 'blocks' => [
                ['type' => 'sign', 'columns' => [
                    ['id' => 'provider_sig', 'label' => 'Care provider', 'type' => 'text'],
                    ['id' => 'provider_sig_date', 'label' => 'Date', 'type' => 'date'],
                    ['id' => 'hv_sig', 'label' => 'Received by (agency)', 'type' => 'text'],
                    ['id' => 'hv_sig_date', 'label' => 'Date', 'type' => 'date'],
                ]],
            ]],
        ]];
    }

    private static function overnight(): array
    {
        return self::base('ns_overnight_approval', 'Extended Hours and Overnight Care Approval', 'Approved in advance by the agency — Section E 9') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Care provider / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'care', 'label' => 'Care', 'type' => 'select', 'options' => ['Extended hours', 'Overnight care', 'Extended hours and overnight care'], 'w' => 'half'],
                    ['id' => 'decision', 'label' => 'Decision', 'type' => 'select', 'options' => ['Approved', 'Not approved', 'Approval withdrawn'], 'w' => 'quarter'],
                    ['id' => 'until', 'label' => 'Approved until (blank = until withdrawn)', 'type' => 'date', 'w' => 'quarter'],
                    ['id' => 'hours', 'label' => 'Hours offered', 'type' => 'text', 'w' => 'half'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'THE HOME ENSURES (SECTION E 9.2)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('No child attends more than 65 hours a week', ['ref' => '9.2(i)']),
                    self::ck('Ratios and group sizes for family homes kept at all hours', ['ref' => '9.2(ii)']),
                    self::ck('The routine and expectations for extended hours are in the parent handbook', ['ref' => '9.2(iii)']),
                    self::ck('An appropriate rest period, including the evening', ['ref' => '9.2(iv)']),
                    self::ck('Quiet, child-centred activities through the evening', ['ref' => '9.2(v)']),
                    self::ck('Healthy meals and snacks for all the hours the child is present', ['ref' => '9.2(vi)']),
                    self::ck('Support and time for personal hygiene', ['ref' => '9.2(vii)']),
                    self::ck('Meets the agency\'s own extended-hours and overnight policy', ['ref' => '9.1, 9.3']),
                ]],
                ['type' => 'textareas', 'items' => [
                    ['id' => 'conditions', 'label' => 'Conditions set by the agency:', 'rows' => 3],
                ]],
            ]],
            self::sign('Agency (approved by)'),
        ]];
    }
}
