<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\FcmService;
use Illuminate\Support\Facades\DB;

/**
 * 📻 WALKIE-TALKIE WAKE-UP (2026-11-27, App\Support\Walkie).
 *
 *  - A phone running the walkie-talkie listener (walkie_devices, Android app 3.13+) gets a DATA-ONLY, high-priority
 *    FCM message {kt_walkie, tx, from, ch, em}: the app's own code runs, fetches the key (walkie/device/wake) and
 *    plays the talk out loud. No notification text from Google's side, no audio, no key in the push.
 *  - Every other phone of the person gets an ordinary notification: "📻 Walkie-talkie from Amna" / "Tap to listen."
 *  - Sent in parallel (curl_multi) after the response, so a talk to the whole agency starts at once.
 *
 * Gates, before anything leaves: agency outsiders (super admins, integration, resellers) never - except a super admin
 * who is a walkie guest of THIS agency (Walkie::guests, 2026-11-27 "Give me full access"); test agencies send
 * nothing (TestAgency::blocks); do-not-contact (Suppression); sign-in locks. Tests set WalkiePush::$capture = [] and
 * get the messages there instead of sending.
 */
final class WalkiePush
{
    /** @var array<int,array>|null tests: captured instead of sent */
    public static ?array $capture = null;

    /** @param int[] $uids */
    /**
     * $talk (optional, 2026-11-28 latency): fn(int $uid) => the live-talk row (walkie/device/wake's shape). When given,
     * each walkie phone's push also carries it as `lk`, sealed AES-256-GCM under that phone's own key (SHA-256 of its
     * walkie secret, which only the phone holds - the server keeps just the hash), so the phone starts playing without
     * first calling walkie/device/wake. Google sees ciphertext only. Phones without the code (app < 3.13.5) ignore it.
     */
    public static function wake(int $aid, array $uids, int $txId, int $speaker, string $label, bool $emergency, ?callable $talk = null): array
    {
        $from = Walkie::firstName($speaker);
        $title = ($emergency ? '🚨 ' : '📻 ') . 'Walkie-talkie from ' . $from;
        $body = $emergency ? 'Urgent. Tap to listen now.' : 'Tap to listen.';
        $ok = [];
        foreach (array_unique(array_map('intval', $uids)) as $u) {
            if ($u <= 0 || (AgencyOutsiders::isOutsider($u) && ! Walkie::isGuest($aid, $u))) continue;
            if (TestAgency::blocks($aid, $u) || TestAgency::isAgency($aid)) { TestAgency::note('walkie push', ['user' => $u]); continue; }
            if (Suppression::isUser($u)) continue;
            if (rescue(fn () => SignInLocks::pushPaused($u), false, false)) continue;
            $ok[] = $u;
        }
        $msgs = [];
        if ($ok) {
            $walkie = DB::table('walkie_devices')->whereIn('user_id', $ok)->where('platform', 'android')->whereNotNull('push_token')
                ->get(['user_id', 'push_token', 'secret_hash']);
            $wTokens = [];
            $prefs = $talk ? DB::table('walkie_prefs')->whereIn('user_id', $ok)->get(['user_id', 'sounds', 'vibrate', 'speaker_vol', 'tone'])->keyBy('user_id') : collect();
            // "Rainbow edge on new messages" turned off (ui-prefs edge_glow {on:false}; the app's full-screen walkie view, 2026-11-29)
            $edgeOff = $talk ? rescue(fn () => DB::table('user_ui_prefs')->whereIn('user_id', $ok)->where('pref_key', 'edge_glow')->get(['user_id', 'value'])
                ->filter(fn ($r) => (json_decode((string) $r->value, true)['on'] ?? true) === false)->pluck('user_id')->map(fn ($v) => (int) $v)->flip()->all(), [], false) : [];
            foreach ($walkie as $d) {
                $wTokens[(string) $d->push_token] = true;
                // NOT "from": FCM reserves that data key and rejects the whole message (400 "Invalid data payload key:
                // from") - every walkie phone push failed that way from launch until 2026-11-28. The app reads tx/lk only.
                $data = ['kt_walkie' => '1', 'tx' => (string) $txId, 'who' => $from, 'ch' => $label, 'em' => $emergency ? '1' : '0'];
                $dk = $talk && is_string($d->secret_hash) && strlen($d->secret_hash) === 64 ? hex2bin($d->secret_hash) : false;
                if ($dk !== false && $talk) {
                    $p = $prefs[(int) $d->user_id] ?? null;
                    $lk = Walkie::sealFor($dk, (string) json_encode(['t' => $talk((int) $d->user_id),
                        'snd' => $p === null || $p->sounds === null ? true : (bool) $p->sounds,
                        'vib' => $p === null || $p->vibrate === null ? true : (bool) $p->vibrate,
                        // speaker volume %, alert tone, rainbow edge (2026-11-29; apps before 3.13.9 ignore them)
                        'vol' => $p === null || $p->speaker_vol === null ? 100 : max(0, min(200, (int) $p->speaker_vol)),
                        'tone' => $p !== null && in_array($p->tone, Walkie::TONES, true) ? (string) $p->tone : 'classic',
                        'edge' => ! isset($edgeOff[(int) $d->user_id])], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    if ($lk !== '') $data['lk'] = $lk;
                }
                $msgs[] = ['user' => (int) $d->user_id, 'kind' => 'walkie', 'message' => ['token' => (string) $d->push_token,
                    'android' => ['priority' => 'HIGH', 'ttl' => '30s'], 'data' => $data]];
            }
            $fcm = app(FcmService::class);
            $others = DB::table('device_tokens')->whereIn('user_id', $ok)->whereIn('platform', ['android', 'ios'])->get(['user_id', 'token']);
            foreach ($others as $t) {
                if (isset($wTokens[(string) $t->token])) continue;
                $p = $fcm->buildPayload((string) $t->token, $title, $body, ['link' => '#walkie?play=' . $txId], $emergency);
                $msgs[] = ['user' => (int) $t->user_id, 'kind' => 'alert', 'message' => $p['message'] ?? $p];
            }
        }
        if (self::$capture !== null) {
            foreach ($msgs as $m) self::$capture[] = $m;

            return ['sent' => 0, 'captured' => count($msgs)];
        }
        $sent = self::send($msgs);
        if ($ok) rescue(fn () => PushAudit::record('fcm', $ok, $title, $body, $sent > 0 ? 'sent' : 'no_device'), null, false);

        return ['sent' => $sent, 'people' => count($ok)];
    }

    /**
     * THE NO-ANSWER ALERT (2026-11-29, Anthony: "need to add alert option to alert other side if they are not answering
     * the walkie-talkie"). Same gates as a talk (outsiders except this agency's walkie guest, test agencies send
     * nothing, do-not-contact, sign-in locks). Android app 3.13.10+ (walkie_devices.app_build >= 86) gets a data push
     * {kt_walkie, nudge, lk} - lk = {n: $row(uid), snd, vib, vol} sealed under the phone's own key - and rings, vibrates
     * and shows "<name> is trying to reach you" itself. Every other phone (iPhone, older app builds) gets an ordinary
     * notification. Never the emergency push.
     * @return array{sent:int, phones:int[]} phones = the people with at least one phone to reach
     */
    public static function nudge(int $aid, array $uids, int $nudgeId, int $speaker, string $label, callable $row): array
    {
        $from = Walkie::firstName($speaker);
        $title = '🔔 ' . $from . ' is trying to reach you on the walkie-talkie';
        $body = ($label === 'Direct' ? 'Walkie-talkie' : $label) . '. Tap to answer.';
        $ok = [];
        foreach (array_unique(array_map('intval', $uids)) as $u) {
            if ($u <= 0 || (AgencyOutsiders::isOutsider($u) && ! Walkie::isGuest($aid, $u))) continue;
            if (TestAgency::blocks($aid, $u) || TestAgency::isAgency($aid)) { TestAgency::note('walkie nudge', ['user' => $u]); continue; }
            if (Suppression::isUser($u)) continue;
            if (rescue(fn () => SignInLocks::pushPaused($u), false, false)) continue;
            $ok[] = $u;
        }
        $msgs = [];
        $phones = [];
        if ($ok) {
            $walkie = DB::table('walkie_devices')->whereIn('user_id', $ok)->where('platform', 'android')->whereNotNull('push_token')
                ->get(['user_id', 'push_token', 'secret_hash', 'app_build']);
            $prefs = DB::table('walkie_prefs')->whereIn('user_id', $ok)->get(['user_id', 'sounds', 'vibrate', 'speaker_vol'])->keyBy('user_id');
            $fcm = app(FcmService::class);
            $done = [];
            foreach ($walkie as $d) {
                $done[(string) $d->push_token] = true;
                $phones[(int) $d->user_id] = true;
                $dk = is_string($d->secret_hash) && strlen($d->secret_hash) === 64 ? hex2bin($d->secret_hash) : false;
                if ((int) $d->app_build >= 86 && $dk !== false) {
                    $p = $prefs[(int) $d->user_id] ?? null;
                    $lk = Walkie::sealFor($dk, (string) json_encode(['n' => $row((int) $d->user_id),
                        'snd' => $p === null || $p->sounds === null ? true : (bool) $p->sounds,
                        'vib' => $p === null || $p->vibrate === null ? true : (bool) $p->vibrate,
                        'vol' => $p === null || $p->speaker_vol === null ? 100 : max(0, min(200, (int) $p->speaker_vol))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    if ($lk !== '') {
                        $msgs[] = ['user' => (int) $d->user_id, 'kind' => 'nudge', 'message' => ['token' => (string) $d->push_token,
                            'android' => ['priority' => 'HIGH', 'ttl' => '60s'], 'data' => ['kt_walkie' => '1', 'nudge' => '1', 'tx' => (string) $nudgeId, 'who' => $from, 'ch' => $label, 'em' => '0', 'lk' => $lk]]];
                        continue;
                    }
                }
                $p = $fcm->buildPayload((string) $d->push_token, $title, $body, ['link' => '#walkie?ch=' . rawurlencode((string) ($row((int) $d->user_id)['channel'] ?? ''))], false);
                $msgs[] = ['user' => (int) $d->user_id, 'kind' => 'alert', 'message' => $p['message'] ?? $p];
            }
            foreach (DB::table('device_tokens')->whereIn('user_id', $ok)->whereIn('platform', ['android', 'ios'])->get(['user_id', 'token']) as $t) {
                if (isset($done[(string) $t->token])) continue;
                $phones[(int) $t->user_id] = true;
                $p = $fcm->buildPayload((string) $t->token, $title, $body, ['link' => '#walkie?ch=' . rawurlencode((string) ($row((int) $t->user_id)['channel'] ?? ''))], false);
                $msgs[] = ['user' => (int) $t->user_id, 'kind' => 'alert', 'message' => $p['message'] ?? $p];
            }
        }
        if (self::$capture !== null) {
            foreach ($msgs as $m) self::$capture[] = $m;

            return ['sent' => 0, 'captured' => count($msgs), 'phones' => array_keys($phones)];
        }
        $sent = self::send($msgs);
        if ($ok) rescue(fn () => PushAudit::record('fcm', $ok, $title, $body, $sent > 0 ? 'sent' : 'no_device'), null, false);

        return ['sent' => $sent, 'phones' => array_keys($phones)];
    }

    /** POST each message to FCM v1 at once. @return int how many FCM accepted */
    private static function send(array $msgs): int
    {
        if (! $msgs || Outbound::off()) return 0;
        $target = app(FcmService::class)->walkieTarget();
        if (! $target) return 0;
        [$url, $bearer] = $target;
        $mh = curl_multi_init();
        $hs = [];
        foreach ($msgs as $i => $m) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $bearer, 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['message' => $m['message']])]);
            curl_multi_add_handle($mh, $ch);
            $hs[$i] = $ch;
        }
        do {
            $st = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 0.5);
        } while ($running && $st === CURLM_OK);
        $ok = 0;
        foreach ($hs as $i => $ch) {
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            // Google's refusals (2026-11-28: the "from" rejection was invisible). Warning = shown at prod LOG_LEVEL.
            if ($code < 200 || $code >= 300) rescue(fn () => \Illuminate\Support\Facades\Log::warning('walkie fcm refused', ['user' => $msgs[$i]['user'] ?? null, 'kind' => $msgs[$i]['kind'] ?? null,
                'http' => $code, 'resp' => mb_substr(preg_replace('/\s+/', ' ', (string) curl_multi_getcontent($ch)), 0, 240)]), null, false);
            if ($code >= 200 && $code < 300) $ok++;
            elseif ($code === 404) {
                $tok = (string) ($msgs[$i]['message']['token'] ?? '');
                if ($tok !== '') {
                    DB::table('device_tokens')->where('token', $tok)->delete();
                    DB::table('walkie_devices')->where('push_token', $tok)->update(['push_token' => null]);
                }
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        return $ok;
    }
}
