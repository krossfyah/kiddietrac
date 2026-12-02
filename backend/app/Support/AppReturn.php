<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * BACK TO THE APP AFTER AN OUTSIDE SIGN-IN (2026-12-02, Anthony: "when trying to enter the new credentials for mail
 * client for ilearn it suddenly asks you to login to the web version of kiddietrac when we are trying this from the
 * mobile app").
 *
 * Connecting a mailbox, a calendar or an RSVP Gmail sender sends the person to Microsoft's or Google's sign-in page,
 * which then returns to https://app.kiddietrac.com/dashboard.html?mbx=... In the phone app that page is outside the
 * app, so the phone opened it in Chrome / Safari - where nobody is signed in to KiddieTrac - and the return landed on
 * the KiddieTrac web sign-in; the connection was never finished.
 *
 * Now the app opens those sign-in pages in its secure in-app tab and sends a one-time key (app_return) with the start
 * call. begin() keeps it for the person; when the provider comes back, away() parks the return address under that key
 * and shows /app-return.html ("Done - back to the app", which on Android hands straight back to the app) instead of
 * the portal. The app, signed in, claims the address with the key (POST /me/app-return) and opens it in its own view,
 * where the usual finish runs. On the web nothing changes: no key, the browser goes to the address as before.
 */
final class AppReturn
{
    private const FRONTEND = 'https://app.kiddietrac.com';
    private const TTL = 1200;   // 20 minutes: a slow sign-in with a password manager and an authenticator prompt

    /** At the start call: remember this person's in-app key, or forget an old one (a start from a browser). */
    public static function begin(Request $r, int $userId): void
    {
        $k = (string) $r->input('app_return', '');
        if (preg_match('/^[A-Za-z0-9_-]{32,64}$/', $k)) {
            Cache::put('kt_app_pending:' . $userId, $k, self::TTL);
        } else {
            Cache::forget('kt_app_pending:' . $userId);
        }
    }

    /** Where the provider's return goes: the portal address itself, or (started in the app) the "back to the app" page. */
    public static function away(?int $userId, string $url)
    {
        $k = $userId ? Cache::pull('kt_app_pending:' . $userId) : null;
        if (! $k || ! str_starts_with($url, self::FRONTEND . '/')) {
            return redirect()->away($url);
        }
        Cache::put('kt_app_return:' . hash('sha256', $k), ['url' => substr($url, strlen(self::FRONTEND)), 'user_id' => $userId], self::TTL);

        return redirect()->away(self::FRONTEND . '/app-return.html');
    }

    /** The app claims its return address (once); null when there is none for this person. */
    public static function claim(string $k, int $userId): ?string
    {
        if (! preg_match('/^[A-Za-z0-9_-]{32,64}$/', $k)) return null;
        $p = Cache::pull('kt_app_return:' . hash('sha256', $k));
        if (! $p || (int) ($p['user_id'] ?? 0) !== $userId) return null;
        $u = (string) ($p['url'] ?? '');

        return str_starts_with($u, '/') && ! str_starts_with($u, '//') ? $u : null;
    }
}
