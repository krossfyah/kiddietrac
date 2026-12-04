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
