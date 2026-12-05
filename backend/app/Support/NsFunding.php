<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Payroll\PayRuns;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA CENTRE FUNDING (2026-12-05, Phase 2; jurisdiction profile 'ns_funding'). Three things, all for licensed
 * facilities (never family homes), all from rates in the profile with effective dates and a per-figure 'confirmed' flag:
 *
 * 1. FEE REDUCTION (QIG Operator Guide, "Fee Reductions"): at a FUNDED centre (centres.settings.ns_funding.funded, from a
 *    date) every invoice gets its own line per child - the province's daily reduction for the child's age group / program
 *    x the child's scheduled care days in the period (SubsidyAmount::scheduledDays: booked weekdays, operating days, not
 *    closed), never more than what the family still owes for that child after subsidy and sibling discount. Called by
 *    FamilyInvoice::raise; for any other centre it returns [] before reading anything else, so every other invoice is
 *    unchanged. Funded centres may not add waitlist / registration fees or raise fees (refuse()); existing ones are
 *    listed as warnings (warnings()), never changed.
 * 2. QIG WORKSHEET per fixed 2-week reporting period, in the online claim form's order: Space Information, Fee Reduction,
 *    Wage Compensation (position, level, APP, classification number, step, hours from the time clock, funding rate).
 *    EXPORT ONLY - the form is the Department's; "Mark as submitted" keeps a snapshot (ns_qig_records).
 * 3. CHILD CARE SUBSIDY MONTHLY CLAIM (Terms and Conditions v4.0): per subsidised child, days by category - Present, Sick
 *    (5 a month), Absent (3), Statutory holiday, Vacation (15 per April-March year, 1.25 a month in a first year, +5 for
 *    documented shared custody), Other (caseworker approval) - withdrawals (last day attended), and the claimed amount.
 *    Due by the 15th of the following month; kt:ns-subsidy-reminder rings directors from the 10th.
 */
final class NsFunding
{
    public const PROGRAMS = [
        'infant' => 'Infant (0-18 months)', 'toddler' => 'Toddler (18-35 months)',
        'preschool_part' => 'Preschooler: part day', 'preschool_full' => 'Preschooler: full day',
        'school_age_full' => 'School age: full day', 'school_age_before_after' => 'School age: before and after school',
        'school_age_after' => 'School age: after school only', 'school_age_before' => 'School age: before school only',
    ];
    public const POSITIONS = ['ece' => 'ECE', 'director' => 'Director', 'assistant_director' => 'Assistant Director',
        'inclusion_coordinator' => 'Inclusion Coordinator', 'entry_level' => 'Entry-level', 'untrained' => 'Untrained'];
    public const CENTRE_TYPES = ['ns_centre_full', 'ns_centre_part', 'ns_school_age', 'ns_centre'];

    public static function profile(?int $agencyId): ?array
    {
        $p = $agencyId ? (Jurisdictions::forAgency($agencyId)['ns_funding'] ?? null) : null;

        return is_array($p) ? $p : null;
    }

    public static function applies(?int $agencyId): bool
    {
        return self::profile($agencyId) !== null;
    }

    /** centres.settings.ns_funding: funded (bool), funded_from (Y-m-d), room_programs {room_id: program}. */
    public static function centreSettings(int $centreId): array
    {
        $s = json_decode((string) DB::table('centres')->where('id', $centreId)->value('settings'), true) ?: [];

        return is_array($s['ns_funding'] ?? null) ? $s['ns_funding'] : [];
    }

    /** Funded on $date (null = at any date). False for every centre outside a Nova Scotia agency. */
    public static function funded(int $centreId, ?string $date = null): bool
    {
        $c = DB::table('centres')->where('id', $centreId)->first(['agency_id', 'license_type', 'settings']);
        if (! $c || ! self::applies((int) $c->agency_id) || ! in_array((string) $c->license_type, self::CENTRE_TYPES, true)) return false;
        $s = json_decode((string) $c->settings, true)['ns_funding'] ?? [];
        if (empty($s['funded'])) return false;

        return $date === null || empty($s['funded_from']) || $s['funded_from'] <= $date;
    }

    /** Funded centres of the agency (all, or among $centreIds). */
    public static function fundedCentres(int $agencyId, ?array $centreIds = null): array
    {
        if (! self::applies($agencyId)) return [];
        $q = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at');
        if ($centreIds !== null) $q->whereIn('id', $centreIds ?: [0]);

        return $q->pluck('id')->map(fn ($v) => (int) $v)->filter(fn ($id) => self::funded($id))->values()->all();
    }

    /** The entry of a dated list (each ['from' => Y-m-d, 'to'? => Y-m-d]) in force on $date. */
    public static function inForce(array $list, string $date): ?array
    {
        $hit = null;
        foreach ($list as $e) {
            if (($e['from'] ?? '0000') <= $date && (empty($e['to']) || $e['to'] >= $date) && (! $hit || $e['from'] >= $hit['from'])) $hit = $e;
        }

        return $hit;
    }

    /** The child's program for the fee reduction: a room's set program wins; else by age and the centre's licence. */
    public static function program(?string $dob, string $licenseType, ?int $roomId, array $cs, Carbon $at): ?string
    {
        $set = $roomId ? ($cs['room_programs'][(string) $roomId] ?? null) : null;
        if ($set && isset(self::PROGRAMS[$set])) return $set;
        if (! $dob) return null;
        $m = (int) Carbon::parse($dob)->diffInMonths($at);
        if ($licenseType === 'ns_school_age') return 'school_age_before_after';
        if ($m < 18) return 'infant';
        if ($m < 36) return 'toddler';
        if (NsRatios::schoolStatus($dob, null, $at) === 'school') return 'school_age_full';

        return $licenseType === 'ns_centre_part' ? 'preschool_part' : 'preschool_full';
    }

    /**
     * FamilyInvoice::raise hook: the fee-reduction lines for one family's invoice. $cap: child id => what is left of
     * that child's fee after subsidy and sibling discount. [] for every centre that is not a funded Nova Scotia centre.
     */
    public static function feeReductionLines(int $centreId, $childEnrollments, Carbon $periodStart, Carbon $periodEnd, array $cap): array
    {
        if (! self::funded($centreId)) return [];
        $c = DB::table('centres')->where('id', $centreId)->first(['agency_id', 'license_type']);
        $p = self::profile((int) $c->agency_id);
        $cs = self::centreSettings($centreId);
        $from = $periodStart->toDateString();
        if (! empty($cs['funded_from']) && $cs['funded_from'] > $from) $from = $cs['funded_from'];
        $to = $periodEnd->toDateString();
        if ($from > $to) return [];
        $table = self::inForce((array) ($p['fee_reduction'] ?? []), $from);
        if (! $table) return [];
        $kids = DB::table('children')->whereIn('id', collect($childEnrollments)->pluck('child_id')->all() ?: [0])->get(['id', 'first_name', 'date_of_birth'])->keyBy('id');
        $rooms = DB::table('enrollments')->whereIn('child_id', $kids->keys()->all() ?: [0])->whereNull('end_date')->pluck('room_id', 'child_id');
        $out = [];
        foreach ($kids as $k) {
            $prog = self::program($k->date_of_birth, (string) $c->license_type, isset($rooms[$k->id]) ? (int) $rooms[$k->id] : null, $cs, Carbon::parse($from));
            $rate = $prog ? (float) ($table['rates'][$prog] ?? 0) : 0.0;
            $left = round((float) ($cap[$k->id] ?? 0), 2);
            if ($rate <= 0 || $left <= 0) continue;
            $days = SubsidyAmount::scheduledDays((int) $k->id, $from, $to);
            $amt = round(min($rate * $days, $left), 2);
            if ($amt <= 0) continue;
            $out[] = ['child_id' => (int) $k->id, 'line_type' => 'fee_reduction', 'amount' => -$amt,
                'description' => 'Nova Scotia fee reduction — ' . $k->first_name . ' (' . self::PROGRAMS[$prog] . ', ' . $days . ' day' . ($days === 1 ? '' : 's') . ' × $' . number_format($rate, 2) . ')'
                    . ($amt < round($rate * $days, 2) ? ' — capped at the fee' : '')];
        }

        return $out;
    }

    /**
     * Refuse a NEW waitlist / registration fee or a fee increase at a funded centre ($centreId null = agency-wide: any
     * funded centre). Returns the 422 to send back, or null to carry on. Existing data is only warned about.
     */
    public static function refuse(int $agencyId, ?int $centreId, string $what): ?JsonResponse
    {
        $hit = $centreId ? (self::funded($centreId) ? [$centreId] : []) : self::fundedCentres($agencyId);
        if (! $hit) return null;
        $label = ['increase' => 'Fees cannot be raised', 'registration' => 'Registration fees cannot be charged', 'waitlist' => 'Waitlist fees cannot be charged'][$what] ?? 'This fee cannot be charged';

        return response()->json(['message' => $label . ' at a funded Nova Scotia centre (Quality Investment Grant fee rules). Turn off "Funded centre" on the Nova Scotia funding screen if this location is no longer funded.',
            'errors' => ['fee' => [$label . ' at a funded centre.']]], 422);
    }

    /** Existing data at funded centres that the fee rules do not allow (shown, never changed). */
    public static function warnings(int $agencyId, array $centreIds): array
    {
        $funded = self::fundedCentres($agencyId, $centreIds);
        if (! $funded) return [];
        $w = [];
        $bs = (json_decode((string) DB::table('agencies')->where('id', $agencyId)->value('settings'), true) ?: [])['billing_setup'] ?? [];
        if ((float) ($bs['registration_fee'] ?? 0) > 0) $w[] = 'A registration fee of $' . number_format((float) $bs['registration_fee'], 2) . ' is set in Billing setup. Funded centres may not charge one - set it to 0.';
        $inc = DB::table('tuition_increases')->where('agency_id', $agencyId)->where(fn ($q) => $q->whereIn('centre_id', $funded)->orWhereNull('centre_id'))
            ->where('effective_date', '>=', Carbon::now(AgencyTime::tz($agencyId) ?: 'America/Halifax')->toDateString())->whereNull('applied_at')->count();
        if ($inc) $w[] = $inc . ' scheduled tuition increase' . ($inc === 1 ? '' : 's') . ' would raise fees at a funded centre. Cancel ' . ($inc === 1 ? 'it' : 'them') . ' in Tuition increases.';
        $lines = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')->whereIn('i.centre_id', $funded)
            ->where('i.status', '!=', 'void')->where('i.issued_at', '>=', now()->subYear())
            ->where(fn ($q) => $q->where('l.description', 'like', '%registration%')->orWhere('l.description', 'like', '%waitlist%')->orWhere('l.description', 'like', '%wait list%')->orWhere('l.description', 'like', '%wait-list%'))
            ->count();
        if ($lines) $w[] = $lines . ' invoice line' . ($lines === 1 ? '' : 's') . ' in the last year look like registration or waitlist fees at a funded centre. Check them with your funding agreement.';

        return $w;
    }

    // ---- QIG worksheet --------------------------------------------------------------------------------------------

    /** The fixed reporting periods: [['n' => 1, 'from' => Y-m-d, 'to' => Y-m-d], ...]. */
    public static function periods(array $p): array
    {
        $out = [];
        foreach ((array) ($p['qig']['periods'] ?? []) as $year) {
            foreach ((array) $year['list'] as $i => [$f, $t]) $out[] = ['n' => $i + 1, 'year' => $year['year'], 'from' => $f, 'to' => $t, 'confirmed' => (bool) ($year['confirmed'] ?? false), 'numbered' => (bool) ($year['numbering_confirmed'] ?? false)];
        }

        return $out;
    }

    public static function periodFor(array $p, string $date): ?array
    {
        $last = null;
        foreach (self::periods($p) as $x) {
            if ($x['from'] <= $date && $x['to'] >= $date) return $x;
            if ($x['to'] < $date) $last = $x;
        }

        return $last;
    }

    /** NS classification level for QIG: 1-3, School-Age Approval counts as the Level 2 row; null = not classified. */
    public static function qigLevels(int $agencyId, array $ids, string $date): array
    {
        $lv = [];
        foreach (StaffCompliance::eceLevels($agencyId, $ids, null, $date) as $u => $x) $lv[$u] = ['level' => (int) $x['level'], 'label' => $x['label']];
        foreach (DB::table('staff_certifications')->whereIn('user_id', $ids ?: [0])->whereIn('cert_type', ['NS_SCHOOL_AGE', 'NS_ECE_ENTRY'])->where('active', 1)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $date))->get(['user_id', 'cert_type']) as $r) {
            $u = (int) $r->user_id;
            if ($r->cert_type === 'NS_SCHOOL_AGE' && ($lv[$u]['level'] ?? 0) < 2) $lv[$u] = ['level' => 2, 'label' => 'School-Age Approval'];
            if ($r->cert_type === 'NS_ECE_ENTRY' && ! isset($lv[$u])) $lv[$u] = ['level' => 0, 'label' => 'Entry level'];
        }

        return $lv;
    }

    public static function worksheet(int $agencyId, object $centre, array $period, string $tz): array
    {
        $p = (array) self::profile($agencyId);
        $centreId = (int) $centre->id;
        $from = $period['from']; $to = $period['to'];
        $cs = self::centreSettings($centreId);
        $funded = self::funded($centreId, $to);
        $roomRows = DB::table('rooms')->where('centre_id', $centreId)->where('active', true)->get(['id', 'name', 'capacity', 'age_min_months', 'age_max_months']);
        $roomIds = $roomRows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $at = Carbon::parse($from, $tz);

        // Enrolled children and their program on the period's first day.
        $en = DB::table('enrollments as e')->join('children as ch', 'ch.id', '=', 'e.child_id')
            ->whereIn('e.room_id', $roomIds ?: [0])->whereNull('ch.deleted_at')->where('ch.enrollment_status', 'enrolled')
            ->where(fn ($q) => $q->whereNull('e.start_date')->orWhere('e.start_date', '<=', $to))->where(fn ($q) => $q->whereNull('e.end_date')->orWhere('e.end_date', '>=', $from))
            ->get(['e.child_id', 'e.room_id', 'e.monthly_fee', 'ch.date_of_birth'])->unique('child_id');
        $groups = [];
        $daysTotal = 0;
        $feeTable = self::inForce((array) ($p['fee_reduction'] ?? []), $from);
        foreach ($en as $e) {
            $g = self::program($e->date_of_birth, (string) $centre->license_type, (int) $e->room_id, $cs, $at) ?? 'unknown';
            $days = SubsidyAmount::scheduledDays((int) $e->child_id, $from, $to);
            $groups[$g] ??= ['program' => $g, 'label' => self::PROGRAMS[$g] ?? 'Birthdate not on file', 'children' => 0, 'days' => 0, 'fees' => [], 'rate' => $feeTable['rates'][$g] ?? null];
            $groups[$g]['children']++;
            $groups[$g]['days'] += $days;
            $daysTotal += $days;
            if ((float) $e->monthly_fee > 0) $groups[$g]['fees'][] = round((float) $e->monthly_fee / 21.75, 2);
        }
        $feeRows = [];
        foreach (self::PROGRAMS + ['unknown' => 'Birthdate not on file'] as $k => $label) {
            if (! isset($groups[$k])) continue;
            $g = $groups[$k];
            $daily = $g['fees'] ? round(array_sum($g['fees']) / count($g['fees']), 2) : null;
            $feeRows[] = ['program' => $k, 'label' => $g['label'], 'children' => $g['children'], 'days_enrolled' => $g['days'], 'daily_fee' => $daily,
                'reduction_rate' => $g['rate'] !== null ? (float) $g['rate'] : null, 'reduction' => $g['rate'] !== null && $funded ? round($g['days'] * (float) $g['rate'], 2) : null];
        }

        // Space information: capacity by room age range, average daily attendance, vacancy, waitlist, hours.
        $cap = [];
        foreach ($roomRows as $r) {
            $band = $r->age_max_months !== null && (int) $r->age_max_months <= 18 ? 'Infant' : ($r->age_max_months !== null && (int) $r->age_max_months <= 36 ? 'Toddler'
                : ((int) ($r->age_min_months ?? 0) >= 60 || $centre->license_type === 'ns_school_age' ? 'School age' : 'Preschool'));
            $cap[$band] = ($cap[$band] ?? 0) + (int) $r->capacity;
        }
        [$a, $b] = AgencyTime::spanRange($agencyId, $from, $to);
        $present = DB::table('check_events')->whereIn('room_id', $roomIds ?: [0])->where('event_type', 'check_in')->where('occurred_at', '>=', $a)->where('occurred_at', '<', $b)
            ->get(['child_id', 'occurred_at']);
        $perDay = [];
        foreach ($present as $ev) $perDay[Carbon::parse($ev->occurred_at, 'UTC')->setTimezone($tz)->toDateString()][(int) $ev->child_id] = true;
        $opDays = 0;
        for ($d = Carbon::parse($from); $d->toDateString() <= $to; $d->addDay()) if (Closures::isOperatingDay($centreId, $d->toDateString()) && ! Closures::isClosed($centreId, $d->toDateString())) $opDays++;
        $avg = $opDays ? round(array_sum(array_map('count', $perDay)) / $opDays, 1) : 0;
        $licensed = (int) ($centre->license_capacity ?? 0) ?: array_sum($cap);
        $waitlist = DB::table('children')->join('families', 'families.id', '=', 'children.family_id')->where('families.centre_id', $centreId)
            ->where('children.enrollment_status', 'waitlist')->whereNull('children.deleted_at')->count();
        $hours = $centre->open_time && $centre->close_time ? round((strtotime((string) $centre->close_time) - strtotime((string) $centre->open_time)) / 3600, 2) : null;
        $space = ['capacity_by_group' => $cap, 'licensed_capacity' => $licensed, 'enrolled' => $en->count(), 'average_daily_enrolment' => $avg,
            'operating_days' => $opDays, 'vacancy' => max(0, $licensed - $en->count()), 'waitlist' => $waitlist,
            'operating_hours' => $centre->open_time && $centre->close_time ? substr((string) $centre->open_time, 0, 5) . '-' . substr((string) $centre->close_time, 0, 5) : null, 'hours_per_day' => $hours];

        // Wage compensation: everyone with paid time here in the period.
        $rates = self::inForce((array) ($p['qig']['rates'] ?? []), $to) ?? [];
        $ids = DB::table('role_assignments')->where('active', 1)->whereIn('role', ['educator', 'centre_director'])
            ->where(fn ($q) => $q->where('centre_id', $centreId)->orWhere(fn ($w) => $w->whereNull('centre_id')->where('agency_id', $agencyId)))
            ->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $hrs = PayRuns::hoursFor($agencyId, [$centreId], $from, $to, $ids);
        $lv = self::qigLevels($agencyId, $ids, $to);
        $place = DB::table('ns_qig_staff')->where('centre_id', $centreId)->whereIn('user_id', $ids ?: [0])->get()->keyBy('user_id');
        $dirIds = DB::table('role_assignments')->where('centre_id', $centreId)->where('role', 'centre_director')->where('active', 1)->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $users = $ids ? DB::table('users')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'preferred_name', 'registry_number']) : collect();
        $staff = [];
        $fundTotal = 0.0;
        foreach ($users as $u) {
            $uid = (int) $u->id;
            $h = $hrs[$uid] ?? null;
            if (! $h || (! $h['minutes'] && ! $h['open'])) continue;
            $pl = $place[$uid] ?? null;
            $level = $lv[$uid]['level'] ?? null;
            $pos = $pl->position ?? (in_array($uid, $dirIds, true) ? 'director' : ($level ? 'ece' : ($level === 0 ? 'entry_level' : 'untrained')));
            $step = $pl && $pl->step ? (int) $pl->step : null;
            $rate = null;
            $flags = [];
            if (in_array($pos, ['entry_level', 'untrained'], true)) {
                $rate = isset($rates[$pos]) ? (float) $rates[$pos] : null;
            } elseif ($level && $step) {
                $scale = $pos === 'director' ? 'director' : (in_array($pos, ['assistant_director', 'inclusion_coordinator'], true) ? 'assistant_director' : 'ece');
                $rate = isset($rates[$scale][$level][$step - 1]) ? (float) $rates[$scale][$level][$step - 1] : null;
            }
            if (! $level && ! in_array($pos, ['entry_level', 'untrained'], true)) $flags[] = 'No classification on file - funded at the untrained or entry-level rate.';
            if ($level && ! $step && ! in_array($pos, ['entry_level', 'untrained'], true)) $flags[] = 'Set the step on the wage scale (1-5).';
            if ($level && ! $u->registry_number) $flags[] = 'No classification number on file.';
            if ($h['open']) $flags[] = $h['open'] . ' clock-in' . ($h['open'] === 1 ? '' : 's') . ' not clocked out - not counted.';
            $hours2 = round($h['minutes'] / 60, 2);
            $app = $pl && $pl->app && $level >= 2;
            $est = $rate !== null ? round($hours2 * ($rate + ($app ? (float) ($rates['app_premium'] ?? 0) : 0)), 2) : null;
            if ($est !== null) $fundTotal += $est;
            $staff[] = ['user_id' => $uid, 'name' => trim(($u->preferred_name ?: $u->first_name) . ' ' . $u->last_name), 'position' => $pos,
                'position_label' => self::POSITIONS[$pos] ?? $pos, 'level' => $level, 'level_label' => $lv[$uid]['label'] ?? 'Not classified', 'app' => (bool) ($pl->app ?? false),
                'classification_number' => $u->registry_number, 'step' => $step, 'hours' => $hours2, 'rate' => $rate, 'estimate' => $est, 'flags' => $flags];
        }

        return [
            'period' => $period, 'funded' => $funded, 'space' => $space, 'fee_reduction' => $feeRows,
            'fee_reduction_total' => $funded ? round(array_sum(array_map(fn ($r) => (float) ($r['reduction'] ?? 0), $feeRows)), 2) : null,
            'staff' => $staff, 'wage_estimate_total' => round($fundTotal, 2),
            'rates' => ['fee_reduction' => $feeTable, 'qig' => $rates],
            'unconfirmed' => array_values(array_merge(($feeTable['confirmed'] ?? false) ? [] : ['Fee reduction rates'], (array) ($rates['unconfirmed'] ?? []), $period['confirmed'] ? [] : ['Reporting period dates'], ($period['numbered'] ?? false) ? [] : ['Reporting period numbering (1 to 27 here) against the online claim form'])),
            'notes' => (array) ($p['qig']['notes'] ?? []),
        ];
    }

    // ---- Child Care Subsidy monthly claim -------------------------------------------------------------------------

    /** Vacation days allowed this April-March year: 15, or 1.25 a month from the enrolment month in a first year; +5 documented. */
    public static function vacationAllowance(array $sp, ?string $enrolledFrom, string $monthStart, bool $extra): float
    {
        $fyStartMonth = (int) ($sp['fiscal_year_starts_month'] ?? 4);
        $m = Carbon::parse($monthStart);
        $fy = Carbon::create($m->month >= $fyStartMonth ? $m->year : $m->year - 1, $fyStartMonth, 1);
        $base = (float) ($sp['vacation_per_year'] ?? 15);
        if ($enrolledFrom && $enrolledFrom > $fy->toDateString()) {
            $months = Carbon::parse($enrolledFrom)->startOfMonth()->diffInMonths($fy->copy()->addYear()) ;
            $base = min($base, round((int) $months * (float) ($sp['vacation_first_year_per_month'] ?? 1.25), 2));
        }

        return $base + ($extra ? (float) ($sp['vacation_shared_custody_extra'] ?? 5) : 0);
    }

    public static function subsidyClaim(int $agencyId, object $centre, string $month, string $tz): array
    {
        $sp = (array) (self::profile($agencyId)['subsidy'] ?? []);
        $centreId = (int) $centre->id;
        $start = Carbon::parse($month . '-01', $tz);
        $from = $start->toDateString();
        $to = $start->copy()->endOfMonth()->toDateString();
        $fyStartMonth = (int) ($sp['fiscal_year_starts_month'] ?? 4);
        $fy = Carbon::create($start->month >= $fyStartMonth ? $start->year : $start->year - 1, $fyStartMonth, 1)->toDateString();
        $roomIds = DB::table('rooms')->where('centre_id', $centreId)->pluck('id')->map(fn ($v) => (int) $v)->all();

        $subs = DB::table('subsidies as s')->join('children as ch', 'ch.id', '=', 's.child_id')->whereNull('ch.deleted_at')
            ->where('s.centre_id', $centreId)->where('s.active', true)->whereNull('s.removed_at')
            ->where('s.valid_from', '<=', $to)->where(fn ($q) => $q->whereNull('s.valid_to')->orWhere('s.valid_to', '>=', $from))
            ->orderBy('ch.last_name')->orderBy('ch.first_name')
            ->get(['s.id', 's.child_id', 's.case_number', 's.amount_basis', 's.daily_amount', 's.monthly_amount', 's.valid_from', 's.valid_to', 'ch.first_name', 'ch.last_name', 'ch.date_of_birth'])
            ->unique('child_id');
        $ids = $subs->pluck('child_id')->map(fn ($v) => (int) $v)->all();
        $extra = DB::table('ns_subsidy_children')->whereIn('child_id', $ids ?: [0])->get()->keyBy('child_id');
        $enrol = DB::table('enrollments')->whereIn('child_id', $ids ?: [0])->whereIn('room_id', $roomIds ?: [0])->orderBy('start_date')
            ->get(['child_id', 'start_date', 'end_date'])->groupBy('child_id');

        // Days present (local days with a check-in here) and absences by reason, this month and since April 1.
        [$a, $b] = AgencyTime::spanRange($agencyId, $from, $to);
        $present = [];
        foreach (DB::table('check_events')->whereIn('child_id', $ids ?: [0])->where('event_type', 'check_in')->where('occurred_at', '>=', $a)->where('occurred_at', '<', $b)
            ->where(fn ($q) => $q->whereIn('room_id', $roomIds ?: [0])->orWhereNull('room_id'))->get(['child_id', 'occurred_at']) as $ev) {
            $present[(int) $ev->child_id][Carbon::parse($ev->occurred_at, 'UTC')->setTimezone($tz)->toDateString()] = true;
        }
        $abs = DB::table('child_absences')->whereIn('child_id', $ids ?: [0])->whereBetween('absent_on', [$fy, $to])->get(['child_id', 'absent_on', 'reason']);
        $closed = Closures::map([$centreId], $from, $to);
        $working = 0;
        for ($d = Carbon::parse($from); $d->toDateString() <= $to; $d->addDay()) if (Closures::isOperatingDay($centreId, $d->toDateString())) $working++;
        $map = ['sick' => 'sick', 'vacation' => 'vacation', 'holiday' => 'vacation', 'appointment' => 'absent', 'family' => 'absent', 'other' => 'other'];

        $lines = [];
        $tot = ['children' => 0, 'days' => 0, 'amount' => 0.0, 'flags' => 0];
        foreach ($subs as $s) {
            $cid = (int) $s->child_id;
            $x = $extra[$cid] ?? null;
            $ens = $enrol[$cid] ?? collect();
            $firstStart = optional($ens->first())->start_date;
            $ended = $ens->filter(fn ($e) => $e->end_date && $e->end_date >= $from && $e->end_date <= $to)->sortByDesc('end_date')->first();
            $open = $ens->first(fn ($e) => ! $e->end_date || $e->end_date > $to);
            $withdrawn = $ended && ! $open ? $ended->end_date : null;
            $lastDay = $withdrawn ?: $to;
            $p = count(array_filter(array_keys($present[$cid] ?? []), fn ($d) => $d <= $lastDay));
            $cnt = ['sick' => 0, 'absent' => 0, 'vacation' => 0, 'other' => 0];
            $vacYear = 0;
            foreach ($abs->where('child_id', $cid) as $r) {
                $cat = $map[(string) $r->reason] ?? 'other';
                if ($cat === 'vacation' && $r->absent_on < $from) $vacYear++;
                if ($r->absent_on >= $from && $r->absent_on <= $lastDay && ! isset($present[$cid][$r->absent_on])) $cnt[$cat]++;
            }
            $stat = 0; $closedOther = 0;
            foreach ($closed[$centreId] ?? [] as $date => $cl) {
                if ($date > $lastDay || $date < max($from, (string) $s->valid_from) || ! Closures::isOperatingDay($centreId, $date)) continue;
                if (in_array((string) $cl->closure_type, ['stat_holiday', 'holiday'], true)) $stat++; else $closedOther++;
            }
            $sickMax = (int) ($sp['sick_max'] ?? 5) + (($x && $x->extra_sick_month === $month) ? (int) $x->extra_sick_days : 0);
            $vacAllow = self::vacationAllowance($sp, $firstStart, $from, (bool) ($x->extra_vacation ?? false));
            $vacLeft = max(0, $vacAllow - $vacYear);
            $claim = ['present' => min($p, $working), 'sick' => min($cnt['sick'], $sickMax), 'absent' => min($cnt['absent'], (int) ($sp['absent_max'] ?? 3)),
                'holiday' => $stat, 'vacation' => (int) min($cnt['vacation'], floor($vacLeft)), 'other' => 0];
            $days = min(array_sum($claim), $working);
            $rate = $s->amount_basis === 'daily' ? (float) $s->daily_amount : null;
            $amount = $rate !== null ? round($days * $rate, 2) : null;
            $flags = [];
            if ($cnt['sick'] > $sickMax) $flags[] = ($cnt['sick'] - $sickMax) . ' sick day(s) over the ' . $sickMax . ' allowed - not claimed unless the caseworker approves more.';
            if ($cnt['absent'] > (int) ($sp['absent_max'] ?? 3)) $flags[] = ($cnt['absent'] - (int) ($sp['absent_max'] ?? 3)) . ' absent day(s) over the 3 allowed - not claimed.';
            if ($cnt['vacation'] > $claim['vacation']) $flags[] = ($cnt['vacation'] - $claim['vacation']) . ' vacation day(s) over what is left this year (' . rtrim(rtrim(number_format($vacLeft, 2), '0'), '.') . ') - not claimed.';
            if ($closedOther) $flags[] = $closedOther . ' day(s) the centre was closed for another reason (storm, emergency) - "Other" days, claimed only with the caseworker approving them.';
            if ($cnt['other']) $flags[] = $cnt['other'] . ' "other" day(s) need the caseworker\'s approval before they are claimed.';
            if ($withdrawn) $flags[] = 'Withdrawn - last day ' . Carbon::parse($withdrawn)->format('M j') . '. Report the withdrawal on the claim; no days after it are paid.';
            if ($rate === null) $flags[] = 'No daily government subsidy rate on file (the subsidy is set as a monthly amount) - enter the claimed amount from the Department\'s claim.';
            if (! ($x->client_id ?? null) && ! $s->case_number) $flags[] = 'No Client ID number on file.';
            $tot['children']++; $tot['days'] += $days; $tot['amount'] += (float) $amount; $tot['flags'] += count($flags);
            $lines[] = ['child_id' => $cid, 'name' => trim($s->first_name . ' ' . $s->last_name), 'client_id' => $x->client_id ?? $s->case_number,
                'type_of_care' => $x->type_of_care ?? null, 'recorded' => ['present' => $p] + $cnt + ['holiday' => $stat], 'claim' => $claim, 'days' => $days,
                'rate' => $rate, 'amount' => $amount, 'withdrawn' => $withdrawn, 'vacation_allowance' => $vacAllow, 'vacation_used_before' => $vacYear,
                'extra_vacation' => (bool) ($x->extra_vacation ?? false), 'flags' => $flags];
        }
        $tot['amount'] = round($tot['amount'], 2);
        $due = $start->copy()->addMonth()->setDay((int) ($sp['claim_due_day'] ?? 15))->toDateString();

        return ['month' => $month, 'working_days' => $working, 'due' => $due, 'lines' => $lines, 'totals' => $tot,
            'limits' => ['sick' => (int) ($sp['sick_max'] ?? 5), 'absent' => (int) ($sp['absent_max'] ?? 3), 'vacation_per_year' => (float) ($sp['vacation_per_year'] ?? 15)],
            'confirmed' => (bool) ($sp['confirmed'] ?? false), 'source' => $sp['source'] ?? null];
    }
}
