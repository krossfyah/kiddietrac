<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA STAFF MIX (2026-12-05, Phase 2; jurisdiction profile 'ns_staff_mix'). A separate class from AlbertaStaffMix
 * on purpose: Alberta's output stays byte-identical. Licensed facilities (full-day, part-day, school-age) only - never a
 * family home - and WARN ONLY, like the ratios: shown beside the rooms on the Room ratios screen.
 *
 *  - Reg. 36(4): at least 2/3 of the staff required by the ratios must hold Level 1, 2 or 3 (a school-age program: or
 *    School-Age Approval). Need = required staff x 0.66 rounded half up; Reg. 36(5): with 2 staff, 1 classified.
 *  - Reg. 40(1)-(2): the director holds Level 2 or 3 (school-age only: or School-Age Approval); a director who began
 *    before May 1, 2012 may hold Level 1 (centres.settings.ns_staffing.director_before_2012).
 *  - Reg. 35(2)-(3): the director or the designated acting director is present during all operating hours.
 *  - Reg. 40(3)-(4): an acting director needs Level 1 for under 3 weeks; 3 weeks or more needs the director's
 *    qualifications (or Minister approval). The Manual's "In Practice" note asks Level 2/3 of a designate who started
 *    after May 1, 2012 - recorded in 'confirm', not enforced (the regulation text is what is checked).
 * Returns ['chips' => [[ok, text]], 'warnings' => [...]] - mixStrip renders chips when present.
 */
final class NsStaffMix
{
    public const ROLES = ['educator', 'centre_director'];

    /** centres.settings.ns_staffing: acting_director_id, acting_since (Y-m-d), director_before_2012 (bool). */
    public static function settings(int $centreId): array
    {
        $s = json_decode((string) DB::table('centres')->where('id', $centreId)->value('settings'), true) ?: [];

        return is_array($s['ns_staffing'] ?? null) ? $s['ns_staffing'] : [];
    }

    public static function forCentre(int $agencyId, object $centre, ?Carbon $at = null): ?array
    {
        $rule = Jurisdictions::forAgency($agencyId)['ns_staff_mix'] ?? null;
        if (! is_array($rule) || ! in_array((string) ($centre->license_type ?? ''), (array) ($rule['only'] ?? []), true)) return null;

        $tz = AgencyTime::tz($agencyId) ?: 'America/Halifax';
        $now = ($at ?: Carbon::now())->copy()->setTimezone($tz);
        $today = $now->toDateString();
        $centreId = (int) $centre->id;
        $schoolAge = (string) $centre->license_type === 'ns_school_age';
        $roomRows = DB::table('rooms')->where('centre_id', $centreId)->where('active', true)->get();
        $rooms = $roomRows->pluck('id')->map(fn ($v) => (int) $v)->all();

        // On duty: an active shift in one of its rooms now, or an open clock-in here today (the same reading as Alberta's).
        $ids = $rooms ? DB::table('shifts')->whereIn('room_id', $rooms)->where('status', 'active')
            ->where('starts_at', '<=', $now->copy()->utc())->where('ends_at', '>', $now->copy()->utc())->pluck('user_id')->all() : [];
        [$from, $to] = AgencyTime::dayRangeForCentre($centreId, $today);
        $ids = array_merge($ids, DB::table('time_punches')->where('centre_id', $centreId)->where('punched_in_at', '>=', $from)
            ->where('punched_in_at', '<', $to)->whereNull('punched_out_at')->pluck('user_id')->all());
        $ids = array_values(array_unique(array_map('intval', array_filter($ids))));
        $ids = $ids ? DB::table('role_assignments')->whereIn('user_id', $ids)->where('active', 1)->whereIn('role', self::ROLES)
            ->where(fn ($q) => $q->where('centre_id', $centreId)->orWhere(fn ($w) => $w->whereNull('centre_id')->where('agency_id', $agencyId)))
            ->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all() : [];

        $levels = StaffCompliance::eceLevels($agencyId, $ids, null, $today);
        $saa = self::holders($ids, (string) ($rule['school_age_code'] ?? 'NS_SCHOOL_AGE'), $today);
        $classified = fn (int $u) => ($levels[$u]['level'] ?? 0) >= 1 || ($schoolAge && in_array($u, $saa, true));

        // Staff the ratios require now, room by room (NsRatios through RatioRules), and the children here.
        $required = 0;
        $children = 0;
        foreach ($roomRows as $room) {
            $kids = RatioRules::childIdsPresent($room, $now->copy()->utc());   // UTC: compared with stored times
            $children += count($kids);
            if (! $kids) continue;
            $r = RatioRules::evaluate($room, $now->copy()->utc(), $kids, [0, 'ns_staff_mix']);
            $required += (int) ($r['required_educators'] ?? 0);
        }
        $share = (float) ($rule['classified_share'] ?? 0.66);
        $need = $required ? (int) floor($required * $share + 0.5) : 0;
        if ($required === 2) $need = max($need, 1);
        $n = count($ids);
        $cl = count(array_filter($ids, $classified));

        // Director: placed at the location; acting director: centres.settings.ns_staffing.
        $st = self::settings($centreId);
        $dirs = DB::table('role_assignments as ra')->join('users as u', 'u.id', '=', 'ra.user_id')->whereNull('u.deleted_at')
            ->where('ra.centre_id', $centreId)->where('ra.role', 'centre_director')->where('ra.active', 1)
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.preferred_name']);
        $dirIds = $dirs->pluck('id')->map(fn ($v) => (int) $v)->all();
        $dirLv = StaffCompliance::eceLevels($agencyId, $dirIds, null, $today);
        $dirSaa = self::holders($dirIds, (string) ($rule['school_age_code'] ?? 'NS_SCHOOL_AGE'), $today);
        $dirMin = ! empty($st['director_before_2012']) ? 1 : (int) ($rule['director_level'] ?? 2);
        $dir = null;
        foreach ($dirs as $d) {
            $lv = (int) ($dirLv[(int) $d->id]['level'] ?? 0);
            $ok = $lv >= $dirMin || ($schoolAge && in_array((int) $d->id, $dirSaa, true));
            if (! $dir || ($ok && ! $dir['ok']) || $lv > $dir['level']) {
                $dir = ['id' => (int) $d->id, 'name' => trim(($d->preferred_name ?: $d->first_name) . ' ' . $d->last_name), 'level' => $lv, 'ok' => $ok];
            }
        }
        $acting = null;
        if (! empty($st['acting_director_id'])) {
            $u = DB::table('users')->where('id', (int) $st['acting_director_id'])->whereNull('deleted_at')->first(['id', 'first_name', 'last_name', 'preferred_name']);
            if ($u) {
                $lv = (int) (StaffCompliance::eceLevels($agencyId, [(int) $u->id], null, $today)[(int) $u->id]['level'] ?? 0);
                $since = ! empty($st['acting_since']) ? Carbon::parse($st['acting_since'], $tz) : null;
                $weeks = $since ? (int) floor($since->diffInDays($now->copy()->startOfDay()) / 7) : 0;
                $long = $weeks >= (int) ($rule['acting_long_weeks'] ?? 3);
                $actOk = $long ? $lv >= (int) ($rule['director_level'] ?? 2) || ($lv >= 1 && ! empty($st['acting_before_2012'])) : $lv >= 1;
                $acting = ['id' => (int) $u->id, 'name' => trim(($u->preferred_name ?: $u->first_name) . ' ' . $u->last_name), 'level' => $lv,
                    'since' => $since?->toDateString(), 'weeks' => $weeks, 'long' => $long, 'ok' => $actOk];
            }
        }

        // Operating hours: the location's open / close times.
        $hm = $now->format('H:i');
        $open = $centre->open_time ?? null; $close = $centre->close_time ?? null;
        $operating = $open && $close ? ($hm >= substr((string) $open, 0, 5) && $hm < substr((string) $close, 0, 5)) : $children > 0;
        $dirHere = $dir && in_array($dir['id'], $ids, true);
        $actHere = $acting && in_array($acting['id'], $ids, true);
        $leadOk = ! $operating || $dirHere || $actHere;

        $warnings = [];
        if ($required && $cl < $need) $warnings[] = 'Only ' . $cl . ' of the staff on duty ' . ($cl === 1 ? 'is' : 'are') . ' classified (Level 1, 2 or 3' . ($schoolAge ? ' or School-Age Approval' : '') . ') - the ratios need ' . $required . ' staff now, so at least ' . $need . ' must be (two thirds).';
        if (! $dir) $warnings[] = 'No director is placed at this location.';
        elseif (! $dir['ok']) $warnings[] = $dir['name'] . ' (director) has no Level ' . $dirMin . ($dirMin === 1 ? '' : ' or 3') . ($schoolAge ? ' or School-Age Approval' : '') . ' classification on file.';
        if (! $acting) $warnings[] = 'No acting director is designated - the director must name a qualified person to act when they are away.';
        elseif (! $acting['ok']) $warnings[] = $acting['name'] . ' (acting director' . ($acting['long'] ? ' for ' . $acting['weeks'] . ' weeks' : '') . ') needs '
            . ($acting['long'] ? 'the director\'s qualifications (Level 2 or 3) after 3 weeks, or the Minister\'s approval.' : 'at least Level 1.');
        if (! $leadOk) $warnings[] = 'Neither the director nor the acting director is on duty during operating hours.';
        if ($children && ! $n) $warnings[] = 'Children are signed in but no staff are on shift or clocked in here.';
        $noLevel = count(array_filter($ids, fn ($u) => ! $classified($u)));

        $chips = [
            [null, $n . ' staff on duty'],
            [$required ? $cl >= $need : null, $required ? $cl . ' of ' . $n . ' classified (need ' . $need . ' of ' . $required . ' required)' : $cl . ' classified · no children here'],
            [$dir ? $dir['ok'] : false, $dir ? 'Director ' . $dir['name'] . ($dir['level'] ? ' · Level ' . $dir['level'] : '') : 'No director'],
            [$acting ? $acting['ok'] : false, $acting ? 'Acting ' . $acting['name'] . ($acting['level'] ? ' · Level ' . $acting['level'] : '') : 'No acting director'],
            [$operating ? $leadOk : null, $operating ? ($dirHere ? 'Director on duty' : ($actHere ? 'Acting director on duty' : 'Director / acting director not on duty')) : 'Outside operating hours'],
        ];

        return [
            'engine' => 'ns', 'on_duty' => $n, 'children' => $children, 'required' => $required, 'classified' => $cl, 'classified_need' => $need,
            'director' => $dir, 'acting' => $acting, 'operating' => $operating, 'lead_on_duty' => $leadOk,
            'chips' => array_map(fn ($c) => ['ok' => $c[0], 'text' => $c[1]], $chips),
            'warnings' => $warnings,
            'missing_people' => $noLevel ? $noLevel . ' of the staff on duty ' . ($noLevel === 1 ? 'has' : 'have') . ' no classification on file.' : null,
            'confirm' => $rule['confirm'] ?? null,
        ];
    }

    /** Which of these people hold an active, unexpired certificate of this code. */
    private static function holders(array $ids, string $code, string $today): array
    {
        return $ids ? DB::table('staff_certifications')->whereIn('user_id', $ids)->where('cert_type', $code)->where('active', 1)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $today))->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all() : [];
    }
}
