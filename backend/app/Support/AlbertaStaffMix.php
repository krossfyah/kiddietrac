<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * WHO IS ON DUTY, AND ARE THEY QUALIFIED? (2026-12-04, Alberta facilities; jurisdiction profile 'staff_mix').
 *
 * For a facility-based location (day care, out-of-school care, preschool - not a day home) this looks at the staff on
 * duty right now - anyone with an active shift in one of its rooms, or clocked in there and not out - who hold an
 * educator or director role, and checks them against the profile:
 *   - during core hours, at least 1 in `level2_one_in` certified Level 2 or higher (ECE levels: StaffCompliance);
 *   - the program supervisor (a director placed at the location) certified Level `supervisor_level`;
 *   - with children signed in, someone on duty with current first aid (`first_aid_always`);
 *   - at least 1 in `first_aid_one_in` of those on duty with current first aid.
 * WARN ONLY: the Room ratios screen shows it beside the rooms; nothing is blocked and no alert is sent. Returns null for
 * any location the rule does not cover, so every other agency's ratio screen is unchanged.
 */
final class AlbertaStaffMix
{
    public const ROLES = ['educator', 'centre_director'];

    public static function forCentre(int $agencyId, object $centre, ?Carbon $at = null): ?array
    {
        $rule = Jurisdictions::forAgency($agencyId)['staff_mix'] ?? null;
        if (! is_array($rule) || ! in_array((string) ($centre->license_type ?? ''), (array) ($rule['only'] ?? []), true)) return null;

        $tz = AgencyTime::tz($agencyId) ?: 'America/Edmonton';
        $now = ($at ?: Carbon::now())->copy()->setTimezone($tz);
        $today = $now->toDateString();
        $centreId = (int) $centre->id;
        $rooms = DB::table('rooms')->where('centre_id', $centreId)->where('active', true)->pluck('id')->map(fn ($v) => (int) $v)->all();

        // On duty: an active shift in one of its rooms now, or an open clock-in at the location today.
        $ids = $rooms ? DB::table('shifts')->whereIn('room_id', $rooms)->where('status', 'active')
            ->where('starts_at', '<=', $now->copy()->utc())->where('ends_at', '>', $now->copy()->utc())->pluck('user_id')->all() : [];
        [$from, $to] = AgencyTime::dayRangeForCentre($centreId, $today);
        $ids = array_merge($ids, DB::table('time_punches')->where('centre_id', $centreId)->where('punched_in_at', '>=', $from)
            ->where('punched_in_at', '<', $to)->whereNull('punched_out_at')->pluck('user_id')->all());
        $ids = array_values(array_unique(array_map('intval', array_filter($ids))));
        // Program staff only: an educator or director here, or agency-wide.
        $ids = $ids ? DB::table('role_assignments')->whereIn('user_id', $ids)->where('active', 1)->whereIn('role', self::ROLES)
            ->where(fn ($q) => $q->where('centre_id', $centreId)->orWhere(fn ($w) => $w->whereNull('centre_id')->where('agency_id', $agencyId)))
            ->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all() : [];

        $levels = StaffCompliance::eceLevels($agencyId, $ids, null, $today);
        $faCode = (string) ($rule['first_aid_code'] ?? 'First_Aid');
        $firstAid = $ids ? DB::table('staff_certifications')->whereIn('user_id', $ids)->where('cert_type', $faCode)->where('active', 1)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $today))->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->all() : [];

        $n = count($ids);
        $l2 = count(array_filter($ids, fn ($u) => ($levels[$u]['level'] ?? 0) >= 2));
        $fa = count($firstAid);
        [$cFrom, $cTo] = (array) ($rule['core_hours'] ?? ['09:00', '16:00']);
        $hm = $now->format('H:i');
        $core = $hm >= $cFrom && $hm < $cTo;
        $l2Need = $n ? (int) ceil($n / max(1, (int) ($rule['level2_one_in'] ?? 3))) : 0;
        $faNeed = $n ? max(! empty($rule['first_aid_always']) ? 1 : 0, (int) ceil($n / max(1, (int) ($rule['first_aid_one_in'] ?? 2)))) : 0;

        $children = 0;
        foreach (DB::table('rooms')->whereIn('id', $rooms ?: [0])->get() as $room) $children += count(RatioRules::childIdsPresent($room));

        // The program supervisor: a director placed at the location, with the highest level among them.
        $dirs = DB::table('role_assignments as ra')->join('users as u', 'u.id', '=', 'ra.user_id')->whereNull('u.deleted_at')
            ->where('ra.centre_id', $centreId)->where('ra.role', 'centre_director')->where('ra.active', 1)
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.preferred_name']);
        $dirLevels = StaffCompliance::eceLevels($agencyId, $dirs->pluck('id')->map(fn ($v) => (int) $v)->all(), null, $today);
        $sup = null;
        foreach ($dirs as $d) {
            $lv = $dirLevels[(int) $d->id]['level'] ?? 0;
            if (! $sup || $lv > $sup['level']) $sup = ['name' => trim(($d->preferred_name ?: $d->first_name) . ' ' . $d->last_name), 'level' => $lv];
        }
        $supLevel = (int) ($rule['supervisor_level'] ?? 3);
        $supOk = $sup !== null && $sup['level'] >= $supLevel;

        $warnings = [];
        if ($n && $core && $l2 < $l2Need) $warnings[] = 'Only ' . $l2 . ' of ' . $n . ' staff on duty are Level 2 or higher - at least 1 in ' . (int) ($rule['level2_one_in'] ?? 3) . ' must be during core hours.';
        if ($children && ! empty($rule['first_aid_always']) && $fa === 0) $warnings[] = 'Children are here and nobody on duty has current first aid on file.';
        elseif ($n && $fa < $faNeed) $warnings[] = $fa . ' of ' . $n . ' staff on duty have current first aid - at least 1 in ' . (int) ($rule['first_aid_one_in'] ?? 2) . ' should.';
        if (! $supOk) $warnings[] = $sup ? $sup['name'] . ' (program supervisor) has no Level ' . $supLevel . ' certification on file.' : 'No program supervisor (director) with Level ' . $supLevel . ' on file for this location.';
        if ($children && ! $n) $warnings[] = 'Children are signed in but no staff are on shift or clocked in here.';
        $noLevel = count(array_filter($ids, fn ($u) => ! isset($levels[$u])));

        return [
            'on_duty' => $n, 'children' => $children, 'core' => $core, 'core_hours' => $cFrom . '-' . $cTo,
            'level2' => $l2, 'level2_need' => $l2Need, 'level2_ok' => ! $core || ! $n || $l2 >= $l2Need,
            'first_aid' => $fa, 'first_aid_need' => $faNeed, 'first_aid_ok' => $fa >= $faNeed,
            'supervisor' => $sup ? $sup['name'] . ($sup['level'] ? ' · Level ' . $sup['level'] : '') : null,
            'supervisor_level' => $supLevel, 'supervisor_ok' => $supOk,
            'warnings' => $warnings,
            'missing_people' => $noLevel ? $noLevel . ' of the staff on duty ' . ($noLevel === 1 ? 'has' : 'have') . ' no ECE certification on file.' : null,
            'confirm' => $rule['confirm'] ?? null,
        ];
    }
}
