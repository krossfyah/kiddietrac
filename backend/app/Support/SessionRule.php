<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * WHEN A SIGN-IN ENDS - decided by the server, for everyone (2026-12-01).
 *
 * Anthony: "whats better to handle time out scenarios ... server controls this or device? to ensure that timeout
 * scenarios actually occur consistently" -> the server, and "for staff it should be 9 hours so it doesn't interfere
 * with their shift, all others will follow a standard timeout idle limit"; 9 hours FROM SIGN-IN, and floor staff only.
 *
 *   floor     educators and home visitors (anyone holding either role): signed out 9 hours after signing in,
 *             used or not. No idle limit - a phone in a pocket through nap time never signs anyone out.
 *   standard  everyone else (parents, directors, agency admins, platform admins, resellers, sales, auditors):
 *             30 minutes without real use, and 12 hours after signing in at most.
 *   none      integration tokens (a partner system, not a person).
 *
 * The device only shows it (session-timeout.js asks GET /auth/session for the seconds left). A device clock, a
 * closed tab, a restored sign-in or a killed app can no longer stretch a session: the token itself is refused.
 *
 * IDLE MEANS NO PERSON, NOT NO REQUESTS. The portal polls on its own (badges, the bell, live refresh), and Sanctum's
 * last_used_at moves with every poll, so an open tab never looked idle. The device reports real taps and keys
 * (POST /auth/heartbeat, at most once a minute) into personal_access_tokens.last_active_at, and idle is measured from
 * that. A token whose device never reported (an older cached portal) falls back to last_used_at, the old behaviour.
 *
 * THE PHONE APPS keep their fingerprint / PIN lock for idle: there the device locks in place and the unlock is the
 * check, so the server does not end the app's sign-in for idleness (its vault holds this same token). The sign-in
 * limit (9 h / 12 h) applies to the apps exactly as to browsers.
 */
final class SessionRule
{
    public const FLOOR_ABSOLUTE = 9 * 3600;
    public const STD_IDLE = 30 * 60;
    public const STD_ABSOLUTE = 12 * 3600;
    public const FLOOR_ROLES = ['educator', 'home_visitor'];
    /* Sign-ins made before this rule went live count from go-live, so switching it on did not end every older
       sign-in at once (educators mid-shift among them). */
    public const LIVE_FROM = '2026-12-01 20:15:00';

    /** When this sign-in's clock started: its creation, or go-live for an older one. */
    public static function signedInAt(object $token): ?Carbon
    {
        if (! $token->created_at) return null;
        $live = Carbon::parse(self::LIVE_FROM, config('app.timezone'));
        $c = $token->created_at instanceof Carbon ? $token->created_at : Carbon::parse((string) $token->created_at);
        return $c->lt($live) ? $live : $c;
    }

    /** 'floor' | 'standard' | 'none' for this person (cached 5 minutes). */
    public static function kind(int $userId): string
    {
        return Cache::remember('kt-session-kind:' . $userId, 300, function () use ($userId) {
            $roles = DB::table('role_assignments')->where('user_id', $userId)->where('active', 1)
                ->pluck('role')->map(fn ($r) => (string) $r)->unique()->values()->all();
            if (! $roles || $roles === ['integration']) {
                return 'none';
            }
            return array_intersect($roles, self::FLOOR_ROLES) ? 'floor' : 'standard';
        });
    }

    /** The limits for a kind, in seconds (idle null = no idle limit). */
    public static function limits(string $kind): array
    {
        return match ($kind) {
            'floor' => ['idle' => null, 'absolute' => self::FLOOR_ABSOLUTE],
            'standard' => ['idle' => self::STD_IDLE, 'absolute' => self::STD_ABSOLUTE],
            default => ['idle' => null, 'absolute' => null],
        };
    }

    /** The KiddieTrac phone app's web view (Android "; wv)", iOS WKWebView: an iPhone UA without "Safari/"). */
    public static function isApp(string $tokenName): bool
    {
        if (str_contains($tokenName, '; wv)')) return true;
        return (bool) preg_match('/\((iPhone|iPad|iPod);/', $tokenName) && ! str_contains($tokenName, 'Safari/');
    }

    private static function lastActive(object $token): ?Carbon
    {
        $v = $token->last_active_at ?? null;
        if ($v) return $v instanceof Carbon ? $v : Carbon::parse((string) $v);
        return $token->last_used_at ?? $token->created_at;
    }

    /** Why this token must end now ('absolute' | 'idle'), or null. */
    public static function expiredReason(object $token): ?string
    {
        $kind = self::kind((int) $token->tokenable_id);
        $lim = self::limits($kind);
        $since = self::signedInAt($token);
        if ($lim['absolute'] && $since && $since->lt(now()->subSeconds($lim['absolute']))) {
            return 'absolute';
        }
        if ($lim['idle'] && ! self::isApp((string) $token->name)) {
            $la = self::lastActive($token);
            if ($la && $la->lt(now()->subSeconds($lim['idle']))) return 'idle';
        }
        return null;
    }

    /** What the device needs to show the countdowns: seconds left, never clock times (a phone's clock may be wrong). */
    public static function status(object $token): array
    {
        $kind = self::kind((int) $token->tokenable_id);
        $lim = self::limits($kind);
        $since = self::signedInAt($token);
        $absLeft = $lim['absolute'] && $since
            ? max(0, $lim['absolute'] - $since->diffInSeconds(now(), true)) : null;
        $idleApplies = $lim['idle'] && ! self::isApp((string) $token->name);
        $la = self::lastActive($token);
        $idleLeft = $idleApplies && $la ? max(0, $lim['idle'] - $la->diffInSeconds(now(), true)) : null;

        return [
            'kind' => $kind,
            'idle_limit' => $lim['idle'],
            'absolute_limit' => $lim['absolute'],
            'absolute_left' => $absLeft !== null ? (int) floor($absLeft) : null,
            'idle_left' => $idleLeft !== null ? (int) floor($idleLeft) : null,
            'server_idle' => (bool) $idleApplies,
        ];
    }

    /** A person used the device: move the idle clock (at most one write a minute per sign-in). */
    public static function heartbeat(object $token): void
    {
        $la = $token->last_active_at ?? null;
        if ($la && Carbon::parse((string) $la)->gt(now()->subSeconds(60))) return;
        DB::table('personal_access_tokens')->where('id', $token->id)->update(['last_active_at' => now()]);
    }

    /** End a sign-in the server has refused, with the reason in the audit log. */
    public static function end(object $token, string $reason): void
    {
        $uid = (int) $token->tokenable_id;
        $token->delete();
        Audit::write([
            'user_id' => $uid,
            'agency_id' => DB::table('role_assignments')->where('user_id', $uid)->where('active', 1)->value('agency_id'),
            'action' => 'session.expired',
            'payload' => json_encode([
                'reason' => $reason,
                'rule' => self::kind($uid),
                'summary' => $reason === 'absolute'
                    ? 'Signed out: ' . (self::kind($uid) === 'floor' ? '9' : '12') . ' hours after signing in'
                    : 'Signed out: 30 minutes without use',
                'signed_in' => (string) $token->created_at,
                'last_active' => (string) (($token->last_active_at ?? null) ?: $token->last_used_at),
                'device' => mb_substr((string) $token->name, 0, 100),
            ]),
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
        ]);
    }
}
