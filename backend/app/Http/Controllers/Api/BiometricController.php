<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AgencyMailer;
use App\Services\EmailTemplate;
use App\Support\AgencyTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tell somebody when biometric unlock is switched on for their account (2026-08-17).
 *
 * Biometric enrolment has been entirely client-side: kt-biometric.js writes
 * kt_biometric_enabled into localStorage and makes no API call at all. Nothing on the
 * server knew it had happened, which means nobody was told — and an unlock method being
 * added to an account is exactly the kind of change that should produce a message, if only
 * so the account holder can say "that was not me".
 *
 * The email is the point, not the record: the row exists so the same device does not send
 * the same alert twice, and so support can answer "when was this turned on".
 */
final class BiometricController extends Controller
{
    // resolveAgencyId lives here, header-aware, and is how every other controller in
    // this API scopes to the agency the caller has switched into.
    use \App\Http\Concerns\ResolvesCentreContext;

    /** Report that biometric unlock has been enabled on the device making this request. */
    public function enrolled(Request $request): JsonResponse
    {
        $data = $request->validate([
            // 'catch_up' marks a device reporting enrolment it did BEFORE this endpoint
            // existed, rather than one enrolling right now. Worth distinguishing: the
            // wording differs, and a burst of them is expected rather than alarming.
            'catch_up' => 'nullable|boolean',
            'label' => 'nullable|string|max:120',
        ]);

        $user = $request->user();
        $ua = (string) $request->userAgent();
        $ip = (string) $request->ip();
        $device = $data['label'] ?? self::describeDevice($ua);
        // One alert per account per device. A device that re-enrols after switching off
        // is a genuinely new event and does send again; the fingerprint changes with the
        // user agent, not with the session.
        $fingerprint = hash('sha256', $user->id . '|' . $ua . '|' . $device);

        $already = DB::table('biometric_enrolments')
            ->where('user_id', $user->id)->where('fingerprint', $fingerprint)->exists();

        if ($already) {
            return response()->json(['recorded' => true, 'alerted' => false]);
        }

        DB::table('biometric_enrolments')->insert([
            'user_id' => $user->id,
            'fingerprint' => $fingerprint,
            'device' => $device,
            'ip' => $ip,
            'user_agent' => mb_substr($ua, 0, 500),
            'was_catch_up' => ! empty($data['catch_up']),
            'enrolled_at' => now(),
            'created_at' => now(),
        ]);

        $sent = self::alert($user, $device, $ip, now(), ! empty($data['catch_up']));

        return response()->json(['recorded' => true, 'alerted' => $sent]);
    }

    /**
     * Biometric unlock switched OFF on this device.
     *
     * Recorded, not alerted: turning a lock off is done from inside an unlocked session, so
     * whoever did it is already in. The value is that the report stays honest — without
     * this it accumulates enrolments that ended months ago and reads as a list of live
     * unlock methods when it is a list of everything that ever happened.
     */
    public function revoked(Request $request): JsonResponse
    {
        $user = $request->user();
        $fingerprint = hash('sha256', $user->id . '|' . (string) $request->userAgent() . '|' . self::describeDevice((string) $request->userAgent()));

        $n = DB::table('biometric_enrolments')
            ->where('user_id', $user->id)
            ->where('fingerprint', $fingerprint)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'key_hash' => null]);
        // Switching it off also kills this phone's sign-in key (2026-12-03), whatever its browser string is now.
        $dev = (string) $request->input('device_id', '');
        if ($dev !== '') {
            $n += DB::table('biometric_enrolments')->where('user_id', $user->id)->where('device_id', $dev)->whereNotNull('key_hash')
                ->update(['key_hash' => null, 'revoked_at' => DB::raw('COALESCE(revoked_at, NOW())')]);
        }

        return response()->json(['revoked' => $n > 0]);
    }

    /**
     * Who has biometric unlock, on what, since when.
     *
     * Scoped to the caller's agency like everything else here — a director should see
     * their own centre's staff and families, not the platform. Live enrolments first,
     * because "who can unlock this account right now" is the question being asked.
     */
    public function report(Request $request): JsonResponse
    {
        /* ADMINS ONLY (2026-11-06 role sweep). This had no role check: any signed-in parent or educator got the
           name, email, role, device and IP of everyone in the agency who unlocks with a fingerprint or face. */
        abort_unless((bool) array_intersect(\App\Support\AgencyRole::names($request), ['agency_admin', 'platform_admin']), 403,
            'Only an agency admin can see this report.');
        $agencyId = $this->resolveAgencyId($request);

        $rows = DB::table('biometric_enrolments as b')
            ->join('users as u', 'u.id', '=', 'b.user_id')
            ->join('role_assignments as ra', 'ra.user_id', '=', 'u.id')
            ->where('ra.agency_id', $agencyId)
            ->where('ra.active', true)
            ->select('b.id', 'b.user_id', 'b.device', 'b.ip', 'b.enrolled_at', 'b.revoked_at',
                'b.was_catch_up', 'u.email', 'ra.role',
                DB::raw("TRIM(CONCAT(u.first_name,' ',COALESCE(u.last_name,''))) as name"))
            ->orderByRaw('b.revoked_at IS NOT NULL')     // live ones first
            ->orderByDesc('b.enrolled_at')
            ->limit(500)
            ->get()
            ->unique('id')->values();

        return response()->json([
            'data' => $rows,
            'active' => $rows->whereNull('revoked_at')->count(),
            'revoked' => $rows->whereNotNull('revoked_at')->count(),
            // People, not devices: one person with a phone and a tablet is one person who
            // can unlock, and that is what somebody reviewing this wants counted.
            'users_with_biometrics' => $rows->whereNull('revoked_at')->pluck('user_id')->unique()->count(),
        ]);
    }

    /**
     * Send the alert. Returns whether it was handed to the mailer.
     *
     * Public and static so the test send and any backfill use the exact same email —
     * an alert you approved and an alert that ships should not be two pieces of code.
     */
    public static function alert($user, string $device, string $ip, Carbon $when, bool $catchUp = false, ?string $overrideTo = null): bool
    {
        $to = $overrideTo ?: (string) ($user->email ?? '');
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $agencyId = DB::table('role_assignments')->where('user_id', $user->id)
            ->where('active', true)->value('agency_id');
        $tz = AgencyTime::tz($agencyId ? (int) $agencyId : null);
        // Spelled out in the reader's own timezone, with the zone named. "17/08 3:24"
        // is not enough to tell whether it was you: the point of this email is that the
        // recipient can compare it against what they remember doing.
        $stamp = $when->copy()->timezone($tz)->format('l j F Y \a\t g:i A T');

        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: 'there';

        $lead = $catchUp
            ? 'We are letting you know that biometric unlock — Face ID, Touch ID or a fingerprint — '
              . 'is switched on for your KiddieTrac account on the device below. This is a one-off '
              . 'notice covering a device that already had it enabled.'
            : 'Biometric unlock — Face ID, Touch ID or a fingerprint — has just been switched on for '
              . 'your KiddieTrac account on the device below.';

        $row = fn ($k, $v) => '<tr>'
            . '<td style="padding:7px 0;font-size:12px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:#64748B;width:96px;vertical-align:top;">' . $e($k) . '</td>'
            . '<td style="padding:7px 0;font-size:14px;color:#0F172A;font-weight:600;">' . $e($v) . '</td></tr>';

        $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;color:#334155;">Hello ' . $e($name) . ',</p>'
            . '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#334155;">' . $lead . '</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 18px">'
            . '<tr><td style="background:#F1F5F9;border-radius:10px;padding:14px 16px;">'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">'
            . $row('Device', $device)
            . $row('IP address', $ip ?: 'not recorded')
            . $row('When', $stamp)
            . '</table></td></tr></table>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 16px">'
            . '<tr><td style="background:#FEF2F2;--kt-edge:#EF4444;border-radius:10px;padding:14px 16px;'
            . 'font-size:14px;line-height:1.6;color:#7F1D1D;"><strong>Was this not you?</strong> Turn biometric unlock off '
            . 'under Settings, change your password, and tell your centre straight away.</td></tr></table>'
            . '<p style="margin:0;font-size:13px;line-height:1.6;color:#64748B;">If this was you, no action is needed. '
            . 'Biometric data never leaves your device and is never sent to us — your phone only tells the app whether '
            . 'the check passed.</p>';

        $html = EmailTemplate::wrap($agencyId ? (int) $agencyId : null, $body, [
            'eyebrow' => 'SECURITY ALERT',
            'title' => 'Biometric unlock enabled',
            'subtitle' => $device . ' · ' . $when->copy()->timezone($tz)->format('j M Y, g:i A'),
            'preheader' => 'Biometric unlock was enabled on ' . $device . ' at ' . $stamp,
        ]);

        try {
            AgencyMailer::forAgency($agencyId ? (int) $agencyId : null)->html($html, function ($m) use ($to, $name) {
                    $m->to($to, $name !== 'there' ? $name : null)
                      ->subject('🔐 Biometric unlock was enabled on your KiddieTrac account');
                    // A security alert about an account is addressed to the account
                    // holder and must arrive even where ordinary notifications are
                    // paused — the same reasoning the account-notice exemption uses.
                    try { $m->getHeaders()->addTextHeader('X-KT-Account-Notice', '1'); } catch (\Throwable $e) {
                    }
                });

            return true;
        } catch (\Throwable $ex) {
            Log::warning('Biometric alert failed', ['user' => $user->id ?? null, 'error' => $ex->getMessage()]);

            return false;
        }
    }

    /**
     * A human description of the device from its user agent.
     *
     * Deliberately coarse. "iPhone · Safari" is what somebody can recognise as theirs;
     * a full UA string is noise in an email and tells an attacker more than it tells them.
     */
    public static function describeDevice(string $ua): string
    {
        $os = 'Unknown device';
        foreach ([
            'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android',
            'Macintosh' => 'Mac', 'Mac OS X' => 'Mac', 'Windows' => 'Windows',
            'CrOS' => 'Chromebook', 'Linux' => 'Linux',
        ] as $needle => $label) {
            if (stripos($ua, $needle) !== false) { $os = $label; break; }
        }

        $browser = '';
        // Order matters: Edge and Chrome both claim Safari, Chrome claims Safari too.
        foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Chrome' => 'Chrome', 'Firefox' => 'Firefox', 'Safari' => 'Safari'] as $needle => $label) {
            if (stripos($ua, $needle) !== false) { $browser = $label; break; }
        }
        if (stripos($ua, 'KiddieTrac') !== false || stripos($ua, 'wv') !== false) {
            $browser = 'KiddieTrac app';
        }

        return $browser ? $os . ' · ' . $browser : $os;
    }

    /* ───────────── A FINGERPRINT THAT CAN START A SIGN-IN (2026-12-03) ─────────────

       Anthony: "when i register my biometrics on the mobile app and try to log back in later it asks me again to
       re-register". The phone's vault held this sign-in's token and nothing else. The server ends every sign-in 9 h
       (floor staff) or 12 h (everyone else) after it starts (SessionRule), so the next unlock replayed a dead token,
       got a 401 and wiped the enrolment. He chose: the fingerprint starts a NEW sign-in, as banking apps do.

       issueKey: from a real signed-in session on the phone, a random key for THAT device (only its hash is kept).
       signIn:   the phone, after the fingerprint/face check passes on the device, sends the key; the server checks it
                 and the same doors as a password or passkey sign-in, then issues a fresh token (a new 9 h / 12 h).
       A key dies with: switching biometrics off, the device being signed out remotely (DeviceSessionController),
       a password change, an admin-set temporary password, a switched-off account, a sign-in lock, or KEY_IDLE_DAYS
       without use. */

    public const KEY_IDLE_DAYS = 60;

    /** POST /me/biometric-key {device_id} - the key this phone signs in with. */
    public function issueKey(Request $request): JsonResponse
    {
        $data = $request->validate(['device_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/']]);
        $pat = $request->user()?->currentAccessToken();
        if (! $pat || ! isset($pat->id) || str_starts_with((string) $pat->name, 'impersonation:')) {
            // "View as" is the super admin looking, not the person: it must never mint that person's key.
            return response()->json(['message' => 'Fingerprint sign-in can only be set up on your own sign-in.'], 403);
        }
        $user = $request->user();
        $ua = (string) $request->userAgent();
        $secret = bin2hex(random_bytes(32));
        $device = self::describeDevice($ua);
        $fingerprint = hash('sha256', $user->id . '|' . $ua . '|' . $device);
        $key = ['key_hash' => hash('sha256', $secret), 'device_id' => $data['device_id'], 'key_token_id' => (int) $pat->id,
            'key_issued_at' => now(), 'key_used_at' => null];
        // One live key per person per device: a re-enrolment (or a new app version's browser string) replaces the old one.
        DB::table('biometric_enrolments')->where('user_id', $user->id)->where('device_id', $data['device_id'])
            ->where('fingerprint', '!=', $fingerprint)->whereNotNull('key_hash')
            ->update(['key_hash' => null, 'revoked_at' => DB::raw('COALESCE(revoked_at, NOW())')]);
        // The enrolment row (one per person per browser string, biometric_user_device_uniq) carries the key. A new or
        // switched-back-on enrolment is news, so the "turned on" alert goes from here; enrolled() then sees it was sent.
        $row = DB::table('biometric_enrolments')->where('user_id', $user->id)->where('fingerprint', $fingerprint)->first(['id', 'revoked_at']);
        $news = ! $row || $row->revoked_at !== null;
        if ($row) {
            DB::table('biometric_enrolments')->where('id', $row->id)->update($key + ($news
                ? ['revoked_at' => null, 'enrolled_at' => now(), 'ip' => (string) $request->ip(), 'device' => $device] : []));
            $id = (int) $row->id;
        } else {
            $id = DB::table('biometric_enrolments')->insertGetId($key + [
                'user_id' => $user->id, 'fingerprint' => $fingerprint, 'device' => $device, 'ip' => (string) $request->ip(),
                'user_agent' => mb_substr($ua, 0, 500), 'was_catch_up' => false, 'enrolled_at' => now(), 'created_at' => now(),
            ]);
        }
        if ($news) {
            try { self::alert($user, $device, (string) $request->ip(), now(), false); } catch (\Throwable $e) { Log::warning('biometric alert failed', ['error' => $e->getMessage()]); }
        }
        $this->bioAudit((int) $user->id, 'biometric.key_issued', $id, [
            'summary' => 'Set up fingerprint / face sign-in on ' . $device,
        ], $request);

        return response()->json(['key_id' => $id, 'key' => $secret]);
    }

    /** POST /auth/biometric {key_id, key, device_id, device_name, device_platform} - a new sign-in, no password. */
    public function signIn(Request $request): JsonResponse
    {
        $data = $request->validate([
            'key_id' => ['required', 'integer'],
            'key' => ['required', 'string', 'size:64'],
            'device_id' => ['required', 'string', 'max:64'],
            'device_name' => ['required', 'string', 'max:120'],
            'device_platform' => ['nullable', 'string', 'in:ios,android,web,unknown'],
        ]);
        $no = fn (string $why, ?int $uid = null, int $code = 401) => $this->bioRefuse($request, $why, $uid, $code);

        $row = DB::table('biometric_enrolments')->where('id', (int) $data['key_id'])->first();
        if (! $row || ! $row->key_hash || $row->revoked_at || ! hash_equals((string) $row->key_hash, hash('sha256', $data['key']))
            || ! hash_equals((string) $row->device_id, (string) $data['device_id'])) {
            return $no('the fingerprint key is not valid (switched off, replaced or signed out)', $row ? (int) $row->user_id : null);
        }
        $uid = (int) $row->user_id;
        $kill = fn () => DB::table('biometric_enrolments')->where('id', $row->id)->update(['key_hash' => null, 'revoked_at' => now()]);
        $last = $row->key_used_at ?: $row->key_issued_at;
        if ($last && Carbon::parse((string) $last)->lt(now()->subDays(self::KEY_IDLE_DAYS))) {
            $kill();
            return $no('the fingerprint key was not used for ' . self::KEY_IDLE_DAYS . ' days', $uid);
        }
        $user = DB::table('users')->where('id', $uid)->whereNull('deleted_at')->first();
        if (! $user || in_array($user->status, \App\Support\Audience::OFF_STATUSES, true)) {
            $kill();
            return $no('the account is not active', $uid, 403);
        }
        if (! empty($user->must_change_password)
            || ($user->password_changed_at && $row->key_issued_at && Carbon::parse((string) $user->password_changed_at)->gt(Carbon::parse((string) $row->key_issued_at)))) {
            // A new password (theirs, or a temporary one an admin set) ends every fingerprint key made before it.
            $kill();
            return $no('the password changed after fingerprint sign-in was set up', $uid);
        }
        if (! \App\Support\BrandLock::allows($request, $uid, 'biometric')) {
            return $no('this app is not the one the account signs in with', $uid, 422);
        }
        if ($locked = \App\Support\SignInLocks::refusal($uid, $request, 'biometric')) {
            return $locked;
        }

        // The same tail as a password / passkey sign-in (PasskeyController::issueSession).
        $model = \App\Models\User::find($uid);
        $tokenObj = $model->createToken($data['device_name'], ['*'], now()->addDays(30));
        DB::table('biometric_enrolments')->where('id', $row->id)->update(['key_used_at' => now(), 'key_token_id' => (int) $tokenObj->accessToken->id]);
        \App\Support\AccountStatus::markClaimed($uid);
        DB::table('users')->where('id', $uid)->update(['last_login_at' => now(), 'last_login_ip' => $request->ip(), 'updated_at' => now()]);
        $roles = DB::table('role_assignments')->where('user_id', $uid)->where('active', 1)->pluck('role')->unique()->values()->all();
        \App\Support\SignInAlert::check($uid, $request, 'biometric');
        $this->bioAudit($uid, 'login', $row->id, [
            'method' => 'biometric',
            'summary' => 'Signed in with fingerprint / face on ' . ($row->device ?: self::describeDevice((string) $request->userAgent())),
            'account' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
            'username' => $user->username, 'email' => $user->email,
            'device' => (string) ($data['device_platform'] ?? 'unknown'), 'device_name' => $data['device_name'],
            'roles' => $roles, 'no_active_role' => $roles === [],
        ], $request);

        return response()->json([
            'token' => $tokenObj->plainTextToken,
            'expires_at' => $tokenObj->accessToken->expires_at?->toIso8601String(),
            'user' => app(AuthController::class)->formatUser($model),
            'must_change_password' => false,
        ]);
    }

    private function bioRefuse(Request $request, string $why, ?int $uid, int $code): JsonResponse
    {
        $this->bioAudit($uid, 'biometric.sign_in_refused', null, ['summary' => 'Fingerprint / face sign-in refused: ' . $why], $request);
        return response()->json(['message' => 'Please sign in with your password. Fingerprint sign-in will be set up again after.', 'biometric' => 'reset'], $code);
    }

    private function bioAudit(?int $uid, string $action, ?int $enrolmentId, array $payload, Request $request): void
    {
        try {
            $agency = $uid ? DB::table('role_assignments')->where('user_id', $uid)->where('active', 1)->whereNotNull('agency_id')->value('agency_id') : null;
            \App\Support\Audit::write([
                'user_id' => $uid, 'agency_id' => $agency ? (int) $agency : null, 'action' => $action,
                'entity_type' => $enrolmentId ? 'biometric_enrolment' : null, 'entity_id' => $enrolmentId,
                'payload' => json_encode($payload), 'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 500), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('biometric audit failed', ['error' => $e->getMessage()]);
        }
    }

    /** Device sign-out: the fingerprint keys riding on those sign-ins die with them (DeviceSessionController). */
    public static function revokeForTokens(array $tokenIds): int
    {
        if (! $tokenIds) return 0;
        return DB::table('biometric_enrolments')->whereIn('key_token_id', array_map('intval', $tokenIds))->whereNotNull('key_hash')
            ->update(['key_hash' => null, 'revoked_at' => DB::raw('COALESCE(revoked_at, NOW())')]);
    }
}
