<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA RATIOS (2026-12-05, Anthony: warnings only, like Alberta). The rules live in the CA-NS jurisdiction
 * profile (App\Support\Jurisdictions, ratios.engine = 'ns'); RatioRules::evaluate hands a Nova Scotia location here.
 *
 * Early Learning and Child Care Regulations s.2 (age groups), s.15A (family homes), s.34 (ratios and group sizes):
 *  - Full-day (ns_centre_full; the older 'ns_centre' too): the youngest child present decides - infant (under 18
 *    months) 1:4, most 10 in a room; toddler (18-35 months) 1:6, 18; preschooler (36 months+) 1:8, 24. Preschoolers
 *    together with toddlers over 30 months (and no younger child) 1:7, 24.
 *  - Part-day (ns_centre_part): toddlers over 30 months and preschoolers 1:12, 24. A younger child gets a warning.
 *  - School-age (ns_school_age): 1:15, 30; 1:12 with 8 or more pre-primary children or pre-primary only. School closure
 *    days with pre-primary children (1:10) cannot be told apart: said, not checked.
 *  - Family child-care home (ns_fh_home): at most 7 children counting the provider's own; with 4 to 7, at most 3 under
 *    3 years and at most 2 of those infants; at most 3 infants, and then nobody else; school-age only: up to 9.
 *
 * "In school": a child with a school recorded, or old enough by birth date - 5 by December 31 of the school year that
 * started on September 1 (Primary); 4 by then is pre-primary. Staff count from age 16 (s.36(1)): not checked.
 * Unknown birth dates are reported, never guessed. Nothing here blocks anything.
 */
final class NsRatios
{
    private const CENTRE_TYPES = ['ns_centre_full', 'ns_centre_part', 'ns_school_age', 'ns_centre', 'ns_fh_home'];

    public static function applies(array $profile, ?object $centre): bool
    {
        return ($profile['code'] ?? null) === 'CA-NS' && ($profile['ratios']['engine'] ?? null) === 'ns'
            && $centre && in_array((string) ($centre->license_type ?? ''), self::CENTRE_TYPES, true);
    }

    /** The school year a moment falls in: [Sept 1 start, Dec 31 of that year] as dates. */
    public static function schoolYearCutoff(CarbonInterface $when): string
    {
        $y = $when->month >= 9 ? $when->year : $when->year - 1;

        return $y . '-12-31';
    }

    /** 'school' | 'pre_primary' | null (not in school), from the school recorded and the birth date. */
    public static function schoolStatus(?string $dob, ?string $school, CarbonInterface $when): ?string
    {
        $cut = self::schoolYearCutoff($when);
        $age = $dob ? Carbon::parse($dob)->diffInYears(Carbon::parse($cut)) : null;
        if ($age !== null && $age >= 5) return 'school';
        if ($age !== null && $age >= 4) return 'pre_primary';
        if (trim((string) $school) !== '' && $age === null) return 'school';

        return null;
    }

    /**
     * The verdict, in RatioRules' shape. $have / $source = educators present and how they were counted.
     */
    public static function evaluate(object $room, array $profile, object $centre, array $ids, int $have, ?string $source, CarbonInterface $when): array
    {
        $n = count($ids);
        $r = (array) ($profile['ratios'] ?? []);
        $lt = (string) $centre->license_type;
        $out = [
            'children_present' => $n, 'educators_present' => $have, 'educator_source' => $source,
            'jurisdiction' => $profile['code'], 'rule' => 'jurisdiction', 'reason' => null,
            'group_limit' => null, 'over_group' => false, 'group_note' => null,
            'home' => null, 'nap' => null, 'second_adult' => null, 'warnings' => [],
            'required_educators' => 0, 'ratio_target' => "{$room->ratio_educators}:{$room->ratio_children}",
        ];
        if ($n === 0 && $lt !== 'ns_fh_home') return $out;

        $kids = DB::table('children')->whereIn('id', $ids ?: [0])->get(['id', 'date_of_birth', 'family_id', 'school'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'family_id' => (int) $c->family_id,
                'months' => $c->date_of_birth ? (int) Carbon::parse($c->date_of_birth)->diffInMonths($when) : null,
                'school' => self::schoolStatus($c->date_of_birth, $c->school ?? null, $when)])->all();
        $known = array_values(array_filter($kids, fn ($a) => $a['months'] !== null));
        $unknown = $n - count($known);

        if ($lt === 'ns_fh_home') return self::home($out, $profile, (array) ($r['home'] ?? []), (int) $centre->id, $kids, $known, $when);
        if ($lt === 'ns_school_age') return self::schoolAge($out, $profile, (array) ($r['school_age'] ?? []), $kids, $n);
        if ($lt === 'ns_centre_part') {
            $p = (array) ($r['part_day'] ?? []);
            $ratio = max(1, (int) ($p['ratio'] ?? 12));
            $group = (int) ($p['group'] ?? 24);
            $min = (int) ($p['min_months'] ?? 30);
            $out['required_educators'] = (int) ceil($n / $ratio);
            $out['ratio_target'] = '1:' . $ratio;
            $out['reason'] = 'Part-day program: 1:' . $ratio . ', at most ' . $group . ' in a room (' . $profile['label'] . ')';
            self::group($out, $n, $group);
            $young = count(array_filter($known, fn ($a) => $a['months'] <= $min));
            if ($young) $out['warnings'][] = $young . ' child(ren) aged ' . $min . ' months or younger - a part-day program is for toddlers over ' . $min . ' months and preschoolers';
            if ($unknown) $out['warnings'][] = $unknown . ' child(ren) have no date of birth - the age rule cannot be checked for them';

            return $out;
        }

        // Full-day (and the older single 'ns_centre' type): the youngest child decides.
        $bands = (array) ($r['centre'] ?? []);
        if (! $known) {
            $out['rule'] = 'room';
            $out['required_educators'] = (int) ceil($n / max(1, (int) $room->ratio_children));
            $out['warnings'][] = $n . ' child(ren) have no date of birth - the room\'s own ratio is used';

            return $out;
        }
        $youngest = min(array_column($known, 'months'));
        $band = null;
        foreach ($bands as $b) {
            if ($youngest >= (int) $b['min_months'] && ($b['max_months'] === null || $youngest < (int) $b['max_months'])) { $band = $b; break; }
        }
        if (! $band) return $out;
        $ratio = max(1, (int) $band['ratio']);
        $group = (int) ($band['group'] ?? 0);
        $label = $band['label'];
        // Preschoolers with toddlers over 30 months (nobody younger): 1:7, group 24.
        $over = (int) ($r['mixed_toddler_over_months'] ?? 30);
        $mix = (array) ($r['mixed_preschool_toddler'] ?? []);
        $hasPre = count(array_filter($known, fn ($a) => $a['months'] >= 36)) > 0;
        if ($mix && $band['band'] === 'toddler' && $youngest > $over && $hasPre) {
            $ratio = max(1, (int) $mix['ratio']);
            $group = (int) ($mix['group'] ?? $group);
            $label = 'Preschoolers with toddlers over ' . $over . ' months';
        }
        $out['required_educators'] = (int) ceil($n / $ratio);
        $out['ratio_target'] = '1:' . $ratio;
        $out['reason'] = 'Youngest child: ' . $label . ' → 1:' . $ratio . ' (' . $profile['label'] . ', full-day)';
        self::group($out, $n, $group);
        if ($unknown) $out['warnings'][] = $unknown . ' child(ren) have no date of birth - the youngest-child rule may be wrong';

        return $out;
    }

    private static function group(array &$out, int $n, int $group): void
    {
        if ($group <= 0) return;
        $out['group_limit'] = $group;
        $out['over_group'] = $n > $group;
        $out['group_note'] = 'At most ' . $group . ' children in one indoor room';
        if ($out['over_group']) $out['warnings'][] = $n . ' children - over the limit of ' . $group . ' in one room';
    }

    private static function schoolAge(array $out, array $profile, array $s, array $kids, int $n): array
    {
        $base = max(1, (int) ($s['ratio'] ?? 15));
        $pp = count(array_filter($kids, fn ($a) => $a['school'] === 'pre_primary'));
        $ppRatio = max(1, (int) ($s['pre_primary_ratio'] ?? 12));
        $ratio = ($pp >= (int) ($s['pre_primary_at_least'] ?? 8) || ($pp > 0 && $pp === $n)) ? $ppRatio : $base;
        $out['required_educators'] = (int) ceil($n / $ratio);
        $out['ratio_target'] = '1:' . $ratio;
        $out['reason'] = 'School-age program: 1:' . $ratio . ($pp ? ' (' . $pp . ' pre-primary)' : '') . ' (' . $profile['label'] . ')';
        self::group($out, $n, (int) ($s['group'] ?? 30));
        if ($pp && ! empty($s['closure_day_pre_primary_ratio'])) {
            $out['group_note'] = trim(($out['group_note'] ?? '') . '. On a school closure day with pre-primary children the ratio is 1:' . (int) $s['closure_day_pre_primary_ratio'], '. ');
        }
        $young = count(array_filter($kids, fn ($a) => $a['school'] === null));
        if ($young) $out['warnings'][] = $young . ' child(ren) not of school age by their birth date (and no school recorded) - check they belong in a school-age program';

        return $out;
    }

    /** Family child-care home (s.15A, s.34(1)). One provider: the verdict is the composition, not a head count. */
    private static function home(array $out, array $profile, array $h, int $centreId, array $kids, array $known, CarbonInterface $when): array
    {
        // Own children: the provider's enrolled children signed in here, or the birth dates recorded on the home profile.
        $staffIds = DB::table('role_assignments')->where('centre_id', $centreId)->where('active', true)
            ->whereIn('role', ['educator', 'centre_director'])->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $ownFamilies = $staffIds ? DB::table('guardians')->whereIn('user_id', $staffIds)->pluck('family_id')->map(fn ($v) => (int) $v)->all() : [];
        $isOwn = fn ($a) => $a['family_id'] && in_array($a['family_id'], $ownFamilies, true);
        // Recorded own children count only while they are in the home (not marked away now) - Anthony, 2026-12-05.
        $hasRecorded = (bool) OwnChildren::months($centreId, $when);
        $recorded = ! empty($h['own_children_presence'])
            ? OwnChildren::monthsPresent($centreId, $when, AgencyTime::tz((int) DB::table('centres')->where('id', $centreId)->value('agency_id')) ?: 'America/Halifax')
            : OwnChildren::months($centreId, $when);
        $awayN = $hasRecorded ? count(OwnChildren::months($centreId, $when)) - count($recorded) : 0;
        $others = $hasRecorded ? array_values(array_filter($kids, fn ($a) => ! $isOwn($a))) : $kids;
        $all = array_merge(array_map(fn ($a) => ['months' => $a['months'], 'school' => $a['school']], $others),
            array_map(fn ($m) => ['months' => (int) $m, 'school' => null], $recorded));
        $total = count($all);
        $ownN = $hasRecorded ? count($recorded) : count(array_filter($kids, $isOwn));
        $infU = (int) ($h['infant_under_months'] ?? 18);
        $u3m = (int) ($h['under_3_months'] ?? 36);
        $infants = count(array_filter($all, fn ($a) => $a['months'] !== null && $a['months'] < $infU));
        $under3 = count(array_filter($all, fn ($a) => $a['months'] !== null && $a['months'] < $u3m));
        $allSchool = $total > 0 && count(array_filter($all, fn ($a) => $a['school'] === 'school')) === $total;
        $max = $allSchool ? (int) ($h['school_age_only_max'] ?? 9) : (int) ($h['max'] ?? 7);
        $maxInf = (int) ($h['max_infants'] ?? 3);
        $from = (int) ($h['under_3_from_total'] ?? 4);
        $maxU3 = (int) ($h['max_under_3'] ?? 3);
        $maxInfOthers = (int) ($h['max_infants_with_others'] ?? 2);

        $w = [];
        if ($total > $max) $w[] = $total . ' children - over the family home limit of ' . $max . ($allSchool ? ' (school-age only)' : '') . ' (your own children counted)';
        if ($infants > $maxInf) $w[] = $infants . ' infants (under 18 months) - the limit is ' . $maxInf;
        if ($infants >= $maxInf && $total > $infants) $w[] = 'With ' . $maxInf . ' infants no other children may be in care';
        if ($total >= $from && $total <= (int) ($h['max'] ?? 7) && $infants < $maxInf) {
            if ($under3 > $maxU3) $w[] = $under3 . ' children under 3 - with ' . $from . ' to ' . (int) ($h['max'] ?? 7) . ' children the limit is ' . $maxU3;
            if ($infants > $maxInfOthers) $w[] = $infants . ' infants - with ' . $from . ' to ' . (int) ($h['max'] ?? 7) . ' children no more than ' . $maxInfOthers . ' may be infants';
        }
        $out['rule'] = 'jurisdiction_home';
        $out['required_educators'] = $total > 0 ? 1 : 0;
        $out['ratio_target'] = 'max ' . $max . ' (' . $maxU3 . ' under 3, ' . $maxInfOthers . ' infants)';
        $out['reason'] = $profile['label'] . ' family child-care home: ' . $total . ' of ' . $max . ' children' . ($ownN ? ' (incl. ' . $ownN . ' of your own)' : '') . ($awayN ? ' - ' . $awayN . ' of your own away now, not counted' : '')
            . ', ' . $under3 . ' under 3, ' . $infants . ' infants';
        $out['home'] = ['under_2' => $infants, 'under_3' => $under3, 'infants' => $infants, 'own_children' => $ownN, 'own_children_recorded' => count($recorded) + $awayN, 'own_children_away' => $awayN,
            'counted' => $total, 'cap' => $max, 'over_cap' => (bool) $w,
            'own_children_note' => 'Your own children count toward every limit in Nova Scotia while they are in the home - record their birth dates on the home profile (Household residents) and mark one away when they are at school or out.',
            'exemption_note' => $h['confirm'] ?? null];
        $out['warnings'] = $w;
        $unknown = count($kids) - count($known);
        if ($unknown) $out['warnings'][] = $unknown . ' child(ren) have no date of birth - the age limits cannot be checked for them';

        return $out;
    }
}
