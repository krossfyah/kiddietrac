<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * THE DAY HOME EDUCATOR'S OWN CHILDREN (2026-12-04, Anthony: "home visitors record each own child's BIRTH DATE ONLY (no
 * names) on the educator's home profile").
 *
 * Alberta FDH Program Standard 6: the educator's own children do not count toward the 6 but DO count toward the age
 * limits (3 aged 36 months or younger, 2 aged 24 months or younger). Most of them are never enrolled, so the room check
 * could not see them. home_own_children keeps a birth date per child against the home (a centre), nothing else.
 *
 * Only for homes where it matters: the agency's jurisdiction has a day home rule that counts own children in the age
 * limits (ratios.home.own_children_in_age_limits) and the centre is a home licence type. Removing a row keeps it
 * (removed_at), and only open homes are listed or written to.
 */
final class OwnChildren
{
    /** The licence types the ratio rules treat as a home (RatioRules). */
    public const HOME_TYPES = '/type_a|type_b|_home$|_fcch$/';

    /** Does this home record its educator's own children? $centre = a centres row (id, agency_id, license_type, deleted_at). */
    public static function appliesToCentre(?object $centre): bool
    {
        if (! $centre || ! empty($centre->deleted_at) || ! $centre->agency_id) return false;
        $home = Jurisdictions::forAgency((int) $centre->agency_id)['ratios']['home'] ?? null;

        return is_array($home) && ! empty($home['own_children_in_age_limits'])
            && preg_match(self::HOME_TYPES, (string) ($centre->license_type ?? '')) === 1;
    }

    /** Ages in whole months at $when for the home's recorded own children (removed ones never count). */
    public static function months(int $centreId, $when = null): array
    {
        $when = $when ? Carbon::parse($when) : now();

        return DB::table('home_own_children')->where('centre_id', $centreId)->whereNull('removed_at')
            ->where('birth_date', '<=', $when->toDateString())->pluck('birth_date')
            ->map(fn ($d) => (int) Carbon::parse($d)->diffInMonths($when))->values()->all();
    }

    /**
     * NOVA SCOTIA (2026-12-05, Anthony: "own children count toward the 7 ONLY when present at that time"). Ages in whole
     * months at $when for the recorded own children who are in the home then: a child marked away for that day
     * (home_own_children_away, optionally from / until a time of day) is left out. $tz = the agency's zone, so "today" and
     * the times are the home's own. Alberta keeps months() - this is used only where the profile asks for presence.
     */
    public static function monthsPresent(int $centreId, $when = null, ?string $tz = null): array
    {
        $when = $when ? Carbon::parse($when) : now();
        $local = $when->copy()->setTimezone($tz ?: 'America/Toronto');
        $away = array_keys(self::awayAt($centreId, $local->toDateString(), $local->format('H:i:s')));

        return DB::table('home_own_children')->where('centre_id', $centreId)->whereNull('removed_at')
            ->where('birth_date', '<=', $local->toDateString())->whereNotIn('id', $away ?: [0])->pluck('birth_date')
            ->map(fn ($d) => (int) Carbon::parse($d)->diffInMonths($when))->values()->all();
    }

    /** Own children away from the home on $date (at $time, when given): own child id => ['from' => ?H:i, 'until' => ?H:i]. */
    public static function awayAt(int $centreId, string $date, ?string $time = null): array
    {
        $q = DB::table('home_own_children_away')->where('centre_id', $centreId)->where('on_date', $date);
        if ($time !== null) {
            $q->where(fn ($w) => $w->whereNull('from_time')->orWhere('from_time', '<=', $time))
              ->where(fn ($w) => $w->whereNull('until_time')->orWhere('until_time', '>', $time));
        }
        $out = [];
        foreach ($q->get(['own_child_id', 'from_time', 'until_time']) as $r) {
            $out[(int) $r->own_child_id] = ['from' => $r->from_time ? substr($r->from_time, 0, 5) : null, 'until' => $r->until_time ? substr($r->until_time, 0, 5) : null];
        }

        return $out;
    }

    /** The rows for a home, oldest child first, for the household screen. */
    public static function rows(int $centreId, string $today): array
    {
        return DB::table('home_own_children')->where('centre_id', $centreId)->whereNull('removed_at')->orderBy('birth_date')
            ->get(['id', 'birth_date', 'created_at'])
            ->map(function ($r) use ($today) {
                $m = (int) Carbon::parse($r->birth_date)->diffInMonths(Carbon::parse($today));

                return ['id' => (int) $r->id, 'birth_date' => $r->birth_date, 'months' => $m,
                    'counts' => $m <= 36 ? ($m <= 24 ? 'under_2' : 'under_3') : 'older'];
            })->all();
    }
}
