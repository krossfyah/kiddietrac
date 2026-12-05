<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ALBERTA FACILITY RATIOS AND GROUP SIZES (2026-12-04; Early Learning and Child Care Regulation, Schedule 1 ss.27-28).
 *
 * RatioRules::evaluate() hands a room here when the agency is CA-AB and the location is a facility-based program
 * (license_type ab_centre / ab_osc / ab_preschool; day homes have their own rule, albertaDayHome). From the profile's
 * 'ratios' block:
 *   - day care (s.27): the row for the age of MOST children present (ties go to the younger row) gives the ratio and
 *     the maximum group size; while children rest the 'rest_ratio' may apply (shown as a note);
 *   - with 3 or more infants (under 19 months) in a group that also has older children, between 08:30 and 16:30: warn
 *     (infants are not to be in a mixed-age group then);
 *   - out-of-school care (s.27.1): 1:15, group of 30;
 *   - preschool programs (s.27.2): 1:6 from 19 months to 3 years, 1:12 from 3 years (majority rule as above);
 *   - s.28: 7 or more children on the premises -> at least 2 adults on site (clocked in);
 *   - the room's own settings: a ratio looser, or a capacity bigger than the group size, than the regulation allows.
 *
 * 'facility_mode' => 'warn' (the default): the room's own ratio still decides "out of ratio" and the alerts; every
 * regulation shortfall is a warning + compliance issue (status "Check staffing", never alerted). 'enforce': the
 * regulation's staff count and group size decide the status, so breach / over-group alerts follow them.
 */
final class AlbertaRatios
{
    public const TYPES = ['ab_centre', 'ab_osc', 'ab_preschool'];
    public const INFANT_UNDER_MONTHS = 19;

    private static array $premises = [];

    public static function applies(array $profile, string $licenseType): bool
    {
        return ($profile['code'] ?? null) === 'CA-AB' && ($profile['ratios']['engine'] ?? null) === 'alberta'
            && in_array($licenseType, self::TYPES, true);
    }

    /** [ratio, group|null, label] for a set of child ages (months), by the majority rule. Pure. */
    public static function rowFor(string $type, array $rules, array $months): ?array
    {
        if ($type === 'ab_osc') {
            $o = $rules['osc'] ?? ['ratio' => 15, 'group' => 30];
            return ['ratio' => (int) $o['ratio'], 'group' => isset($o['group']) ? (int) $o['group'] : null, 'label' => 'Out-of-school care'];
        }
        if ($type === 'ab_preschool') {
            $rows = [];
            foreach ((array) ($rules['preschool_program'] ?? []) as [$from, $to, $ratio]) {
                $rows[] = ['min_months' => (int) $from, 'max_months' => $to === null ? null : (int) $to, 'ratio' => (int) $ratio, 'group' => null,
                    'label' => 'Preschool program, ' . ($to === null ? 'from ' . intdiv((int) $from, 12) . ' years' : $from . ' months to ' . intdiv((int) $to, 12) . ' years')];
            }
        } else {
            $rows = (array) ($rules['centre'] ?? []);
        }
        if (! $rows || ! $months) return null;
        $count = [];
        foreach ($months as $m) {
            foreach ($rows as $i => $r) {
                if ($m >= (int) $r['min_months'] && ($r['max_months'] === null || $m < (int) $r['max_months'])) { $count[$i] = ($count[$i] ?? 0) + 1; break; }
            }
        }
        if (! $count) {   // younger than every preschool row: the youngest row
            $i = 0;
        } else {
            $max = max($count);
            $i = min(array_keys(array_filter($count, fn ($c) => $c === $max)));   // rows run youngest first: a tie takes the younger
        }
        $r = $rows[$i];

        return ['ratio' => (int) $r['ratio'], 'group' => isset($r['group']) ? (int) $r['group'] : null, 'rest_ratio' => $r['rest_ratio'] ?? null,
            'label' => (string) ($r['label'] ?? ''), 'min_months' => (int) $r['min_months'], 'max_months' => $r['max_months']];
    }

    /** Children on the premises and adults clocked in now (s.28), once per location per minute. */
    private static function premises(int $centreId, ?CarbonInterface $at): array
    {
        $key = $centreId . '@' . ($at ? $at->format('Y-m-d H:i') : now()->format('Y-m-d H:i'));
        if (isset(self::$premises[$key])) return self::$premises[$key];
        $kids = [];
        foreach (DB::table('rooms')->where('centre_id', $centreId)->where('active', true)->get() as $r) {
            foreach (RatioRules::childIdsPresent($r, $at) as $id) $kids[(int) $id] = true;
        }
        [$from, $to] = AgencyTime::dayRangeForCentre($centreId, $at ? $at->copy()->setTimezone(AgencyTime::tzForCentre($centreId))->toDateString() : null);
        $q = DB::table('time_punches')->where('centre_id', $centreId)->where('punched_in_at', '>=', $from)->where('punched_in_at', '<', $to);
        $at ? $q->where('punched_in_at', '<=', $at)->where(fn ($w) => $w->whereNull('punched_out_at')->orWhere('punched_out_at', '>=', $at)) : $q->whereNull('punched_out_at');
        $adults = $q->distinct()->count('user_id');

        return self::$premises[$key] = ['children' => count($kids), 'adults' => (int) $adults];
    }

    public static function evaluate(array $out, array $profile, object $room, string $type, int $n, array $known, float $have, ?CarbonInterface $at): array
    {
        $rules = (array) ($profile['ratios'] ?? []);
        $enforce = ($rules['facility_mode'] ?? 'warn') === 'enforce';
        $months = array_map(fn ($a) => (int) $a['months'], $known);
        $row = self::rowFor($type, $rules, $months);
        $issues = (array) ($out['compliance_issues'] ?? []);
        $warn = [];
        $tag = $enforce ? '' : ' (Alberta rule - shown as a warning for now)';

        if ($row) {
            $need = (int) ceil($n / max(1, $row['ratio']));
            $out['alberta'] = ['row' => $row['label'], 'ratio' => $row['ratio'], 'group' => $row['group'], 'required' => $need, 'mode' => $enforce ? 'enforce' : 'warn'];
            $out['reason'] = trim(($out['reason'] ? $out['reason'] . ' · ' : '') . 'Alberta: ' . ($type === 'ab_centre' ? 'most children ' : '')
                . $row['label'] . ' → 1:' . $row['ratio'] . ($row['group'] ? ', group of ' . $row['group'] : ''));
            if ($enforce) {
                $out['rule'] = 'alberta';
                $out['required_educators'] = max((int) $out['required_educators'], $need);
                $out['ratio_target'] = '1:' . $row['ratio'];
            } elseif ($have < $need) {
                $warn[] = $n . ' children need ' . $need . ' staff at 1:' . $row['ratio'] . ' - ' . (int) $have . ' here' . $tag;
                $issues[] = 'ab_ratio';
            }
            if ($row['group']) {
                $out['group_limit'] = $row['group'];
                $out['group_note'] = 'Alberta group size ' . $row['group'];
                if ($n > $row['group']) {
                    if ($enforce) $out['over_group'] = true;
                    else $issues[] = 'ab_group';
                    $warn[] = $n . ' children - over the Alberta group size of ' . $row['group'] . $tag;
                }
            }
            if (! empty($row['rest_ratio']) && $row['rest_ratio'] > $row['ratio']) {
                $out['nap'] = ['allowed' => true, 'required' => (int) ceil($n / (int) $row['rest_ratio']),
                    'note' => 'While the children rest, 1:' . $row['rest_ratio'] . ' (' . (int) ceil($n / (int) $row['rest_ratio']) . ' staff) is allowed'];
            }
        }

        // Infants in a mixed-age group during the day (s.27).
        $mix = $rules['no_infants_in_mixed'] ?? null;
        if ($type === 'ab_centre' && is_array($mix)) {
            $infants = count(array_filter($months, fn ($m) => $m < self::INFANT_UNDER_MONTHS));
            $older = count($months) - $infants;
            $tz = AgencyTime::tzForCentre((int) $room->centre_id);
            $hm = ($at ? $at->copy() : now())->setTimezone($tz)->format('H:i');
            if ($infants >= (int) ($mix['when_infants_at_least'] ?? 3) && $older > 0 && $hm >= $mix['from'] && $hm < $mix['to']) {
                $warn[] = $infants . ' infants (under 19 months) are in a group with ' . $older . ' older ' . ($older === 1 ? 'child' : 'children')
                    . ' - with 3 or more infants they should not be in a mixed-age group between 8:30 AM and 4:30 PM';
                $issues[] = 'ab_infants_mixed';
            }
        }

        // s.28: two adults on the premises from 7 children.
        $two = (int) ($rules['min_two_adults_at'] ?? 0);
        if ($two) {
            $p = self::premises((int) $room->centre_id, $at);
            if ($p['children'] >= $two) {
                $out['second_adult'] = ['required' => true, 'adults_on_site' => $p['adults'], 'met' => $p['adults'] >= 2];
                if ($p['adults'] < 2) {
                    $warn[] = $p['children'] . ' children on the premises - at least 2 adults must be here (' . $p['adults'] . ' clocked in)';
                    $issues[] = 'ab_two_adults';
                }
            }
        }

        // The room's own settings against the row for its youngest age.
        $roomRow = self::rowFor($type, $rules, [(int) ($room->age_min_months ?? 0)]);
        if ($roomRow) {
            $set = (int) $room->ratio_children / max(1, (int) $room->ratio_educators);
            if ($set > $roomRow['ratio']) $warn[] = 'This room is set to ' . (int) $room->ratio_educators . ':' . (int) $room->ratio_children
                . ' - Alberta allows at most 1:' . $roomRow['ratio'] . ' for ' . $roomRow['label'] . '. Change it in the room settings.';
            if ($roomRow['group'] && (int) $room->capacity > $roomRow['group']) $warn[] = 'Room capacity ' . (int) $room->capacity
                . ' is over the Alberta group size of ' . $roomRow['group'] . ' for ' . $roomRow['label'] . '.';
        }
        if (count($known) < $n) $warn[] = ($n - count($known)) . ' child(ren) have no date of birth - the Alberta age rules cannot be checked for them';

        $out['warnings'] = array_values(array_merge((array) $out['warnings'], $warn));
        $out['compliance_issues'] = array_values(array_unique($issues));

        return $out;
    }
}
