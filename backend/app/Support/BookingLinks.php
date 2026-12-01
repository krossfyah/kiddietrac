<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PERSONAL BOOKING LINKS (2026-12-01, Anthony: "the book a meeting link should be specific to someone's calendar ... issue
 * out a link specific to a staff member and sync to their kiddietrac calendar").
 *
 * Each person on the KiddieTrac team (platform admins + sales reps, SalesCalendar::staff) has one link,
 * www.kiddietrac.com/book/<slug> (.htaccess -> /?book=meeting&with=<slug>). The website wizard then offers only THAT
 * person's free times (SalesCalendar::hostFree: their working hours, time off, blocked time, meetings, bookings) and the
 * booking is a request with host_user_id = them: it shows on their Sales calendar at once (⏳), only they are alerted,
 * and accepting keeps them as the host (Anthony chose "Request, they accept"; KiddieTrac team only).
 *
 * The slug is made once from the first name (anthony, anthony-2, ...) and never shows anything but the first name
 * publicly (staff first names only in visitor-facing places).
 */
final class BookingLinks
{
    public const BASE = 'https://www.kiddietrac.com/book/';

    /** This person's slug, made the first time they ask. Null if they are not on the KiddieTrac team. */
    public static function forUser(int $userId): ?string
    {
        if (! self::onTeam($userId)) return null;
        $slug = DB::table('sales_booking_links')->where('user_id', $userId)->value('slug');
        if ($slug) return $slug;
        $first = (string) DB::table('users')->where('id', $userId)->value('first_name');
        $base = trim(Str::slug(Str::ascii($first)), '-') ?: 'team';
        $base = substr($base, 0, 30);
        for ($i = 1; $i < 500; $i++) {
            $try = $i === 1 ? $base : $base . '-' . $i;
            if (in_array($try, ['book', 'meet', 'schedule', 'team', 'sales'], true) && $i === 1) continue;
            try {
                DB::table('sales_booking_links')->insert(['user_id' => $userId, 'slug' => $try, 'created_at' => now(), 'updated_at' => now()]);
                return $try;
            } catch (\Illuminate\Database\QueryException $e) {
                $mine = DB::table('sales_booking_links')->where('user_id', $userId)->value('slug');
                if ($mine) return $mine;   // made by a second request at the same moment
            }
        }
        return null;
    }

    /** The team member a slug belongs to, while they are still on the team. */
    public static function resolve(?string $slug): ?object
    {
        $slug = strtolower(trim((string) $slug));
        if ($slug === '' || ! preg_match('/^[a-z0-9-]{1,40}$/', $slug)) return null;
        $uid = DB::table('sales_booking_links')->where('slug', $slug)->value('user_id');
        if (! $uid || ! self::onTeam((int) $uid)) return null;
        return DB::table('users')->where('id', $uid)->whereNull('deleted_at')->first(['id', 'first_name', 'photo_url', 'email']);
    }

    public static function onTeam(int $userId): bool
    {
        return DB::table('role_assignments')->where('user_id', $userId)->where('active', true)
            ->whereIn('role', ['platform_admin', 'sales_rep'])->exists();
    }

    /** The links to hand out: plain, for an email signature, for an out-of-office reply. */
    public static function urls(string $slug): array
    {
        $u = self::BASE . $slug;
        return ['url' => $u, 'signature' => $u . '?src=signature', 'ooo' => $u . '?src=ooo'];
    }
}
