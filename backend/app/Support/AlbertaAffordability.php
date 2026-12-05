<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Payroll\PayRuns;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ALBERTA AFFORDABILITY GRANT CLAIMS + ECE WORKFORCE SUPPORTS HOURS (2026-12-04, jurisdiction profile 'affordability').
 *
 * Source: Alberta Child Care Affordability Grant Funding Guide v5.1 (Government of Alberta, June 5, 2026). The grant is
 * claimed monthly in the Child Care Licensing Portal, which has no public API - so this EXPORTS, it never submits. Per
 * child the claim depends on the program type, the age category, and the hours the child is REGISTERED to attend that
 * month (expected hours, excluding vacation and sick days; updated monthly - lower in a first or last month of care):
 *   - 100 or more hours: full time - the parent pays no more than the flat monthly fee ($326.25);
 *   - 50 to 99 hours: part time - no more than $230; funding is 65% of the childcare fee less that fee;
 *   - under 50 hours: no grant, the program sets the fee;
 *   - preschools: up to $100 a child a month off the preschool's own fee;
 *   - a child must attend some of their registered hours in the month to be claimed; a whole month away is claimed as
 *     "zero attendance hours" (medical / public-health absences need the grant team's approval - not handled here);
 *   - full-time kindergarten is not eligible; kindergarten-age children are, for care during school hours.
 * Claims records (name, birthdate, parents' name/phone/email, expected hours, daily attendance, parent fee charged
 * including supplemental fees) are kept six years after the agreement ends: the sheet is built from those records, and
 * "Marked as entered" saves a snapshot in ab_claim_records, which nothing deletes.
 *
 * ESTIMATED GRANT (Anthony, 2026-12-05): each location's Schedule A childcare fee per age category (ab_schedule_fees, from a
 * date) less the flat parent fee - full time: fee - $326.25; part time: the part-time fee (65% of the full-time fee when
 * none is typed) - $230; preschool: up to $100. An estimate only: the licensing portal's figure is final.
 * APPROVED ABSENCE: a child away all month with the grant team's approval (ab_claim_absences) is claimed, not "zero".
 *
 * EVERY RATE, CAP AND THRESHOLD is a platform setting ('ab_affordability', DEFAULTS below), editable by a platform admin
 * without a deploy, and each carries 'confirmed' - false means we could not verify it against a published source and the
 * screens say so (the Workforce Supports 181 hours a month, the kindergarten age date). Nothing here blocks anything.
 */
final class AlbertaAffordability
{
    public const SETTINGS_KEY = 'ab_affordability';

    public const DEFAULTS = [
        'full_time_hours' => 100,
        'part_time_hours' => 50,
        'full_time_parent_fee' => 326.25,
        'part_time_parent_fee' => 230.00,
        'part_time_funding_pct' => 65,
        'preschool_max' => 100.00,
        'fdh_educator_fee_cap' => 550.00,
        'kindergarten_age_by' => '12-31',
        'workforce_min_hours' => 181,
        'source' => 'Alberta Child Care Affordability Grant Funding Guide v5.1 (June 5, 2026)',
        'confirmed' => [
            'full_time_hours' => true, 'part_time_hours' => true, 'full_time_parent_fee' => true, 'part_time_parent_fee' => true,
            'part_time_funding_pct' => true, 'preschool_max' => true, 'fdh_educator_fee_cap' => true,
            'kindergarten_age_by' => false, 'workforce_min_hours' => false,
        ],
    ];

    public const NUMBERS = ['full_time_hours', 'part_time_hours', 'full_time_parent_fee', 'part_time_parent_fee', 'part_time_funding_pct',
        'preschool_max', 'fdh_educator_fee_cap', 'workforce_min_hours'];

    public const LABELS = [
        'full_time_hours' => 'Full time from (registered hours a month)',
        'part_time_hours' => 'Part time from (registered hours a month)',
        'full_time_parent_fee' => 'Flat parent fee, full time ($ a month)',
        'part_time_parent_fee' => 'Flat parent fee, part time ($ a month)',
        'part_time_funding_pct' => 'Part-time funding (% of the childcare fee)',
        'preschool_max' => 'Preschool fee reduction, most ($ a child a month)',
        'fdh_educator_fee_cap' => 'Family day home educator fee cap ($ per educator)',
        'kindergarten_age_by' => 'Kindergarten age: turns 5 by (MM-DD)',
        'workforce_min_hours' => 'Workforce Supports: hours a month to qualify',
    ];

    public const AGE_CATEGORIES = [
        'infant_lt12' => 'Infant (under 12 months)',
        'infant_12_19' => 'Infant (12 to under 19 months)',
        'toddler' => '19 months to under 3 years',
        'three' => '3 years to under 4 years',
        'four' => '4 years, not yet in kindergarten',
        'kindergarten' => 'Kindergarten-age (care during school hours)',
        'school' => 'School-age (grade 1 and up)',
    ];

    public static function applies(?int $agencyId): bool
    {
        return $agencyId > 0 && ! empty(Jurisdictions::profile(Jurisdictions::codeFor((int) $agencyId))['affordability']);
    }

    /** The platform setting merged over the defaults; 'confirmed' per field. */
    public static function settings(): array
    {
        $raw = PlatformSettings::get(self::SETTINGS_KEY);
        $saved = is_string($raw) ? (json_decode($raw, true) ?: []) : (is_array($raw) ? $raw : []);
        $s = array_replace(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS + ['updated_at' => 1, 'updated_by' => 1]));
        $s['confirmed'] = array_replace(self::DEFAULTS['confirmed'], (array) ($saved['confirmed'] ?? []));

        return $s;
    }

    /** Figures still to be confirmed, as labels for the screens. */
    public static function unconfirmed(array $s): array
    {
        $out = [];
        foreach ($s['confirmed'] as $k => $ok) if (! $ok && isset(self::LABELS[$k])) $out[$k] = self::LABELS[$k];

        return $out;
    }

    /** Age category on the first of the claim month. */
    public static function ageCategory(?string $dob, Carbon $monthStart, string $kBy = '12-31'): ?string
    {
        if (! $dob) return null;
        $b = Carbon::parse($dob)->startOfDay();
        // School year: September on. Kindergarten-age = turns 5 by the cut-off date of the school year that has begun.
        $y = $monthStart->month >= 9 ? $monthStart->year : $monthStart->year - 1;
        [$mm, $dd] = array_map('intval', explode('-', preg_match('/^\d{2}-\d{2}$/', $kBy) ? $kBy : '12-31'));
        $cut = Carbon::create($y, $mm, $dd)->startOfDay();
        if ($cut->lt(Carbon::create($y, 9, 1))) $cut->addYear();   // a Jan/Feb cut-off belongs to the next calendar year
        if ($b->copy()->addYears(6)->lte($cut)) return 'school';
        if ($b->copy()->addYears(5)->lte($cut)) return 'kindergarten';
        $m = (int) $b->diffInMonths($monthStart);
        if ($m < 12) return 'infant_lt12';
        if ($m < 19) return 'infant_12_19';
        if ($m < 36) return 'toddler';
        if ($m < 48) return 'three';

        return 'four';
    }

    /** 'full' | 'part' | 'under' | null (not set) */
    public static function hoursCategory(?int $hours, array $s): ?string
    {
        if ($hours === null) return null;
        if ($hours >= (int) $s['full_time_hours']) return 'full';
        if ($hours >= (int) $s['part_time_hours']) return 'part';

        return 'under';
    }

    /** Registered hours in force for a month: the latest row from that month or before (carried forward). */
    public static function registeredHours(array $childIds, int $centreId, string $month): array
    {
        if (! $childIds) return [];
        $rows = DB::table('ab_registered_hours')->where('centre_id', $centreId)->whereIn('child_id', $childIds)
            ->where('from_month', '<=', $month)->orderBy('from_month')->get(['child_id', 'from_month', 'hours']);
        $out = [];
        foreach ($rows as $r) $out[(int) $r->child_id] = ['hours' => (int) $r->hours, 'from' => (string) $r->from_month];

        return $out;
    }

    /** Schedule A fees in force on a date, per age category: [cat => ['full' => ?float, 'part' => ?float, 'from' => date]]. */
    public static function scheduleFees(int $centreId, string $onDate): array
    {
        $rows = DB::table('ab_schedule_fees')->where('centre_id', $centreId)->where('effective_from', '<=', $onDate)
            ->orderBy('effective_from')->orderBy('id')->get(['age_category', 'full_time_fee', 'part_time_fee', 'effective_from']);
        $out = [];
        foreach ($rows as $r) $out[$r->age_category] = ['full' => $r->full_time_fee === null ? null : (float) $r->full_time_fee,
            'part' => $r->part_time_fee === null ? null : (float) $r->part_time_fee, 'from' => (string) $r->effective_from];

        return $out;
    }

    /** Estimated grant for one child: null when it cannot be estimated (no fee on file, not claimed). Pure. */
    public static function estimate(?string $cat, ?array $fee, array $s): ?float
    {
        if (! $fee) return null;
        if ($cat === 'full' && $fee['full'] !== null) return round(max(0, $fee['full'] - (float) $s['full_time_parent_fee']), 2);
        if ($cat === 'part') {
            $pt = $fee['part'] ?? ($fee['full'] !== null ? round($fee['full'] * (float) $s['part_time_funding_pct'] / 100, 2) : null);
            return $pt === null ? null : round(max(0, $pt - (float) $s['part_time_parent_fee']), 2);
        }

        return null;
    }

    /**
     * The month's claim sheet for one location.
     * @return array{lines:array, totals:array}
     */
    public static function sheet(int $agencyId, object $centre, string $month, string $tz): array
    {
        $s = self::settings();
        $start = Carbon::parse($month . '-01', $tz)->startOfDay();
        $end = $start->copy()->endOfMonth()->startOfDay();
        $today = Carbon::now($tz)->startOfDay();
        $monthOver = $today->gt($end);
        $centreId = (int) $centre->id;
        $preschool = (string) ($centre->license_type ?? '') === 'ab_preschool';
        $rooms = DB::table('rooms')->where('centre_id', $centreId)->pluck('id')->map(fn ($v) => (int) $v)->all();

        // Enrolled at some point in the month (claims are history: a child who left mid-month is claimed for it).
        $enrol = $rooms ? DB::table('enrollments as e')->join('children as ch', 'ch.id', '=', 'e.child_id')->whereNull('ch.deleted_at')
            ->whereIn('e.room_id', $rooms)->where('e.start_date', '<=', $end->toDateString())
            ->where(fn ($q) => $q->whereNull('e.end_date')->orWhere('e.end_date', '>=', $start->toDateString()))
            ->orderBy('ch.last_name')->orderBy('ch.first_name')
            ->get(['e.child_id', 'e.start_date', 'e.end_date', 'e.schedule', 'e.monthly_fee', 'ch.first_name', 'ch.last_name', 'ch.preferred_name',
                'ch.date_of_birth', 'ch.family_id', 'ch.ref_no', 'ch.ref_agency_id', 'ch.expected_dropoff_time', 'ch.expected_pickup_time']) : collect();
        $byChild = [];
        foreach ($enrol as $e) {
            $id = (int) $e->child_id;
            if (! isset($byChild[$id])) { $byChild[$id] = $e; $byChild[$id]->fee = 0.0; $byChild[$id]->days = 0; }
            $byChild[$id]->fee += (float) $e->monthly_fee;
            $byChild[$id]->days = max($byChild[$id]->days, count((array) json_decode((string) $e->schedule, true)));
        }
        $ids = array_keys($byChild);

        $reg = self::registeredHours($ids, $centreId, $month);
        $fees = self::scheduleFees($centreId, $start->toDateString());
        $away = $ids ? DB::table('ab_claim_absences')->where('centre_id', $centreId)->where('month', $month)->whereIn('child_id', $ids)
            ->get(['child_id', 'note', 'approval_ref'])->keyBy('child_id') : collect();

        // Attendance: visits per local day, summed.
        [$a, $b] = AgencyTime::spanRange($agencyId, $start->toDateString(), $end->toDateString());
        $ev = $ids ? DB::table('check_events')->whereIn('child_id', $ids)->whereIn('event_type', ['check_in', 'check_out'])
            ->where('occurred_at', '>=', $a)->where('occurred_at', '<', $b)
            ->where(fn ($q) => $q->whereIn('room_id', $rooms ?: [0])->orWhereNull('room_id'))
            ->orderBy('occurred_at')->orderBy('id')->get(['child_id', 'event_type', 'occurred_at']) : collect();
        $days = [];
        foreach ($ev as $e) $days[(int) $e->child_id][Carbon::parse($e->occurred_at, 'UTC')->setTimezone($tz)->toDateString()][] = $e;
        $att = [];
        foreach ($days as $cid => $perDay) {
            $min = 0;
            foreach ($perDay as $evs) $min += ChildVisits::minutes(ChildVisits::pair($evs));
            $att[$cid] = ['minutes' => $min, 'days' => count($perDay)];
        }

        // Parent fees charged: invoices for the month (by period start), not void or draft.
        $charged = [];
        if ($ids) {
            $lines = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
                ->whereIn('l.child_id', $ids)->whereNotIn('i.status', ['void', 'draft'])
                ->whereBetween('i.period_start', [$start->toDateString(), $end->toDateString()])
                ->get(['l.child_id', 'l.line_type', 'l.amount']);
            foreach ($lines as $l) {
                $cid = (int) $l->child_id;
                $charged[$cid] ??= ['care' => 0.0, 'supplemental' => 0.0, 'invoiced' => true];
                if ($l->line_type === 'tuition') $charged[$cid]['care'] += (float) $l->amount;
                elseif (! in_array($l->line_type, ['adjustment', 'subsidy', 'discount', 'credit', 'refund'], true)) $charged[$cid]['supplemental'] += (float) $l->amount;
            }
        }

        // Parents: name, phone, email (claims records), primary first.
        $fam = array_values(array_unique(array_filter(array_map(fn ($e) => (int) $e->family_id, $byChild))));
        $parents = [];
        if ($fam) {
            $g = DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')->whereIn('g.family_id', $fam)->whereNull('u.deleted_at')
                ->orderByDesc('g.is_primary')->orderBy('g.id')->get(['g.family_id', 'u.first_name', 'u.last_name', 'u.phone', 'u.email']);
            foreach ($g as $p) $parents[(int) $p->family_id][] = ['name' => trim($p->first_name . ' ' . $p->last_name), 'phone' => $p->phone, 'email' => $p->email];
        }

        $open = $centre->open_time ? substr((string) $centre->open_time, 0, 5) : null;
        $close = $centre->close_time ? substr((string) $centre->close_time, 0, 5) : null;
        $out = [];
        $t = ['children' => 0, 'full' => 0, 'part' => 0, 'preschool' => 0, 'under' => 0, 'not_set' => 0, 'zero' => 0, 'not_eligible' => 0, 'over_cap' => 0, 'no_fee' => 0,
            'approved_absence' => 0, 'estimated_total' => 0.0, 'no_schedule' => 0];
        foreach ($byChild as $cid => $e) {
            $t['children']++;
            $age = self::ageCategory($e->date_of_birth, $start, (string) $s['kindergarten_age_by']);
            $hrs = $reg[$cid]['hours'] ?? null;
            // A suggestion only: days a week x the child's (or the location's) day x 52/12.
            $from = $e->expected_dropoff_time ?: $open;
            $to = $e->expected_pickup_time ?: $close;
            $dayH = ($from && $to) ? max(0, (strtotime('2000-01-01 ' . $to) - strtotime('2000-01-01 ' . $from)) / 3600) : 9;
            $suggest = $e->days ? (int) round($e->days * $dayH * 52 / 12) : null;
            $cat = $preschool ? 'preschool' : self::hoursCategory($hrs, $s);
            $mins = $att[$cid]['minutes'] ?? 0;
            $attDays = $att[$cid]['days'] ?? 0;
            $care = round((float) ($charged[$cid]['care'] ?? 0), 2);
            $sup = round((float) ($charged[$cid]['supplemental'] ?? 0), 2);
            $abs = $away[$cid] ?? null;
            $flags = [];
            $status = 'claim';
            $cap = null;
            $grant = null;
            if ($age === 'school') { $status = 'not_eligible'; $flags[] = 'School-age (grade 1 and up): not eligible for the grant.'; }
            elseif (! $preschool && $cat === null) { $status = 'not_set'; $flags[] = 'Set the hours this child is registered to attend this month.'; }
            elseif ($cat === 'under') { $status = 'not_eligible'; $flags[] = 'Under ' . (int) $s['part_time_hours'] . ' hours: no grant - the program sets the fee.'; }
            if ($status === 'claim' && $attDays === 0 && $abs) {
                $status = 'approved_absence';
                $flags[] = 'Approved absence' . ($abs->approval_ref ? ' (' . $abs->approval_ref . ')' : '') . ': ' . $abs->note;
            } elseif ($status === 'claim' && $attDays === 0) {
                $status = 'zero';
                $flags[] = $monthOver ? 'No attendance all month: claim zero attendance hours (no grant this month).' : 'No attendance yet this month.';
            } elseif ($abs) {
                $flags[] = 'An approved absence is recorded, but the child attended this month - remove it if it does not apply.';
            }
            if ($cat === 'full') $cap = (float) $s['full_time_parent_fee'];
            elseif ($cat === 'part') $cap = (float) $s['part_time_parent_fee'];
            if ($preschool) {
                $pFee = (float) $e->fee;
                $grant = round(min($pFee, (float) $s['preschool_max']), 2);
                $cap = round(max(0, $pFee - $grant), 2);
            }
            if ($age === 'kindergarten' && $status !== 'not_eligible') $flags[] = 'Kindergarten-age: only care during school hours is claimed; full-time kindergarten is not eligible.';
            if ($cap !== null && $care > $cap + 0.005) {
                $t['over_cap']++;
                $flags[] = 'Fees invoiced this month ($' . number_format($care, 2) . ') are above the $' . number_format($cap, 2) . ($preschool ? ' left after the preschool reduction' : ' cap')
                    . ' - check if billing is weekly or split.';
            }
            if (empty($charged[$cid]) && in_array($status, ['claim', 'zero', 'approved_absence'], true)) { $t['no_fee']++; $flags[] = 'No parent fee invoiced for this month.'; }
            $est = null;
            if (in_array($status, ['claim', 'approved_absence'], true)) {
                $est = $preschool ? $grant : self::estimate($cat, $age ? ($fees[$age] ?? null) : null, $s);
                if ($est === null) $t['no_schedule']++;
                else $t['estimated_total'] += $est;
            }
            if ($status === 'approved_absence') $t['approved_absence']++;
            if ($status === 'claim' || $status === 'approved_absence') $t[$cat === 'preschool' ? 'preschool' : $cat]++;
            elseif ($status === 'zero') $t['zero']++;
            elseif ($status === 'not_set') $t['not_set']++;
            else { $t['not_eligible']++; if ($cat === 'under') $t['under']++; }

            $out[] = [
                'child_id' => $cid, 'ref' => $e->ref_no && $e->ref_agency_id ? RefCode::format((int) $e->ref_agency_id, 'C', (int) $e->ref_no) : null, 'name' => trim(($e->preferred_name ?: $e->first_name) . ' ' . $e->last_name),
                'date_of_birth' => $e->date_of_birth, 'age_category' => $age, 'age_label' => $age ? self::AGE_CATEGORIES[$age] : 'Birthdate not on file',
                'enrolled' => [$e->start_date, $e->end_date],
                'registered_hours' => $hrs, 'registered_from' => $reg[$cid]['from'] ?? null, 'suggested_hours' => $suggest,
                'hours_category' => $cat, 'status' => $status,
                'attended_hours' => round($mins / 60, 1), 'attended_days' => $attDays,
                'parent_fee' => $care, 'supplemental_fees' => $sup, 'fee_cap' => $cap, 'preschool_grant' => $grant,
                'estimated_grant' => $est, 'schedule_fee' => $age ? ($fees[$age] ?? null) : null,
                'absence' => $abs ? ['note' => $abs->note, 'approval_ref' => $abs->approval_ref] : null,
                'parents' => $parents[(int) $e->family_id] ?? [],
                'flags' => $flags,
            ];
        }

        $t['estimated_total'] = round($t['estimated_total'], 2);

        return ['lines' => $out, 'totals' => $t, 'month_over' => $monthOver, 'schedule' => $fees];
    }

    /** Workforce Supports: hours worked in the month by program staff at these locations, with ECE level. */
    public static function workforce(int $agencyId, array $centreIds, string $month, string $tz): array
    {
        $s = self::settings();
        $start = Carbon::parse($month . '-01', $tz);
        $from = $start->toDateString();
        $to = $start->copy()->endOfMonth()->toDateString();
        $ids = DB::table('role_assignments as ra')->join('users as u', 'u.id', '=', 'ra.user_id')->whereNull('u.deleted_at')
            ->where('ra.active', 1)->whereIn('ra.role', AlbertaStaffMix::ROLES)
            ->where(fn ($q) => $q->whereIn('ra.centre_id', $centreIds ?: [0])->orWhere(fn ($w) => $w->whereNull('ra.centre_id')->where('ra.agency_id', $agencyId)))
            ->pluck('u.id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $hours = PayRuns::hoursFor($agencyId, $centreIds ?: [0], $from, $to, $ids);
        $levels = StaffCompliance::eceLevels($agencyId, $ids, null, $to);
        $users = $ids ? DB::table('users')->whereIn('id', $ids)->orderBy('last_name')->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'preferred_name', 'registry_number']) : collect();
        $min = (float) $s['workforce_min_hours'];
        $rows = [];
        foreach ($users as $u) {
            $h = $hours[(int) $u->id] ?? ['minutes' => 0, 'shifts' => 0, 'open' => 0];
            if (! $h['minutes'] && ! $h['open']) continue;   // nobody who did not work here this month
            $hrs = round($h['minutes'] / 60, 2);
            $lv = $levels[(int) $u->id] ?? null;
            $rows[] = [
                'user_id' => (int) $u->id, 'name' => trim(($u->preferred_name ?: $u->first_name) . ' ' . $u->last_name),
                'ece_level' => $lv['level'] ?? null, 'ece_label' => $lv['label'] ?? null, 'certificate' => $u->registry_number,
                'hours' => $hrs, 'shifts' => (int) $h['shifts'], 'open_punches' => (int) $h['open'],
                'meets_hours' => $hrs >= $min,
                'flags' => array_values(array_filter([
                    $lv ? null : 'No ECE certification on file.',
                    $lv && ! $u->registry_number ? 'No ECE certificate number on file.' : null,
                    $h['open'] ? $h['open'] . ' clock-in' . ($h['open'] === 1 ? '' : 's') . ' not clocked out - not counted.' : null,
                ])),
            ];
        }

        return ['rows' => $rows, 'min_hours' => $min, 'min_confirmed' => (bool) $s['confirmed']['workforce_min_hours']];
    }
}
