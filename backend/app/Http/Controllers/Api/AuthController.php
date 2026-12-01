<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\PasswordResetEmail;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

final class AuthController extends Controller
{
    private const RESET_TOKEN_TTL_MINUTES = 60;

    /* The 6-digit code that goes with every reset (2026-10-15): email, text or a call.
       Short-lived and few guesses, because six digits is a small space. */
    private const RESET_CODE_TTL_MINUTES = 10;
    private const RESET_CODE_MAX_ATTEMPTS = 5;
    /* A token minted by a correct code only has to last until the person types a new
       password on the next screen. */
    private const CODE_TOKEN_TTL_MINUTES = 15;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            // "email" is really the login identifier now — an email OR a username
            // (usernames let one person hold several accounts under one email).
            'email' => ['required', 'string', 'max:180'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:120'],
            'device_platform' => ['required', 'string', 'in:ios,android,web,unknown'],
            'code' => ['nullable', 'string', 'min:6', 'max:14'],
            'username' => ['nullable', 'string', 'max:50'],   // optional disambiguator
        ]);

        $login = trim((string) $data['email']);

        /* TOO MANY WRONG ANSWERS (2026-09-21).

           Checked before any account lookup or hash, so a held account costs an attacker
           a cheap 429 rather than a bcrypt comparison - and so the hold cannot be probed
           for whether the account exists.

           Five failures in fifteen minutes, then a FIVE MINUTE hold that clears itself.
           Short on purpose: a hard lock is a denial-of-service, because anyone who knows
           an educator's email can shut her out of drop-off by typing rubbish five times.
           An admin can lift it immediately (POST /admin/users/{user}/unlock-login).

           This is the gap the 20 Sep probe walked through: 109 attempts in 18 minutes,
           paced at about six a minute, which is under both rate limits. Counting
           failures per identifier catches exactly that - slow, patient guessing at one
           account - which a per-minute limiter is designed not to notice. */
        /* NOT FOR THE PUBLISHED DEMO LOGINS (2026-10-31). Their addresses and passwords are printed on kiddietrac.com,
           so a hold would let one visitor typing rubbish lock the demo for everyone. They get no hold; the per-IP
           limiter on this route ('login' in AppServiceProvider) still slows anyone hammering them. */
        $heldFor = \App\Support\PublicDemo::isDemoLogin($login) ? 0 : \App\Services\PasswordPolicy::lockedFor($login);
        if ($heldFor > 0) {
            $this->audit($request, null, 'login_blocked_locked', null, null, [
                'login' => $login,
                'reason' => 'too_many_failed_attempts',
                'minutes_remaining' => $heldFor,
                'summary' => 'Refused a sign-in for ' . $login . ': too many failed attempts, '
                    . 'held for another ' . $heldFor . ' minute' . ($heldFor === 1 ? '' : 's') . '.',
            ]);

            return response()->json([
                'message' => 'Too many failed sign-in attempts. Please wait '
                    . $heldFor . ' minute' . ($heldFor === 1 ? '' : 's')
                    . ' and try again, or ask your administrator to unlock your account.',
                'code' => 'account_locked',
                'minutes_remaining' => $heldFor,
            ], 429);
        }

        $uname = ! empty($data['username']) ? mb_strtolower(trim((string) $data['username'])) : '';
        /* THE ADDRESS IN THE USERNAME BOX IS NO USERNAME (2026-10-09). A browser that
           autofills the optional username field with the email turned every attempt into
           "find the account whose USERNAME is this address" — none has one — so a correct
           sign-in failed. It adds nothing to tell accounts apart: drop it. */
        if ($uname !== '' && $uname === mb_strtolower(trim((string) ($data['email'] ?? '')))) {
            $uname = '';
        }
        $user = null;
        if ($uname !== '') {
            // v22p101 — STRICT email + username. A username disambiguator was
            // provided; resolve by username, and when an email was ALSO entered
            // (the "Email or username" field held a real email), require BOTH to
            // belong to the SAME account. This closes a bug where a mismatched /
            // browser-autofilled username on a shared email signed the user into
            // the wrong account. If the pair doesn't match one account → invalid.
            $q = User::whereRaw('LOWER(username) = ?', [$uname]);
            if (strpos($login, '@') !== false) {
                $q->whereRaw('LOWER(email) = ?', [mb_strtolower($login)]);
            }
            $user = $q->first();
        } elseif (strpos($login, '@') !== false) {
            /* Looks like an email. One match → use it; shared by several → ask for
               the username so we sign them into the right account.

               ONLY A SIGN-IN-CAPABLE ACCOUNT CAN CREATE AMBIGUITY (2026-09-14).
               This counted every row on the address, so a switched-off account still
               forced the username prompt — and the prompt is a wall for anyone who was
               never told their username. Lloydene King hit exactly that: a dormant Test
               Agency demo account from July sat on her address as 'active', so her real
               invited account could not be reached at all. She could not guess
               'Lloydene-HV', and seven sign-in attempts died at a prompt that recorded
               nothing.

               An account in OFF_STATUSES cannot be signed into no matter which password
               is presented, so it is not a candidate and must not be counted as one.
               Selection deliberately still falls back to $matches->first(): when every
               account on the address is switched off we want the honest 403 "Account is
               not active." below, not a generic "Invalid credentials." */
            $matches = User::where('email', $login)->get();
            $signable = $matches->reject(
                fn ($u) => in_array($u->status, \App\Support\Audience::OFF_STATUSES, true)
            )->values();

            if ($signable->count() > 1) {
                // Logged, because this is a REFUSAL and it used to leave no trace.
                // Seven of these looked like "no attempt was ever made".
                /* Stamped too, for the same reason as login_failed below - this is
                   also a refusal nobody could see. Only when every candidate sits in
                   the SAME agency: a shared address can span two tenants, and filing
                   one agency's prompt in another's log is the bleed this scoping
                   exists to prevent. */
                $candidateAgencies = DB::table('role_assignments')
                    ->whereIn('user_id', $signable->pluck('id')->all())
                    ->whereNotNull('agency_id')->distinct()->pluck('agency_id');

                $this->audit($request, null, 'login_needs_username', null, null, [
                    'login' => $login,
                    'reason' => 'several_accounts_share_this_email',
                    'account_ids' => $signable->pluck('id')->all(),
                ], $candidateAgencies->count() === 1 ? (int) $candidateAgencies->first() : null);

                return response()->json([
                    'needs_username' => true,
                    'message' => 'More than one account uses this email. Enter your username to sign in.',
                ], 200);
            }
            $user = $signable->first() ?: $matches->first();
        } else {
            // No "@" → treat the identifier as a username.
            $user = User::whereRaw('LOWER(username) = ?', [mb_strtolower($login)])->first();
        }

        /* WHY IT FAILED, NOT JUST THAT IT FAILED (2026-09-14).

           This wrote one payload — "login: <identifier>" — for two very different
           events: no such account, and right account wrong password. Asked to explain
           seven failures on one address, the log could not tell them apart, and the
           answer (an unreachable account behind a username prompt) was invisible.

           The reply to the caller is unchanged and still deliberately vague: the reason
           goes to the audit log, never to the browser, so this tells an attacker
           nothing it did not already tell them. */
        if (! $user) {
            /* WHOSE AGENCY WAS THIS? (2026-09-24)

               Anthony: "if Bruni was signing in incorrectly today why wasn't the audit
               log showing these entries?"

               It was logging them. With agency_id NULL - and the viewer shows only rows
               stamped with the active agency, deliberately, because an unstamped row
               used to leak across tenants. So the eight attempts that explained the
               whole problem (she was typing a username she does not have) were invisible
               to iLearn, while the four that happened to match her address were not. The
               half that could be seen was the half that said least.

               This is the same fault that was fixed for password resets on 21 Sep and
               never carried across to login. Measured before the change: 313 of 356
               refused sign-ins platform-wide carried no agency at all.

               Attribution is by what we actually know, and it says which:

                 • the identifier names a real account - including an archived or
                   switched-off one, because "no live account" is not "no account". 87
                   of the 313.
                 • otherwise the same IP has signed in successfully to EXACTLY ONE
                   agency recently. That is how Bruni's attempts get home: `bruni`
                   matches nothing anywhere, but her IP has only ever reached iLearn.
                   102 more. Recorded as INFERRED, with no user attached, because an IP
                   is not a person.
                 • an IP that spans several agencies is not guessed at (78 of them), and
                   neither is one with no history (46). Those stay platform-level, which
                   is the honest place for a probe or a typo from nowhere. */
            [$owner, $ownerAgency, $how] = $this->attributeRefusedLogin($request, $login, $uname);

            // (A password typed into the sign-in box is masked centrally, in audit().)

            $this->audit($request, null, 'login_failed',
                $owner ? 'user' : null,
                $owner ? (int) $owner->id : null,
                array_filter([
                    'login' => $login,
                    'reason' => $uname !== '' ? 'no_account_matching_email_and_username' : 'no_such_account',
                    'attributed_by' => $how,
                    'account' => $owner ? trim($owner->first_name . ' ' . $owner->last_name) : null,
                    'account_status' => $owner ? ($owner->deleted_at ? 'archived' : $owner->status) : null,
                    'summary' => $owner
                        ? ('A sign-in was attempted as "' . $login . '", which belongs to '
                            . trim($owner->first_name . ' ' . $owner->last_name)
                            . ($owner->deleted_at
                                ? ' - an account ARCHIVED on ' . substr((string) $owner->deleted_at, 0, 10) . '.'
                                : ' - but the sign-in did not match it.'))
                        : ($how === 'same_ip_recent_login'
                            ? 'A sign-in was attempted as "' . $login . '", which matches no account. '
                                . 'Filed here because this device has signed in to this agency before; '
                                . 'the identifier itself names nobody.'
                            : null),
                ], fn ($v) => $v !== null),
                $ownerAgency);

            return response()->json([
                'message' => 'Invalid credentials.',
                'errors' => ['email' => ['Invalid credentials.']],
            ], 422);
        }

        if (! Hash::check($data['password'], $user->password)) {
            // Named against the account so "is this person typing the wrong password,
            // or reaching the wrong account?" is answerable from the log alone.
            $this->audit($request, $user->id, 'login_failed', 'user', $user->id, [
                'login' => $login,
                'reason' => 'wrong_password',
                'account_status' => $user->status,
            ]);

            return response()->json([
                'message' => 'Invalid credentials.',
                'errors' => ['email' => ['Invalid credentials.']],
            ], 422);
        }

        /* THE RIGHT APP (2026-10-30, App\Support\BrandLock): a white-label partner's people sign in through their own
           app, KiddieTrac's through KiddieTrac's. The wrong app gets exactly the wrong-password answer. */
        if (! \App\Support\BrandLock::allows($request, (int) $user->id, 'login')) {
            return response()->json([
                'message' => 'Invalid credentials.',
                'errors' => ['email' => ['Invalid credentials.']],
            ], 422);
        }

        /* SECURITY (2026-08-25): this listed 'suspended' and 'inactive'. There is no
           'inactive' — users.status is
           enum('active','invited','not_invited','suspended','deactivated') — so that
           arm never matched anything, and 'deactivated', the status every off-boarding
           path actually writes, was absent. A deactivated educator, director or
           de-enrolled guardian could therefore still sign in and be issued a fresh
           token. RevokeOffTokensCommand dutifully killed their token every fifteen
           minutes and they simply logged in again.

           Proven on this host before the fix: status=deactivated returned HTTP 200 with
           a token; status=suspended correctly returned 403. Three live accounts were in
           that state, including a departed centre director.

           Uses Audience::OFF_STATUSES so there is ONE definition of "this account is
           switched off". The mail layer has always filtered on that constant; the front
           door was the only place still keeping its own list — which is exactly how the
           two drifted apart without anyone noticing. */
        if (in_array($user->status, \App\Support\Audience::OFF_STATUSES, true)) {
            $this->audit($request, $user->id, 'login_blocked', 'user', $user->id, [
                'login' => $login,
                'reason' => 'account_status',
                'account_status' => $user->status,
            ]);

            return response()->json(['message' => 'Account is not active.'], 403);
        }

        // Sign-in locks (2026-11-10): paused at every agency they belong to -> 423 with who to contact. After the
        // password check, so the answer never tells a stranger an account exists.
        if ($locked = \App\Support\SignInLocks::refusal((int) $user->id, $request, 'password')) {
            return $locked;
        }

        // Scheduled maintenance / downtime — nobody signs in except platform
        // admins (so they can manage or lift the window).
        if (\App\Http\Controllers\Api\MaintenanceController::isDown()) {
            $isPlatformAdmin = \Illuminate\Support\Facades\DB::table('role_assignments')
                ->where('user_id', $user->id)->where('role', 'platform_admin')->where('active', true)->exists();
            if (! $isPlatformAdmin) {
                $w = \App\Http\Controllers\Api\MaintenanceController::window();
                return response()->json([
                    'message' => ($w && $w->message) ? $w->message : 'KiddieTrac is temporarily down for scheduled maintenance. Please try again shortly.',
                    'maintenance' => true,
                ], 503);
            }
        }

        /* A PUBLISHED DEMO ACCOUNT IS ALWAYS READY (2026-10-31): Terms on file, no forced change, no MFA - whatever the
           day brought - so the website's demo phone signs straight in. Demo-only people of a public demo agency only. */
        $isPublicDemo = \App\Support\PublicDemo::isUser((int) $user->id);
        if ($isPublicDemo) { \App\Support\PublicDemo::prepareUser((int) $user->id); $user->refresh(); }

        // v22p7.1: TOTP gate — block token issue if MFA is enabled and the
        // provided code is missing or invalid. Accepts a 6-digit TOTP
        // or a one-time recovery code; consumes the recovery code if used.
        if ($user->two_factor_enabled && $user->two_factor_secret) {
            $code = $data['code'] ?? null;
            if (! $code) {
                return response()->json([
                    'mfa_required' => true,
                    'message' => 'Enter your 6-digit authenticator code to complete sign-in.',
                ], 200);
            }
            $secret = decrypt($user->two_factor_secret);
            $valid = \App\Support\Totp::verify($secret, $code);
            if (! $valid) {
                $raw = DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');
                $hashes = $raw ? (json_decode($raw, true) ?: []) : [];
                foreach ($hashes as $i => $h) {
                    if (Hash::check($code, $h)) {
                        $valid = true;
                        unset($hashes[$i]);
                        DB::table('users')->where('id', $user->id)->update([
                            'two_factor_recovery_codes' => json_encode(array_values($hashes)),
                        ]);
                        break;
                    }
                }
            }
            if (! $valid) {
                $this->audit($request, $user->id, 'mfa_failed', 'user', $user->id);
                return response()->json([
                    'message' => 'Invalid authenticator code.',
                    'errors' => ['code' => ['Code did not match.']],
                ], 422);
            }
        }

        $tokenObj = $user->createToken(
            $data['device_name'],
            ['*'],
            // A demo sign-in is a visit, not a device: two hours (kt:reset-web-demo also signs them all out nightly).
            $isPublicDemo ? now()->addHours(\App\Support\PublicDemo::SESSION_HOURS) : now()->addDays(30)
        );

        /* Signing in proves the invite was accepted. Without this the account
           stays 'invited' for ever unless the onboarding wizard is finished --
           and the mail gate keys off status, so real users got no email. */
        \App\Support\AccountStatus::markClaimed((int) $user->id);

        // v22p39: stamp last login so the admin Users tab can surface
        // 'last seen' next to each user.
        DB::table('users')->where('id', $user->id)->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
            'updated_at' => now(),
        ]);

        // Refresh the analytics device type from the ACTUAL device signing in.
        // It used to be captured once at onboarding and never updated, so a person
        // onboarded via desktop Chrome device-emulation (UA "Android 10; K") stayed
        // "Android" forever even on their real iPhone. device_platform is the native
        // signal (ios/android from the app); for the web we sniff the User-Agent.
        $this->refreshDeviceType($user, (string) ($data['device_platform'] ?? 'unknown'), (string) $request->userAgent());

        /* No device_tokens row here any more (2026-10-01). Login used to write one with a
           random 80-character "token": it was never a push address, WebPushService threw
           it away, and it made people look registered for notifications when they were
           not (31 such rows, two of them the only "device" of staff who were missing
           alerts). Push addresses are written by /push/device and /push/subscribe only. */

        /* WHAT THE LOGIN ROW HAS TO SAY.

           Every one of the 64 login rows on file had a NULL payload: user_id, an IP and
           a User-Agent, and nothing else. When an educator could not get in on
           2026-09-10 the row was there all along — and invisible, because searching the
           audit log for her name, her email or the username she typed matched nothing.
           With five accounts on two addresses, "user 139" is not an answer to "who
           signed in".

           `roles` is the diagnostic that matters. An account with none is the state
           that produces "Forbidden. Required role: guardian" a second later, and this
           is where that becomes readable instead of inferable. */
        $activeRoles = DB::table('role_assignments')->where('user_id', $user->id)
            ->where('active', 1)->pluck('role')->unique()->values()->all();

        \App\Support\SignInAlert::check((int) $user->id, $request, 'password');  // before the login row: see SignInAlert
        $this->audit($request, $user->id, 'login', 'user', $user->id, [
            'identifier' => $login,
            'account' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
            'username' => $user->username,
            'email' => $user->email,
            'device' => (string) ($data['device_platform'] ?? 'unknown'),
            'device_name' => (string) ($data['device_name'] ?? ''),
            'roles' => $activeRoles,
            // Names the fault outright rather than leaving it to be worked out.
            'no_active_role' => $activeRoles === [],
        ]);

        /* The token is issued even when a change is pending, because the change itself
           needs an authenticated call. EnsurePasswordChanged is what makes it useless
           for anything else; this flag is only so the client can go straight to the
           change screen instead of painting a dashboard that will 403. */
        return response()->json([
            'token' => $tokenObj->plainTextToken,
            'expires_at' => $tokenObj->accessToken->expires_at?->toIso8601String(),
            'user' => $this->formatUser($user),
            /* Admin reset OR a password past its age limit (2026-10-22): both mean the
               dashboard's locked "choose a new password" dialog, straight away. */
            'must_change_password' => $this->passwordChangeState($user)[0],
            'password_change_reason' => $this->passwordChangeState($user)[1],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /* THE CLIENT LEARNS ABOUT A PENDING CHANGE ON EVERY BOOT (2026-10-22).

           Anthony: "password reset when you log in allows you to navigate to other screens
           and sections within the portal ... forces you to reset and do not leave that
           screen at all". The only signal used to be the login reply, so a restored
           session, a biometric/PIN unlock or a password that aged out mid-session found out
           only when a screen's request came back 403. /auth/me now says it, with the same
           exemptions as EnsurePasswordChanged, and kt-pw-gate.js locks the portal behind
           the change-password dialog. */
        $user = $request->user();
        $out = $this->formatUser($user);
        [$required, $reason] = $this->passwordChangeState($user);
        $out['must_change_password'] = $required;
        $out['password_change_required'] = $required;
        $out['password_change_reason'] = $reason;
        return response()->json($out);
    }

    /**
     * [required, reason] exactly as EnsurePasswordChanged decides it: off when the gate is
     * switched off, never for an impersonation token, 'admin_reset' for an issued password,
     * 'expired' for one past the age limit (which fails open, as the middleware does).
     */
    private function passwordChangeState($user): array
    {
        if (! config('onboarding.password_gate', true) || ! $user) {
            return [false, null];
        }
        try {
            $t = $user->currentAccessToken();
            if ($t && isset($t->name) && str_starts_with((string) $t->name, 'impersonation:')) {
                return [false, null];
            }
        } catch (\Throwable $e) { /* no token in play (the login call itself) */ }
        if (! empty($user->must_change_password)) {
            return [true, 'admin_reset'];
        }
        try {
            if (\App\Services\PasswordPolicy::isExpired($user->password_changed_at ?? null)) {
                return [true, 'expired'];
            }
        } catch (\Throwable $e) { /* fail open, as the middleware does */ }
        return [false, null];
    }

    /**
     * v22p20 — list every agency this user has agency_admin access to.
     * Used by the frontend to populate the agency switcher.
     */
    /** agency_ids: the agencies this person may switch into; landing_agency_id: the one
        the portal opens in - the same rule agency-switcher.js applies to /auth/agencies. */
    private function landing(User $user, array $roles, $agencyId): array
    {
        try {
            $default = env('DEFAULT_ADMIN_AGENCY_ID') ? (int) env('DEFAULT_ADMIN_AGENCY_ID') : 0;
            // The agency they last switched to (setActiveAgency) wins over the default.
            $last = (int) ($user->last_agency_id ?? 0);
            if (in_array('platform_admin', $roles, true)) {
                if ($last && DB::table('agencies')->where('id', $last)->whereNull('deleted_at')->exists()) {
                    return ['landing_agency_id' => $last, 'agency_ids' => null];
                }
                $first = $default && DB::table('agencies')->where('id', $default)->whereNull('deleted_at')->exists()
                    ? $default : (int) DB::table('agencies')->whereNull('deleted_at')->orderBy('name')->value('id');
                return ['landing_agency_id' => $first ?: ($agencyId ? (int) $agencyId : null), 'agency_ids' => null];
            }
            $ids = DB::table('role_assignments')->join('agencies', 'agencies.id', '=', 'role_assignments.agency_id')
                ->where('role_assignments.user_id', $user->id)->where('role_assignments.role', 'agency_admin')
                ->where('role_assignments.active', true)->whereNull('agencies.deleted_at')
                ->orderBy('agencies.name')->distinct()->pluck('agencies.id')->map(fn ($v) => (int) $v)->values()->all();
            if ($ids) {
                if ($last && in_array($last, $ids, true)) return ['landing_agency_id' => $last, 'agency_ids' => $ids];
                return ['landing_agency_id' => ($default && in_array($default, $ids, true)) ? $default : $ids[0], 'agency_ids' => $ids];
            }
        } catch (\Throwable $e) {
        }
        return ['landing_agency_id' => $agencyId ? (int) $agencyId : null, 'agency_ids' => null];
    }

    public function myAgencies(Request $request): JsonResponse
    {
        // v22p21: platform_admin sees all agencies; agency_admin sees only theirs.
        $isPlatformAdmin = DB::table('role_assignments')
            ->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')
            ->where('active', true)
            ->exists();
        if ($isPlatformAdmin) {
            $rows = DB::table('agencies')
                ->whereNull('deleted_at')
                ->select('id', 'name', 'slug', 'logo_url')
                ->orderBy('name')
                ->get();
            return response()->json(['agencies' => $rows, 'is_platform_admin' => true]);
        }
        $rows = DB::table('role_assignments')
            ->join('agencies', 'agencies.id', '=', 'role_assignments.agency_id')
            ->where('role_assignments.user_id', $request->user()->id)
            ->where('role_assignments.role', 'agency_admin')
            ->where('role_assignments.active', true)
            ->whereNull('agencies.deleted_at')
            ->select('agencies.id', 'agencies.name', 'agencies.slug', 'agencies.logo_url')
            ->distinct()
            ->orderBy('agencies.name')
            ->get();
        $rows = \App\Support\BrandLock::filterAgencies($request, (int) $request->user()->id, $rows);   // only this app's agencies
        return response()->json(['agencies' => $rows]);
    }

    /**
     * v22p20 — validate that the caller has access to the target agency.
     * Frontend stores it in sessionStorage and sends as X-Active-Agency-Id.
     */
    public function setActiveAgency(Request $request): JsonResponse
    {
        $data = $request->validate(['agency_id' => ['required', 'integer']]);
        // v22p21: platform_admin can switch to ANY active agency.
        $isPlatformAdmin = DB::table('role_assignments')
            ->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')
            ->where('active', true)
            ->exists();
        $ok = $isPlatformAdmin
            ? DB::table('agencies')->where('id', $data['agency_id'])->whereNull('deleted_at')->exists()
            : DB::table('role_assignments')
                ->where('user_id', $request->user()->id)
                ->where('role', 'agency_admin')
                ->where('agency_id', $data['agency_id'])
                ->where('active', true)
                ->exists();
        if (! $ok) {
            return response()->json(['message' => 'You do not have access to that agency.'], 403);
        }
        /* REMEMBERED FOR THE NEXT SIGN-IN (2026-10-23, Anthony: "when i login as superadmin,
           remember the last agency that I selected and login back into that"). landing() opens
           it next time, while it is still one this person may enter. */
        try {
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'last_agency_id')) {
                DB::table('users')->where('id', $request->user()->id)->update(['last_agency_id' => (int) $data['agency_id']]);
            }
        } catch (\Throwable $e) {
        }
        $agency = DB::table('agencies')->where('id', $data['agency_id'])->first(['id', 'name', 'slug']);
        return response()->json(['active' => $agency]);
    }

    public function logout(Request $request): JsonResponse
    {
        /* SIGNING OUT LEAVES THE PHONE (2026-11-02). The app's push address stayed linked to whoever signed out, so a
           phone handed to someone else (or left signed out) kept showing that person's notifications until another
           account registered on it. The address registered by THIS sign-in is removed with it; the app posts it again
           on the next sign-in (kt-native-push.js re-registers on every fresh load). A biometric/PIN "sign out" keeps
           its session for the unlock and never calls this, so those phones keep their notifications. */
        /* REVERSED 2026-11-03 (Anthony: "alerts from the bell when app on phone is idle or not logged in the sounds do
           not announce" - asked, he chose full alerts after sign-out). The phone keeps its push address, so a parent
           timed out after 30 minutes still hears the bell. A different person signing in on the phone takes the
           address over (PushController::register moves an existing token to the new user). */
        $request->user()->currentAccessToken()?->delete();
        return response()->json(['message' => 'Logged out']);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['string', 'max:80'],
            'last_name' => ['string', 'max:80'],
            'preferred_name' => ['nullable', 'string', 'max:80'],
            'phone' => ['required', 'string', 'max:40'],
            'date_of_birth' => ['nullable', 'date'],
            'locale' => ['nullable', 'string', 'max:10'],
            'timezone' => ['nullable', 'string', 'max:60'],
            // Optional username — settable/changeable here after the fact.
            'username' => ['nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
        ]);

        if (array_key_exists('username', $data) && $data['username'] !== null && $data['username'] !== '') {
            $taken = DB::table('users')
                ->whereRaw('LOWER(username) = ?', [mb_strtolower(trim($data['username']))])
                ->where('id', '!=', $request->user()->id)
                ->whereNull('deleted_at')->exists();
            if ($taken) {
                return response()->json([
                    'message' => 'That username is already taken.',
                    'errors' => ['username' => ['That username is already taken — try another.']],
                ], 422);
            }
            $data['username'] = trim($data['username']);
        } else {
            // Empty/absent → don't overwrite an existing username on a partial save.
            unset($data['username']);
        }

        DB::table('users')
            ->where('id', $request->user()->id)
            ->update([...$data, 'updated_at' => now()]);

        return response()->json($this->formatUser(User::find($request->user()->id)));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', \App\Services\PasswordPolicy::rule()],
        ]);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json([
                'message' => 'Current password incorrect.',
                'errors' => ['current_password' => ['Current password is incorrect.']],
            ], 422);
        }

        \App\Services\PasswordPolicy::assertNotRecentlyUsed($user->id, $data['new_password'], 'new_password');
        $newHash = Hash::make($data['new_password']);
        DB::table('users')->where('id', $user->id)->update([
            'password' => $newHash,
            // Chosen, not issued — the gate opens.
            'must_change_password' => false,
            'updated_at' => now(),
        ]);
        \App\Services\PasswordPolicy::record($user->id, $newHash);

        /* A NEW PASSWORD ENDS EVERY OTHER SESSION (2026-10-01). Other devices kept
           working after a password change, so "change your password" — what the
           new-sign-in email tells somebody who did not recognise a sign-in — did not
           actually remove whoever was in. This device stays signed in; the rest go. */
        try {
            $current = $user->currentAccessToken();
            if ($current && isset($current->id)) {           // never delete the one in use
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', get_class($user))->where('tokenable_id', $user->id)
                    ->where('id', '!=', $current->id)->delete();
            }
        } catch (\Throwable $e) { /* the password is changed either way */ }

        /* The age the 90-day rotation is measured from. Stamped wherever a password is
           actually set, or the clock never starts and the policy is decorative. */
        try {
            DB::table('users')->where('id', $user->id)->update([
                'password_changed_at' => now(),
                'password_expiry_notified_at' => null,
            ]);
        } catch (\Throwable $e) { /* never fail a password change over its own bookkeeping */ }

        $this->audit($request, $user->id, 'password_changed', 'user', $user->id, [
            'cleared_forced_change' => ! empty($user->must_change_password),
        ]);

        return response()->json(['message' => 'Password updated']);
    }

    /**
     * POST /api/v1/auth/forgot
     * Generates a reset token and emails it.
     * Always returns success (prevents email enumeration).
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        /* A RESET BELONGS TO AN ACCOUNT, NOT TO AN INBOX (2026-09-15).

           `email` is the login IDENTIFIER, exactly as it is on the sign-in form — an
           address or a username — and `username` is the same optional disambiguator that
           form already sends. On an address held by several accounts a username narrows
           the request to ONE of them: one token, one email, and only that account's
           outstanding tokens invalidated. Asking for your own reset can no longer revoke
           a colleague's pending invite that happens to sit on the same address.

           Without a username a shared address still gets one token and one labelled email
           PER live account. That fallback stays deliberately: somebody locked out of a
           password very often does not know their username either, and demanding one
           would rebuild the exact wall this area exists to remove — see login()'s
           needs_username, which cost Lloydene King seven sign-in attempts. Every token is
           stamped with its own user_id either way, so a link only ever sets the account it
           names.

           Nothing here is disclosed. A username that matches nothing, and a username that
           names a different account than the address, both return the same message an
           unknown address returns, and both write an audit row saying which it was.

           The account scope is the front door's: not soft-deleted, not switched off. A
           reset for an account that cannot be signed into only ever produces a password
           nobody can use. (Anthony, 2026-09-14 / 2026-09-15) */
        $data = $request->validate([
            'email' => ['required', 'string', 'max:180'],
            'username' => ['nullable', 'string', 'max:50'],
            /* WHERE THE CODE GOES (2026-10-15, Anthony: "give them option to send text or
               voice call along side email"). Email keeps its link and gains the code; a
               text or a call carries the code only. Default email = the old request. */
            'channel' => ['nullable', 'in:email,sms,voice'],
        ]);
        $channel = $data['channel'] ?? 'email';
        $login = trim((string) $data['email']);
        $uname = ! empty($data['username']) ? mb_strtolower(trim((string) $data['username'])) : '';
        /* Lorraine Cooper, 2026-10-09: her reset arrived with her address in BOTH fields,
           was read as "the account whose username is coopey…@gmail.com", matched nothing,
           and no email went out. An address repeated as the username is no username. */
        if ($uname !== '' && $uname === mb_strtolower($login)) {
            $uname = '';
        }
        $looksLikeEmail = strpos($login, '@') !== false;
        /* A MOBILE NUMBER is an identifier too, now that a code can be texted. Digits and
           phone punctuation only, at least ten digits, and no username given. */
        $looksLikePhone = ! $looksLikeEmail && $uname === ''
            && preg_match('/^\+?[\d\s().-]+$/', $login) === 1
            && \App\Support\Handset::last10($login) !== '';
        $email = $looksLikeEmail ? $login : '';

        $accounts = collect();
        $narrowed = false;   // a username picked ONE account out of the address
        $refusal = null;     // why nothing was sent, for the audit trail

        if ($looksLikePhone) {
            /* Every live account on that number (a phone can be shared, as an address can).
               Each gets its own row; one code goes to the handset. */
            $onPhone = \App\Support\Handset::accounts($login)->pluck('id')->all();
            $accounts = $onPhone ? DB::table('users')->whereIn('id', $onPhone)
                ->whereNull('deleted_at')
                ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES)
                ->orderBy('id')->get() : collect();
            if ($accounts->isEmpty()) {
                $refusal = 'no_live_account_on_this_phone';
            }
        } elseif ($uname !== '' || ! $looksLikeEmail) {
            $wanted = $uname !== '' ? $uname : mb_strtolower($login);
            $q = DB::table('users')
                ->whereRaw('LOWER(username) = ?', [$wanted])
                ->whereNull('deleted_at')
                ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES);
            /* Both given: they must name the SAME account. A mismatched or browser
               -autofilled username must never fall back to resolving by address — that
               is the wrong-account bug wearing a different hat. */
            if ($uname !== '' && $looksLikeEmail) {
                $q->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($login)]);
            }
            $one = $q->first();
            if ($one) {
                $accounts = collect([$one]);
                $email = (string) $one->email;
                $narrowed = true;
            } else {
                /* Name the refusal precisely. These are three different situations for
                   whoever reads the log — a typo, an account that was switched off, and
                   a username that belongs to somebody else's address — and they were all
                   being written as the same row. */
                /* AN ARCHIVED ACCOUNT IS NOT A TYPO (2026-09-21).

                   This looked only at live rows, so a username belonging to an account
                   that had been ARCHIVED came back as `no_such_username` - the same row a
                   misspelling writes. Safia Ali archived her own educator login
                   (safia-educator) on 16 Sep and then asked to reset it eight times over
                   five days; every attempt was filed as though she had mistyped it, so
                   nothing in the log said what was actually wrong.

                   Withholding it from the REQUESTER is deliberate and unchanged - the
                   response below still says the same thing for every outcome. This is
                   only about what the agency's own audit log is allowed to say. */
                $held = DB::table('users')->whereRaw('LOWER(username) = ?', [$wanted])->first();
                if (! $held) {
                    $refusal = 'no_such_username';
                } elseif ($held->deleted_at) {
                    $refusal = 'that_account_was_archived';
                } elseif (in_array($held->status, \App\Support\Audience::OFF_STATUSES, true)) {
                    $refusal = 'that_username_is_switched_off';
                } else {
                    $refusal = 'username_and_email_name_different_accounts';
                }
            }
        } else {
            $accounts = \App\Support\EmailAccounts::live($email);
            if ($accounts->isEmpty()) {
                $any = DB::table('users')
                    ->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($email)])
                    ->count();
                $refusal = $any > 0
                    ? 'every_account_on_this_email_is_deleted_or_switched_off'
                    : 'no_such_email';
            }
        }

        if ($accounts->isEmpty()) {
            /* A request matching nothing used to vanish completely, so "I don't see any
               attempts to reset the password" had no answer either way. Recorded with no
               user_id; the response below is unchanged, nothing is disclosed. */
            /* WHOSE ACCOUNT WAS THIS? (2026-09-21)

               Anthony: "safia sent a few password resets and they are not logging."
               They were logging - with agency_id NULL, which the audit viewer excludes
               from every agency on purpose, so nobody at iLearn could see that one of
               their admins had been locked out and retrying for five days.

               "No live account" is not the same as "no account". The identifier here
               named a real archived user, and an archived user still knows which agency
               it belonged to. Resolve it and stamp the row so the people who can actually
               DO something about it are the ones who see it. 10 of the 20 rows already on
               file resolve this way; the rest - probes, typos, addresses we have never
               heard of - genuinely have no owner and stay platform-level, which is the
               correct place for them.

               Deliberately NOT disclosed to the requester: the response below is
               unchanged and identical for every outcome. This only decides which audit
               log the row appears in. */
            $owner = null;
            if ($uname !== '') {
                $owner = DB::table('users')->whereRaw('LOWER(username) = ?', [$uname])
                    ->first(['id', 'first_name', 'last_name', 'status', 'deleted_at']);
            }
            if (! $owner && $looksLikeEmail) {
                /* Only when the address names exactly ONE account. A shared address
                   (see EmailAccounts) would otherwise attribute the attempt to whichever
                   row happened to sort first - and on a cross-agency address that is a
                   row filed under the wrong tenant. */
                $onEmail = DB::table('users')->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($login)])
                    ->get(['id', 'first_name', 'last_name', 'status', 'deleted_at']);
                if ($onEmail->count() === 1) {
                    $owner = $onEmail->first();
                }
            }

            $ownerAgency = null;
            if ($owner) {
                /* Any assignment, active or not: the roles on an archived account are
                   switched off, and that is exactly the account we are trying to name. */
                $ownerAgency = DB::table('role_assignments')->where('user_id', $owner->id)
                    ->whereNotNull('agency_id')->orderByRaw("role = 'guardian' ASC")
                    ->value('agency_id');
            }

            $this->audit($request, null, 'password_reset_unmatched', $owner ? 'user' : null,
                $owner ? (int) $owner->id : null, array_filter([
                    'identifier' => $login,
                    'username' => $uname !== '' ? $uname : null,
                    'reason' => $refusal ?: 'no_match',
                    /* Readable on its own, without a second lookup - the log has to say
                       WHAT was affected, not just that something was. */
                    'account' => $owner ? trim($owner->first_name . ' ' . $owner->last_name) : null,
                    'account_status' => $owner ? ($owner->deleted_at ? 'archived' : $owner->status) : null,
                    'archived_at' => $owner && $owner->deleted_at ? (string) $owner->deleted_at : null,
                    'summary' => $owner
                        ? ('A password reset was asked for "' . ($uname !== '' ? $uname : $login)
                            . '", which belongs to ' . trim($owner->first_name . ' ' . $owner->last_name)
                            . ($owner->deleted_at
                                ? ' - an account ARCHIVED on ' . substr((string) $owner->deleted_at, 0, 10)
                                    . '. No email was sent, and none can be: the account no longer exists. '
                                    . 'Restore it, or point them at their remaining account.'
                                : ' - which cannot currently be signed into (' . $owner->status . '). '
                                    . 'No email was sent.')
                        )
                        : null,
                ], fn ($v) => $v !== null), $ownerAgency ? (int) $ownerAgency : null);
        }

        /* Invalidate outstanding tokens for the accounts being re-minted for, and NOTHING
           else. This used to clear every unused row on the ADDRESS, which is how one
           person's reset request revoked another person's live invite. */
        if ($accounts->isNotEmpty()) {
            $ids = $accounts->pluck('id')->all();
            DB::table('password_resets')
                ->whereNull('used_at')
                ->where(function ($q) use ($ids, $email, $narrowed) {
                    $q->whereIn('user_id', $ids);
                    /* 35 legacy rows carry no user_id. They can only be attributed when
                       the address means exactly one account; when it is shared,
                       resetPassword() already refuses them, so leave them rather than
                       guess whose they are. */
                    if (! $narrowed && $email !== '' && count($ids) === 1) {
                        $q->orWhere(function ($q2) use ($email) {
                            $q2->whereNull('user_id')->where('email', $email);
                        });
                    }
                })
                ->update(['used_at' => now()]);
        }

        /* Label the email with its username whenever the ADDRESS is shared — including
           when a username narrowed us to one account, because the person is choosing
           between accounts either way and the link must say which one it opens. */
        $sharedAddress = $email !== '' && \App\Support\EmailAccounts::live($email)->count() > 1;

        /* ONE CODE PER REQUEST, random_int (CSPRNG), stored only as a hash on every row
           this request mints - a shared address or phone gets one code, and whichever
           account the person then picks is the one reset. */
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $codeHash = Hash::make($code);
        $byPhone = [];

        foreach ($accounts as $user) {
            $acctEmail = (string) $user->email;
            $token = Str::random(64);
            DB::table('password_resets')->insert([
                'code_hash' => $codeHash,
                'channel' => $channel,
                'code_attempts' => 0,
                'code_expires_at' => now()->addMinutes(self::RESET_CODE_TTL_MINUTES),
                'email' => $acctEmail,
                // STAMPED. 35 existing rows carry no user_id, which is what forced the
                // consume side to re-guess the account from the address.
                'user_id' => $user->id,
                'token' => hash('sha256', $token), // Store hash, not plaintext
                'expires_at' => now()->addMinutes(self::RESET_TOKEN_TTL_MINUTES),
                'requester_ip' => $request->ip(),
                'created_at' => now(),
            ]);

            // Build reset URL — the reset page is served by the SPA/portal at
            // app.kiddietrac.com. The old link used config('app.url') = the API
            // host (api.kiddietrac.com) → 404; config('app.frontend_url') is the
            // unset dev default (localhost:3000). Use the production portal URL
            // directly, matching the rest of the codebase. (v22p97)
            $portalUrl = 'https://app.kiddietrac.com';
            $resetUrl = $portalUrl.'/reset-password.html?token='.$token.'&email='.urlencode($acctEmail);

            if ($channel !== 'email') {
                $byPhone[] = $user;   // sent once per handset, after this loop
                continue;
            }

            try {
                /* A password reset belongs to the PERSON, not to a tenant. Somebody
                   locked out of one agency must not be kept out because a different
                   agency they also have an account in has its mail switched off. */
                Mail::to($acctEmail)->send((new PasswordResetEmail(
                    recipientName: $user->first_name ?? 'there',
                    resetUrl: $resetUrl,
                    expiresInMinutes: (string) self::RESET_TOKEN_TTL_MINUTES,
                    // Only when there is something to tell apart - a single-account
                    // address gets exactly the email it got before.
                    accountLabel: $sharedAddress ? ($user->username ?: ('account #'.$user->id)) : null,
                    code: $code,
                ))->withSymfonyMessage(function ($msg) {
                    \App\Support\MailScope::platform($msg);
                }));
                $this->audit($request, $user->id, 'password_reset_requested', 'user', $user->id, [
                    'email' => $acctEmail,
                    'username' => $user->username,
                    'account_status' => $user->status,
                    'narrowed_by_username' => $narrowed,
                    'of_accounts_on_this_email' => $accounts->count(),
                ]);
            } catch (Throwable $e) {
                Log::error('Password reset email failed', ['error' => $e->getMessage(), 'email' => $acctEmail]);
                $this->audit($request, $user->id, 'password_reset_send_failed', 'user', $user->id, [
                    'email' => $acctEmail,
                    'reason' => mb_substr($e->getMessage(), 0, 180),
                ]);
                // Still return success to user — don't leak whether the email exists
            }
        }

        if ($byPhone) {
            $this->sendResetCodeByPhone($request, $byPhone, $channel, $code);
        }

        /* Identical for every outcome and every channel - nothing says whether an account
           matched, which phone it has, or whether its agency can text or call. */
        return response()->json([
            'message' => $channel === 'email'
                ? 'If an account matches, we\'ve emailed a 6-digit code and a reset link.'
                : ($channel === 'sms'
                    ? 'If an account matches and has a mobile number, we\'ve texted it a 6-digit code.'
                    : 'If an account matches and has a phone number, we\'re calling it now with a 6-digit code.'),
            'code_minutes' => self::RESET_CODE_TTL_MINUTES,
        ]);
    }

    /**
     * Text or ring the code: ONE message per handset, from the account's own agency line.
     *
     * Deliberately outside the broadcast gates (Anthony, 2026-10-15: "send regardless as
     * this is outside of general marketing and used for security and reset password
     * purposes"): no opt-in, contact-category, do-not-contact or duplicate check - the
     * person asked for this a second ago. What still applies: the agency's own SMS / voice
     * switch and carrier setup (the line is theirs), and the carrier's own STOP block,
     * which no sender can override. Neither log stores the code readable.
     */
    private function sendResetCodeByPhone(Request $request, array $users, string $channel, string $code): void
    {
        $phones = DB::table('users')->whereIn('id', array_map(fn ($u) => $u->id, $users))->pluck('phone', 'id');
        $done = [];   // last10 => true

        foreach ($users as $u) {
            $phone = (string) ($phones[$u->id] ?? '');
            $key = \App\Support\Handset::last10($phone);
            $agencyId = (int) (\App\Support\AgencyMail::agencyOfUser((int) $u->id) ?? 0);
            $agency = $agencyId ? DB::table('agencies')->where('id', $agencyId)
                ->first(['id', 'name', 'sms_enabled', 'voice_enabled', 'powered_by_visible']) : null;

            $why = null;
            if ($key === '') {
                $why = 'no phone number on this account';
            } elseif (isset($done[$key])) {
                // Shared handset: the one code already went; this account is in it.
                $this->audit($request, $u->id, 'password_reset_requested', 'user', $u->id, [
                    'channel' => $channel, 'phone' => '•••' . substr($key, -4), 'shared_phone' => true,
                ], $agencyId ?: null);
                continue;
            } elseif (! $agency) {
                $why = 'no agency to send from';
            } elseif ($channel === 'sms' && ! $agency->sms_enabled) {
                $why = 'texts are switched off for this agency';
            } elseif ($channel === 'voice' && ! $agency->voice_enabled) {
                $why = 'phone calls are switched off for this agency';
            }

            $ok = false;
            if ($why === null) {
                // A white-label agency's people hear the agency's name, not ours.
                $brand = ($agency->powered_by_visible ?? 1) ? 'KiddieTrac' : (string) $agency->name;
                try {
                    if ($channel === 'sms') {
                        $body = $brand . ': your password reset code is ' . $code . '. It expires in '
                            . self::RESET_CODE_TTL_MINUTES . ' minutes. Never share it.';
                        $rowId = DB::table('sms_messages')->insertGetId([
                            'agency_id' => $agencyId, 'to_user_id' => $u->id, 'to_phone' => $phone,
                            'body' => str_replace($code, '••••••', $body),
                            'category' => 'password_reset', 'status' => 'queued', 'created_at' => now(),
                        ]);
                        $r = \App\Support\SmsGateway::deliver($agencyId, $phone, $body);
                        $ok = (bool) $r['ok'];
                        DB::table('sms_messages')->where('id', $rowId)->update($ok
                            ? ['status' => 'sent', 'sent_at' => now(), 'provider' => $r['provider'], 'provider_ref' => $r['ref'],
                               'twilio_sid' => $r['provider'] === 'twilio' ? $r['ref'] : null]
                            : ['status' => 'failed', 'provider' => $r['provider'], 'error' => $r['error']]);
                        \App\Support\SmsInbound::audit($rowId);
                        if (! $ok) { $why = 'carrier refused: ' . mb_substr((string) $r['error'], 0, 140); }
                    } else {
                        $digits = implode(', ', str_split($code));
                        $spoken = 'Hello. This is ' . $brand . '. Your password reset code is ' . $digits
                            . '. Again, your code is ' . $digits . '. It expires in '
                            . self::RESET_CODE_TTL_MINUTES . ' minutes. Goodbye.';
                        $ok = app(VoiceController::class)->callOne($agencyId, (int) $u->id, $phone,
                            str_replace($digits, '•, •, •, •, •, •', $spoken), 'password_reset',
                            null, true, false, null, $spoken);
                        if (! $ok) { $why = 'the call was not placed (see the agency\'s call log)'; }
                    }
                } catch (Throwable $e) {
                    Log::error('Password reset code send failed', ['channel' => $channel, 'user' => $u->id, 'error' => $e->getMessage()]);
                    $why = 'error: ' . mb_substr($e->getMessage(), 0, 140);
                }
            }

            if ($ok) { $done[$key] = true; }
            $this->audit($request, $u->id, $ok ? 'password_reset_requested' : 'password_reset_send_failed', 'user', $u->id,
                array_filter([
                    'channel' => $channel,
                    'phone' => $key !== '' ? '•••' . substr($key, -4) : null,
                    'username' => $u->username ?? null,
                    'reason' => $why,
                ], fn ($v) => $v !== null), $agencyId ?: null);
        }
    }

    /**
     * POST /api/v1/auth/forgot/verify  {email (the same identifier), username?, code}
     *
     * The code typed on the sign-in page. A right code returns a fresh one-time reset
     * token per matching account, and the existing reset page (with its password
     * policy, history check and session revocation) takes over from there. A wrong one
     * counts against every live code for those accounts; at five the codes die.
     */
    public function verifyResetCode(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:180'],
            'username' => ['nullable', 'string', 'max:50'],
            'code' => ['required', 'string', 'max:20'],
        ]);
        $login = trim((string) $data['email']);
        $uname = ! empty($data['username']) ? mb_strtolower(trim((string) $data['username'])) : '';
        $code = preg_replace('/\D/', '', (string) $data['code']) ?? '';
        $fail = fn () => response()->json([
            'message' => 'That code didn\'t work or has expired. Check it, or send a new one.',
        ], 422);

        // The same three ways in as forgotPassword(): username, address, phone.
        $q = DB::table('users')->whereNull('deleted_at')->whereNotIn('status', \App\Support\Audience::OFF_STATUSES);
        if ($uname !== '' && $uname !== mb_strtolower($login)) {
            $q->whereRaw('LOWER(username) = ?', [$uname]);
            if (strpos($login, '@') !== false) { $q->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($login)]); }
        } elseif (strpos($login, '@') !== false) {
            $q->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower($login)]);
        } elseif (preg_match('/^\+?[\d\s().-]+$/', $login) === 1 && \App\Support\Handset::last10($login) !== '') {
            $q->whereIn('id', \App\Support\Handset::accounts($login)->pluck('id')->all() ?: [0]);
        } else {
            $q->whereRaw('LOWER(username) = ?', [mb_strtolower($login)]);
        }
        $ids = $q->pluck('id')->all();

        $rows = (strlen($code) !== 6 || ! $ids) ? collect() : DB::table('password_resets')
            ->whereIn('user_id', $ids)->whereNull('used_at')->whereNotNull('code_hash')
            ->where('code_expires_at', '>', now())
            ->where('code_attempts', '<', self::RESET_CODE_MAX_ATTEMPTS)
            ->orderByDesc('id')->get();
        $hits = $rows->filter(fn ($r) => Hash::check($code, (string) $r->code_hash));

        if ($hits->isEmpty()) {
            if ($rows->isNotEmpty()) {
                DB::table('password_resets')->whereIn('id', $rows->pluck('id')->all())->increment('code_attempts');
            }
            $this->audit($request, $ids[0] ?? null, 'password_reset_code_failed', $ids ? 'user' : null, $ids[0] ?? null, [
                'identifier' => $login,
                'reason' => ! $ids ? 'no_matching_account' : ($rows->isEmpty() ? 'no_live_code' : 'wrong_code'),
                'live_codes' => $rows->count(),
            ]);

            return $fail();
        }

        $out = [];
        foreach ($hits->unique('user_id') as $r) {
            $u = DB::table('users')->where('id', $r->user_id)->whereNull('deleted_at')
                ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES)
                ->first(['id', 'email', 'username', 'first_name', 'last_name']);
            if (! $u) { continue; }
            // Everything outstanding for this account is spent, the code included.
            DB::table('password_resets')->where('user_id', $u->id)->whereNull('used_at')->update(['used_at' => now()]);
            $token = Str::random(64);
            DB::table('password_resets')->insert([
                'email' => (string) $u->email,
                'user_id' => $u->id,
                'token' => hash('sha256', $token),
                'channel' => $r->channel,
                'expires_at' => now()->addMinutes(self::CODE_TOKEN_TTL_MINUTES),
                'requester_ip' => $request->ip(),
                'created_at' => now(),
            ]);
            $this->audit($request, $u->id, 'password_reset_code_verified', 'user', $u->id, [
                'channel' => $r->channel, 'username' => $u->username,
            ]);
            $name = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
            $out[] = ['label' => $u->username ?: $name, 'name' => $name, 'email' => (string) $u->email, 'token' => $token];
        }

        return $out ? response()->json(['accounts' => $out]) : $fail();
    }

    /**
     * POST /api/v1/auth/reset
     * Consumes a token and sets a new password.
     */
    /**
     * POST /auth/reset/check {token, email?} — is this reset link still good? Asked by the
     * reset page as it opens, so an expired link says so BEFORE anyone types a password.
     * (2026-10-23: Umera Aziz opened a four-day-old link and was refused three times, after
     * typing a new password each time; the page only found out on submit.) The token is the
     * secret; nothing about the account is returned.
     */
    public function resetCheck(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:200'], 'email' => ['nullable', 'string', 'max:180']]);
        $row = DB::table('password_resets')->where('token', hash('sha256', $data['token']))->orderByDesc('id')->first();
        if (! $row || (! empty($data['email']) && $row->email && strcasecmp($row->email, $data['email']) !== 0)) {
            return response()->json(['valid' => false, 'reason' => 'unknown', 'can_resend' => false]);
        }
        if ($row->used_at) {
            $reason = 'used';
        } elseif (now()->gte(\Illuminate\Support\Carbon::parse($row->expires_at))) {
            $reason = 'expired';
        } else {
            return response()->json(['valid' => true]);
        }
        $newer = DB::table('password_resets')->where('id', '>', $row->id)
            ->where(fn ($q) => $row->user_id ? $q->where('user_id', $row->user_id) : $q->where('email', $row->email))->exists();
        return response()->json(['valid' => false, 'reason' => $newer && $reason === 'used' ? 'replaced' : $reason,
            'can_resend' => (bool) $row->email && (bool) $row->user_id]);
    }

    /**
     * POST /auth/reset/resend {token} — "Email me a new link" from an expired or used link.
     * The old token names its account, so the fresh link goes to that one account's address
     * through the normal Forgot-password path (same email, same audit, same limits).
     */
    public function resetResend(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:200']]);
        $row = DB::table('password_resets')->where('token', hash('sha256', $data['token']))->orderByDesc('id')->first();
        $u = ($row && $row->user_id && $row->email) ? DB::table('users')->where('id', $row->user_id)->first(['id', 'email', 'username']) : null;
        if (! $u || ! $u->email) {
            return response()->json(['message' => 'Please go back to sign in and choose "Forgot password".'], 422);
        }
        $this->audit($request, (int) $u->id, 'password_reset_link_resent', 'user', (int) $u->id, ['from_reset_id' => (int) $row->id]);
        $sub = Request::create('/api/v1/auth/forgot', 'POST',
            array_filter(['email' => $u->email, 'username' => $u->username ?: null, 'channel' => 'email']), [], [], $request->server->all());
        $sub->headers->set('Accept', 'application/json');
        $this->forgotPassword($sub);
        return response()->json(['ok' => true, 'message' => 'A new link is on its way to your email. It works for 60 minutes.']);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            /* Optional since 2026-10-15: a token minted by a texted code may belong to an
               account with no address. The 64-character token is the secret either way;
               when an address IS sent it still has to match. */
            'email' => ['nullable', 'email'],
            'token' => ['required', 'string'],
            'new_password' => ['required', 'string', \App\Services\PasswordPolicy::rule()],
        ]);
        $data['email'] = $data['email'] ?? '';

        $hashedToken = hash('sha256', $data['token']);
        $record = DB::table('password_resets')
            ->when($data['email'] !== '', fn ($q) => $q->where('email', $data['email']))
            ->where('token', $hashedToken)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $record) {
            /* Recorded. Someone clicking an expired link and being told "invalid or
               expired" left no trace at all, so from the log it looked as though they
               had never tried. */
            $this->audit($request, null, 'password_reset_failed', null, null, [
                'email' => $data['email'],
                'reason' => 'token_invalid_used_or_expired',
            ]);

            return response()->json([
                'message' => 'Invalid or expired reset link. Request a new one.',
            ], 422);
        }

        /* THE TOKEN NAMES ITS OWN ACCOUNT. The email fallback is only for the 35
           legacy rows minted before forgotPassword() stamped user_id; it is now
           scoped the same way the minting side is, and REFUSES an ambiguous address
           rather than taking the lowest id. Guessing here is what set the wrong
           account's password on 2026-09-14. */
        $user = null;
        if ($record->user_id ?? null) {
            $user = DB::table('users')->where('id', $record->user_id)->first();
        } else {
            $candidates = DB::table('users')
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $data['email']))])
                ->whereNull('deleted_at')
                ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES)
                ->get();

            if ($candidates->count() > 1) {
                $this->audit($request, null, 'password_reset_failed', null, null, [
                    'email' => $data['email'],
                    'reason' => 'legacy_token_cannot_say_which_of_several_accounts',
                    'account_ids' => $candidates->pluck('id')->all(),
                ]);

                return response()->json([
                    'message' => 'This link is older than your second account. Request a new reset link.',
                ], 422);
            }

            $user = $candidates->first();
        }

        if (! $user) {
            $this->audit($request, null, 'password_reset_failed', null, null, [
                'email' => $data['email'],
                'reason' => 'account_not_found_or_switched_off',
            ]);

            return response()->json(['message' => 'Account not found.'], 422);
        }
        // A reset link cannot switch a suspended or deactivated account back on (2026-11-05, see setPassword).
        if (in_array((string) $user->status, \App\Support\Audience::OFF_STATUSES, true)) {
            $this->audit($request, (int) $user->id, 'password_reset_failed', 'user', (int) $user->id, [
                'email' => $data['email'],
                'reason' => 'account_switched_off',
            ]);

            return response()->json(['message' => 'This account has been switched off. Please contact your centre.'], 422);
        }

        /* A rejected password ("you have used this one recently") throws out of here
           as a validation error and left no audit row, so somebody stuck in that loop
           was indistinguishable from somebody who never tried. */
        try {
            \App\Services\PasswordPolicy::assertNotRecentlyUsed($user->id, $data['new_password'], 'new_password');
        } catch (Throwable $e) {
            $this->audit($request, (int) $user->id, 'password_reset_failed', 'user', (int) $user->id, [
                'email' => $data['email'],
                'reason' => 'password_recently_used',
            ]);

            throw $e;
        }

        $newHash = Hash::make($data['new_password']);

        DB::transaction(function () use ($user, $data, $newHash, $record): void {
            DB::table('users')->where('id', $user->id)->update([
                'password' => $newHash,
                'status' => 'active',
                // Whatever they were carrying, they have now chosen one.
                'must_change_password' => false,
                'updated_at' => now(),
            ]);
            \App\Services\PasswordPolicy::record($user->id, $newHash);

            DB::table('password_resets')->where('id', $record->id)->update([
                'used_at' => now(),
            ]);

            // Invalidate all existing tokens — force re-login on all devices
            DB::table('personal_access_tokens')
                ->where('tokenable_id', $user->id)
                ->where('tokenable_type', \App\Models\User::class)
                ->delete();
        });

        // Names the account that actually changed, so "whose password did this set?"
        // is answerable from the row without re-deriving it from the address.
        $this->audit($request, $user->id, 'password_reset_completed', 'user', $user->id, [
            'email' => $data['email'],
            'username' => $user->username ?? null,
            'token_id' => $record->id,
        ]);

        return response()->json(['message' => 'Password updated. Please log in with your new password.']);
    }

    /**
     * POST /api/v1/auth/set-password
     * v22p93 — token-only set-password for invite links (no email required).
     * Identifies the user from the token alone, sets the password, and returns
     * an auth token so the user is signed in immediately (no second login).
     */
    public function setPasswordFromToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token'    => ['required', 'string'],
            'password' => ['required', 'string', \App\Services\PasswordPolicy::rule()],
        ]);

        // Accept either a plaintext token or its sha256 (invites store the hash).
        $hashed = hash('sha256', $data['token']);
        $record = DB::table('password_resets')
            ->where(function ($q) use ($data, $hashed) {
                $q->where('token', $data['token'])->orWhere('token', $hashed);
            })
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();

        if (! $record) {
            /* ONBOARDING ATTEMPTS ARE NOW RECORDED. Only success was audited, so an
               invite link that had expired - or had already been invalidated by a
               second welcome email issued moments later - produced no row at all.

               WHOSE LINK, AND WHY (2026-10-21). Anthony: "audit log shows onboarding failed
               but no email or name attached". The row said only "invalid, used or
               expired": Alysia Stephenson Sterling reopened her already-used invite eight
               times and the log could not say it was her. The token is looked up again
               WITHOUT the validity filters, so the row names the account, its agency and
               the exact reason - and the person is told what to do instead. */
            $any = DB::table('password_resets')
                ->where(function ($q) use ($data, $hashed) {
                    $q->where('token', $data['token'])->orWhere('token', $hashed);
                })
                ->orderByDesc('id')->first();
            $who = $any && $any->user_id ? DB::table('users')->where('id', $any->user_id)->first(['id', 'first_name', 'last_name', 'email', 'status']) : null;
            if (! $who && $any && $any->email) {
                $who = DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $any->email)])
                    ->orderBy('id')->first(['id', 'first_name', 'last_name', 'email', 'status']);
            }
            $name = $who ? trim(($who->first_name ?? '') . ' ' . ($who->last_name ?? '')) : '';
            $tz = 'America/Toronto';
            try { $tz = $who ? (\App\Support\AgencyTime::tz(\App\Support\AuditScope::ownAgency((int) $who->id)) ?: $tz) : $tz; } catch (Throwable $e) {}
            $at = fn ($t) => $t ? \Illuminate\Support\Carbon::parse($t, 'UTC')->timezone($tz)->format('M j, g:i A') : null;
            $newer = $any ? DB::table('password_resets')->where('id', '>', $any->id)
                ->where(function ($q) use ($any) {
                    $any->user_id ? $q->where('user_id', $any->user_id) : $q->where('email', $any->email);
                })->orderByDesc('id')->first(['id', 'created_at']) : null;

            if (! $any) {
                $reason = 'link_not_recognised';
                $why = 'the link is not one we issued (it may have been cut short when copied)';
                $tell = 'This link is not valid. Please open the invite email again, or ask for a new invite.';
            } elseif ($any->used_at) {
                $reason = 'invite_already_used';
                $why = 'their invite was already used to set a password on ' . $at($any->used_at);
                $tell = 'This invite has already been used. Sign in with your email and the password you chose'
                    . ' - or use "Forgot password" if you do not remember it.';
            } elseif ($newer) {
                $reason = 'invite_replaced_by_newer';
                $why = 'a newer invite was sent on ' . $at($newer->created_at) . ', which replaced this one';
                $tell = 'A newer invite has been sent to you. Please use the link in the most recent email.';
            } else {
                $reason = 'invite_expired';
                $why = 'their invite expired on ' . $at($any->expires_at);
                $tell = 'This invite has expired. Ask your agency for a new one.';
            }
            $label = $name !== '' ? $name : (string) ($any->email ?? 'Someone');
            $this->audit($request, null, 'onboarding_failed', $who ? 'user' : null, $who ? (int) $who->id : null, array_filter([
                'reason' => $reason,
                'name' => $name !== '' ? $name : null,
                'email' => $who->email ?? ($any->email ?? null),
                'account_status' => $who->status ?? null,
                'token_id' => $any->id ?? null,
                'invite_sent' => $any ? $at($any->created_at) : null,
                'summary' => $label . ' could not start onboarding: ' . $why . '.',
            ], fn ($v) => $v !== null), $who ? \App\Support\AuditScope::ownAgency((int) $who->id) : null);

            return response()->json(['message' => $tell, 'code' => $reason], 422);
        }

        $startedFor = ($record->user_id ?? null) ? (int) $record->user_id : null;
        $this->audit($request, $startedFor, 'onboarding_started', 'user', $startedFor, [
            'email' => $record->email,
            'token_id' => $record->id,
        ]);

        // Prefer the exact account the token was minted for (emails can be shared
        // across accounts now); fall back to email for older tokens.
        $user = ($record->user_id ?? null)
            ? User::find((int) $record->user_id)
            : User::where('email', $record->email)->first();
        if (! $user) {
            $this->audit($request, null, 'onboarding_failed', null, null, [
                'email' => $record->email,
                'reason' => 'account_not_found_for_link',
                'summary' => $record->email . ' could not start onboarding: the account this invite was for no longer exists.',
            ]);

            return response()->json(['message' => 'Account not found for this link.'], 422);
        }
        /* A SWITCHED-OFF ACCOUNT STAYS OFF (2026-11-05 leak sweep). This set status = 'active', so an
           invite link sent before an admin suspended or deactivated someone switched them back on -
           and a parent reaches their family through the guardians table, not their roles. Bringing
           somebody back is an admin's call (Resend welcome moves them to 'invited' first). */
        if (in_array((string) $user->status, \App\Support\Audience::OFF_STATUSES, true)) {
            $this->audit($request, (int) $user->id, 'onboarding_failed', 'user', (int) $user->id, [
                'email' => $record->email,
                'reason' => 'account_switched_off',
                'summary' => $record->email . ' used an invite link, but the account is ' . $user->status . ', so it was refused.',
            ]);

            return response()->json(['message' => 'This account has been switched off. Please contact your centre.'], 422);
        }

        try {
            \App\Services\PasswordPolicy::assertNotRecentlyUsed($user->id, $data['password']);
        } catch (Throwable $e) {
            $this->audit($request, (int) $user->id, 'onboarding_failed', 'user', (int) $user->id, [
                'email' => $record->email,
                'reason' => 'password_recently_used',
                'summary' => 'Chose a password they have used before, so it was refused; they can pick another.',
            ]);

            throw $e;
        }

        $newHash = Hash::make($data['password']);

        DB::transaction(function () use ($user, $newHash, $record): void {
            DB::table('users')->where('id', $user->id)->update([
                'password'   => $newHash,
                'status'     => 'active',
                'must_change_password' => false,
                'updated_at' => now(),
            ]);
            DB::table('password_resets')->where('id', $record->id)->update(['used_at' => now()]);
            // Invalidate any other outstanding invite/reset tokens for THIS account
            // (by user id when we have it, so a shared email's other accounts keep theirs).
            DB::table('password_resets')
                ->when($record->user_id ?? null, fn ($q) => $q->where('user_id', $record->user_id), fn ($q) => $q->where('email', $record->email))
                ->whereNull('used_at')->update(['used_at' => now()]);
        });
        \App\Services\PasswordPolicy::record($user->id, $newHash);

        // Setting a password from the invite link IS accepting the invite.
        \App\Support\AccountStatus::markClaimed((int) $user->id);
        \App\Support\SignInAlert::remember((int) $user->id, $request);
        if (! \App\Support\BrandLock::allows($request, (int) $user->id, 'set-password')) {
            $this->audit($request, $user->id, 'password_set_via_invite', 'user', $user->id, [
                'summary' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) . ' (' . $user->email . ') set their password from their invite link. They were not signed in here because the account belongs to another app.',
                'email' => $user->email, 'signed_in' => false]);
            return response()->json(['password_set' => true,
                'message' => 'Your password is set. Open your childcare app to sign in.'], 200);
        }
        // Password set, but a sign-in lock keeps them out: say so instead of signing them in (2026-11-10).
        if ($locked = \App\Support\SignInLocks::refusal((int) $user->id, $request, 'set-password')) {
            return response()->json(['password_set' => true, 'access_locked' => true,
                'message' => 'Your password is set. ' . $locked->getData(true)['message']], 200);
        }
        $tokenObj = $user->createToken('set-password', ['*'], now()->addDays(30));
        DB::table('users')->where('id', $user->id)->update([
            'last_login_at' => now(), 'last_login_ip' => $request->ip(), 'updated_at' => now(),
        ]);
        $this->audit($request, $user->id, 'password_set_via_invite', 'user', $user->id, [
            'summary' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) . ' (' . $user->email . ') set their password from their invite link and was signed in.',
            'email' => $user->email, 'signed_in' => true]);

        return response()->json([
            'token'      => $tokenObj->plainTextToken,
            'expires_at' => $tokenObj->accessToken->expires_at?->toIso8601String(),
            'user'       => $this->formatUser($user),
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        return response()->json([
            'message' => 'Self-registration is not enabled. Your childcare centre will invite you.',
        ], 403);
    }

    /**
     * Update users.profile_extras.device_type / device_detail from the device that
     * is actually signing in. Mirrors the client detectDevice(): native platform
     * (ios/android) wins; otherwise sniff the User-Agent. Keeps the "which device
     * families use" analytics current instead of frozen at onboarding.
     */
    private function refreshDeviceType(User $user, string $platform, string $ua): void
    {
        $platform = strtolower(trim($platform));
        $isIpad = (bool) preg_match('/iPad/i', $ua)
            || (preg_match('/Macintosh/i', $ua) && (int) ($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? 0));
        if ($platform === 'ios') {
            $type = $isIpad ? 'Apple iPad' : 'Apple iPhone';
            $native = 'KiddieTrac iOS app · ';
        } elseif ($platform === 'android') {
            $type = 'Android';
            $native = 'KiddieTrac Android app · ';
        } else { // web / unknown → sniff the UA
            $native = '';
            if (preg_match('/iPhone/i', $ua))            $type = 'Apple iPhone';
            elseif (preg_match('/iPad/i', $ua))          $type = 'Apple iPad';
            elseif (preg_match('/Android/i', $ua))       $type = 'Android';
            elseif (preg_match('/Windows|Macintosh|Linux|CrOS/i', $ua)) $type = 'Desktop / laptop';
            else                                          $type = 'Other';
        }

        try {
            $extras = is_string($user->profile_extras ?? null)
                ? (json_decode($user->profile_extras, true) ?: [])
                : (is_array($user->profile_extras ?? null) ? $user->profile_extras : []);
            $extras['device_type'] = $type;
            $extras['device_detail'] = mb_substr($native . $ua, 0, 160);
            DB::table('users')->where('id', $user->id)->update(['profile_extras' => json_encode($extras)]);
        } catch (\Throwable $e) { /* analytics only — never block login */ }
    }

    /* PUBLIC so the passkey sign-in path returns the SAME user shape from the SAME
       method. Duplicating it there would let the two responses drift, and a client
       would then behave differently depending on which door somebody came in by. */
    public function formatUser(User $user): array
    {
        // A reseller's agency_admin grants follow its agencies, every time it is asked who it is.
        try { if (\App\Support\ResellerAccess::isReseller((int) $user->id)) { \App\Support\ResellerAccess::sync((int) $user->id); } } catch (\Throwable $e) {}
        $assignments = DB::table('role_assignments')
            ->where('user_id', $user->id)
            ->where('active', true)
            ->get();

        $roles = $assignments->pluck('role')->unique()->values()->all();
        $centreId = $assignments->whereNotNull('centre_id')->first()?->centre_id;
        $agencyId = $assignments->whereNotNull('agency_id')->first()?->agency_id;

        $centre = $centreId
            ? DB::table('centres')->where('id', $centreId)->select('id', 'name')->first()
            : null;

        // Provider identity: in this system a home-daycare "provider" IS a centre,
        // linked to the person by a matching email. Surface a flag + the current
        // bio so the onboarding wizard can require a full bio from providers.
        /* EDUCATORS ONLY (2026-10-10, Anthony: "why are bio's a requirement for
           admin/director/home visitors - pls remove this requirement as I am now getting
           prompted"). A matching centre email alone made an admin, director or home visitor
           a "provider" — and so asked for a bio. The bio (card, reminders, onboarding) is for
           an educator who runs the home; anyone holding a role above or beside that is not
           asked. */
        $bioApplies = in_array('educator', $roles, true)
            && ! array_intersect($roles, ['agency_admin', 'centre_director', 'platform_admin', 'home_visitor', 'auditor', 'sales_rep', 'reseller_admin']);
        $providerCentre = ($user->email && $bioApplies)
            ? DB::table('centres')
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $user->email))])
                ->whereNull('deleted_at')
                ->select('id', 'provider_bio', 'agency_id')
                ->first()
            : null;

        // The agency's timezone. Every time shown in the app should be the
        // agency's local time, not the device's — a parent travelling, or a
        // phone left on another zone, must not see a different day.
        // Guardians hold no agency role, so reach it through their family's centre.
        $tzAgencyId = $agencyId ?: DB::table('guardians as g')
            ->join('families as f', 'f.id', '=', 'g.family_id')
            ->join('centres as c', 'c.id', '=', 'f.centre_id')
            ->where('g.user_id', $user->id)
            ->value('c.agency_id');
        $agencyTz = $tzAgencyId
            ? DB::table('agencies')->where('id', $tzAgencyId)->value('timezone')
            : null;

        /* WHICH SCREENS THIS AGENCY HAS SWITCHED OFF (2026-09-17).
           Feature flags were enforced nowhere — not by a route, not by the menu — so an
           agency admin could turn "Sales CRM" off and watch nothing happen. The shell
           now hides the nav items a switched-off feature owns, and it reads the list
           from the catalog rather than keeping a second copy of the mapping in JS.
           Empty for all but the agencies that have actually switched something off. */
        /* THE ACTIVE AGENCY, not the first one on the user's role list. A platform admin
           holds a role at iLearn and works inside whichever agency they switched into;
           reading their flags from the role row would have shown them iLearn's menu
           while they were standing in Test Agency. Same rule as every other scoped read
           — honour X-Active-Agency-Id, but only for somebody entitled to use it. */
        // One rule, shared with GET /badges plan_v (App\Support\PlanStamp, 2026-11-26).
        $featureAgencyId = \App\Support\PlanStamp::applyHeader((int) $user->id, ($tzAgencyId ?: $agencyId) ? (int) ($tzAgencyId ?: $agencyId) : null);
        // A custom role in the agency in view (null for built-in roles: nothing changes for them).
        $customRole = rescue(fn () => \App\Support\CustomRoles::context((int) $user->id, $featureAgencyId ? (int) $featureAgencyId : null), null, false);

        /* WAITING FOR THE AGENCY (2026-10-21). A parent account made so a form could be sent
           to someone not on the system yet ("Created a not-yet-invited account ... so forms
           could be sent") holds the guardian role but belongs to no family. Signed in, it was
           shown the whole parent app — Home, Billing, the family directory — every screen
           of which asked for a family it does not have and was refused (Alysia, 2026-10-21:
           "Couldn't load directory (not allowed)"). Anthony: "until a family is created and
           assigned we need to limit their access and put something on the screen indicating
           that the approval process is still pending with the agency". The app reads this
           flag and offers only the forms and documents sent to them, their own account, and
           a screen saying who to contact. Clears itself the moment the agency links them. */
        $familyPending = in_array('guardian', $roles, true)
            && ! array_intersect($roles, ['platform_admin', 'agency_admin', 'centre_director', 'educator', 'home_visitor', 'auditor', 'sales_rep', 'reseller_admin'])
            && ! DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
                ->where('g.user_id', $user->id)->whereNull('f.deleted_at')->exists();
        $pendingAgency = null;
        if ($familyPending && $agencyId) {
            $pa = DB::table('agencies')->where('id', $agencyId)
                ->first(['name', 'contact_email', 'contact_phone', 'brand_support_email']);
            if ($pa) {
                $pendingAgency = ['name' => $pa->name,
                    'email' => $pa->brand_support_email ?: $pa->contact_email,
                    'phone' => $pa->contact_phone];
            }
        }

        return [
            /* A website demo person (App\Support\PublicDemo, 2026-10-31): the client shows them no set-up nudges - no
               fingerprint/PIN, passkey, 2FA, notification-permission, install or update prompts. They can't use any of them. */
            'is_public_demo' => \App\Support\PublicDemo::isUser((int) $user->id),
            'family_pending' => $familyPending,
            // The reseller this person manages (2026-10-21), for the reseller panel.
            'reseller' => in_array('reseller_admin', $roles, true)
                ? DB::table('role_assignments as ra')->join('resellers as r', 'r.id', '=', 'ra.reseller_id')
                    ->where('ra.user_id', $user->id)->where('ra.role', 'reseller_admin')->where('ra.active', true)
                    ->first(['r.id', 'r.name', 'r.slug'])
                : null,
            'pending_agency' => $pendingAgency,
            /* Pick-up login (App\Support\PickupLogin): the parent view minus billing. The
               server refuses billing for them regardless; this lets the app hide the menu. */
            'billing_hidden' => \App\Support\PickupLogin::isPickupOnly((int) $user->id),
            'id' => $user->id,
            'email' => $user->email,
            'username' => $user->username ?? null,
            'agency_timezone' => $agencyTz ?: 'America/Toronto',
            // No licence to operate (2026-10-25): the shell shows only the renewal screen.
            'licence_lapsed' => rescue(fn () => ! in_array('platform_admin', $roles ?? [], true) && \App\Support\Licences::lapsed($featureAgencyId ? (int) $featureAgencyId : null), false, false),
            // The plan's name for the sidebar foot (2026-10-25), e.g. "Growth plan".
            'licence_label' => rescue(fn () => \App\Support\Licences::planLabel($featureAgencyId ? (int) $featureAgencyId : null), null, false),
            // The AI Bundle (2026-10-28): screens show their "✨ AI" help only when this is true (kt-ai-assist.js).
            'ai_bundle' => rescue(fn () => \App\Support\AiBundle::on($featureAgencyId ? (int) $featureAgencyId : null), false, false),
            // The AI Bundle LICENCE alone (2026-11-26): Play Spark's saved ideas, pictures, "We did it", library and report.
            // ai_bundle above is licence AND AI allowed - only that one may offer "Spark an idea" or a scan.
            // Only for a role that has Play Spark (2026-11-30, Anthony): its staff, or a parent's Play at home. Never a home visitor's.
            'play_spark' => (in_array('guardian', $roles ?? [], true) || (bool) array_intersect($roles ?? [], \App\Http\Controllers\Api\FeatureFlagController::PLAY_SPARK_STAFF))
                && rescue(fn () => \App\Support\AiBundle::licensed($featureAgencyId ? (int) $featureAgencyId : null), false, false),
            'hidden_screens' => array_values(array_unique(array_merge(\App\Http\Controllers\Api\FeatureFlagController::hiddenHashesFor(
                $featureAgencyId ? (int) $featureAgencyId : null,
                in_array('platform_admin', $roles ?? [], true),
                $roles ?? []
            ), \App\Support\CustomRoles::hiddenScreens($customRole)))),
            /* A CUSTOM ROLE (2026-11-28): its name(s) and the permissions it turns off. Absent for built-in roles, whose
               payload is unchanged. The screens it hides are in hidden_screens above, so the menu, tiles, search and
               route guard follow it; the API refuses the same (EnforceCustomRole). */
            ...($customRole !== null ? ['custom_role' => ['roles' => $customRole['roles'], 'refused' => $customRole['refused'],
                'hidden_screens' => \App\Support\CustomRoles::hiddenScreens($customRole)]] : []),
            /* The fingerprint the plan fields above were computed from (App\Support\PlanStamp, 2026-11-26). GET /badges
               carries the current one; when they differ the open tab asks /auth/me again and adopts the new plan. */
            'plan_v' => rescue(fn () => \App\Support\PlanStamp::forAgency($featureAgencyId ? (int) $featureAgencyId : null, $roles ?? [], (int) $user->id), null, false),
            // An agency admin's features the plan leaves out, drawn greyed with "Upgrade" (App\Support\PlanUpsell, 2026-11-26).
            'locked_screens' => (object) rescue(fn () => \App\Support\PlanUpsell::lockedFor($featureAgencyId ? (int) $featureAgencyId : null, $roles ?? []), [], false),
            // Shown once when the app opens: the centre is closed today, or will be
            // shortly. Omitted entirely when there is nothing to say, so the client can
            // test for the key rather than unpacking an empty object.
            'closure_notice' => \App\Support\Closures::noticeForUser((int) $user->id),
            // Which agency a platform admin lands in by default. Without this the
            // switcher fell back to agencies[0] — alphabetically the LIVE agency —
            // so a super admin opened the app inside real families' data.
            // DEFAULT_ADMIN_AGENCY_ID in .env; empty = first agency, as before.
            'default_agency_id' => env('DEFAULT_ADMIN_AGENCY_ID') ? (int) env('DEFAULT_ADMIN_AGENCY_ID') : null,
            // WHERE THE PORTAL WILL OPEN (2026-10-21). The splash, the brand cache and the
            // agency switcher all read this one answer, so the first frame already wears the
            // brand of the agency that opens (a super admin's default agency, a Reseller's
            // first agency) instead of the account's own agency_id and then swapping.
            ...$this->landing($user, $roles, $agencyId),
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'sex' => $user->sex ?? null,
            // Their own date of birth: the onboarding wizard pre-fills it (required for educators).
            'date_of_birth' => $user->date_of_birth ? substr((string) $user->date_of_birth, 0, 10) : null,
            /* THEIR OWN PROVIDER'S ADDRESS (2026-10-09). A home-childcare provider's address
               is on the provider record (often synced from iLearn) and nowhere on their own
               profile, so onboarding asked them to type it again and Lorraine Cooper finished
               with it blank. Offered to the wizard as a starting point only when the provider
               record is THEIRS (same email, or they are its named owner) — staff working at
               someone else's home are never given that person's address. */
            'provider_address' => (function () use ($user) {
                try {
                    $mine = trim(mb_strtolower((string) $user->email));
                    $name = trim(mb_strtolower(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')));
                    $c = DB::table('role_assignments as ra')->join('centres as c', 'c.id', '=', 'ra.centre_id')
                        ->where('ra.user_id', $user->id)->where('ra.active', 1)->whereNull('c.deleted_at')->whereNotNull('c.address_line1')
                        ->get(['c.address_line1', 'c.address_line2', 'c.city', 'c.province', 'c.postal_code', 'c.email', 'c.supervisor_first_name', 'c.supervisor_last_name'])
                        ->first(fn ($c) => ($c->email && trim(mb_strtolower($c->email)) === $mine)
                            || ($name !== '' && trim(mb_strtolower(($c->supervisor_first_name ?? '') . ' ' . ($c->supervisor_last_name ?? ''))) === $name));
                    if (! $c) { return null; }
                    $pv = ['Ontario' => 'ON', 'Quebec' => 'QC', 'British Columbia' => 'BC', 'Alberta' => 'AB', 'Manitoba' => 'MB', 'Saskatchewan' => 'SK', 'Nova Scotia' => 'NS', 'New Brunswick' => 'NB'];
                    return ['address_line1' => $c->address_line1, 'address_line2' => $c->address_line2, 'city' => $c->city,
                        'province' => $pv[$c->province] ?? $c->province, 'postal_code' => $c->postal_code];
                } catch (\Throwable $e) { return null; }
            })(),
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
            'preferred_name' => $user->preferred_name ?? null,
            'phone' => $user->phone ?? null,
            'locale' => $user->locale ?? 'en-CA',
            'timezone' => $user->timezone ?? 'America/Toronto',
            'photo_url' => $user->photo_url ?? null,
            'status' => $user->status ?? 'active',
            'roles' => $roles,
            'primary_role' => $this->pickPrimaryRole($roles),
            'centre_id' => $centreId,
            'agency_id' => $agencyId,
            'centre' => $centre,
            // v22p3.5: onboarding state surfaced so the frontend wizard knows
            // whether to auto-trigger on this user's next dashboard load.
            'onboarded_at' => $user->onboarded_at ?? null,
            // A restored family re-confirms everything (rrc1201): which photos are still owed - the wizard blanks them.
            'reconfirm' => \App\Support\RestoreReconfirm::pending((int) $user->id),
            // Provider (home-daycare) identity — drives the mandatory bio step.
            'is_provider' => (bool) $providerCentre,
            'provider_centre_id' => $providerCentre->id ?? null,
            'provider_bio' => $providerCentre->provider_bio ?? null,
            /* Show the "write your bio" card (2026-10-09): a provider whose bio is missing or
               short, in an agency that has not switched the card off. */
            'bio_nudge' => (function () use ($providerCentre) {
                if (! $providerCentre || ! $providerCentre->agency_id) return false;
                try {
                    $bs = \App\Support\BioReminders::read((int) $providerCentre->agency_id);
                    return ! empty($bs['enabled']) && ! empty($bs['banner'])
                        && mb_strlen(trim((string) $providerCentre->provider_bio)) < max(40, (int) $bs['min_chars']);
                } catch (\Throwable $e) { return false; }
            })(),
            'profile_extras' => is_string($user->profile_extras ?? null)
                ? json_decode($user->profile_extras, true)
                : ($user->profile_extras ?? null),
        ];
    }

    /**
     * PATCH /auth/me/provider-bio
     * Lets a home-daycare provider write/edit their own bio after onboarding
     * (onboarding only fires once, so already-onboarded providers need this).
     * Saves to their matched centre (centres.provider_bio).
     */
    public function updateProviderBio(Request $request): JsonResponse
    {
        $data = $request->validate(['provider_bio' => ['required', 'string', 'max:4000']]);
        $user = $request->user();
        $centre = $user->email
            ? DB::table('centres')
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $user->email))])
                ->whereNull('deleted_at')
                ->first(['id'])
            : null;
        if (! $centre) {
            return response()->json(['message' => 'Only providers can set a provider bio.'], 403);
        }
        $bio = trim($data['provider_bio']);
        if (mb_strlen($bio) < 40) {
            return response()->json([
                'message' => 'Please write at least a sentence or two (40+ characters) so families get to know you.',
                'errors' => ['provider_bio' => ['Your bio is a little short.']],
            ], 422);
        }
        DB::table('centres')->where('id', $centre->id)->update(['provider_bio' => $bio, 'updated_at' => now()]);

        return response()->json(['ok' => true, 'provider_bio' => $bio]);
    }

    /**
     * PATCH /auth/me/onboarding
     * Single-shot wizard submission: profile + address + role-specific extras.
     * Marks the user as onboarded so the wizard does not re-trigger.
     * v22p3.5.
     */
    public function updateOnboarding(Request $request): JsonResponse
    {
        $data = $request->validate([
            // Standard profile fields (also editable via /auth/me)
            'first_name'      => ['nullable', 'string', 'max:80'],
            'last_name'       => ['nullable', 'string', 'max:80'],
            'sex'             => ['nullable', 'string', 'max:16'],
            'preferred_name'  => ['nullable', 'string', 'max:80'],
            'phone'           => ['nullable', 'string', 'max:40'],
            'direct_phone'    => ['nullable', 'string', 'max:40'],
            'home_phone'      => ['nullable', 'string', 'max:40'],
            'date_of_birth'   => ['nullable', 'date', 'before:today', 'after:1900-01-01'],
            'locale'          => ['nullable', 'string', 'max:10'],
            'timezone'        => ['nullable', 'string', 'max:60'],

            // Address (lands in profile_extras to avoid altering users table)
            'address_line1'   => ['nullable', 'string', 'max:200'],
            'address_line2'   => ['nullable', 'string', 'max:200'],
            'city'            => ['nullable', 'string', 'max:80'],
            'province'        => ['nullable', 'string', 'max:40'],
            'postal_code'     => ['nullable', 'string', 'max:12'],
            'country'         => ['nullable', 'in:CA,US'],

            // Demographics + device (analytics; stored in profile_extras). Race /
            // ethnicity is OPTIONAL and self-reported. Device is auto-detected by the
            // client (Android / iOS / iPadOS / Desktop) with a UA detail string.
            'ethnicity'       => ['nullable', 'string', 'max:80'],
            'device_type'     => ['nullable', 'string', 'max:40'],
            'device_detail'   => ['nullable', 'string', 'max:160'],

            // Common emergency contact
            'emergency_contact_name'     => ['nullable', 'string', 'max:120'],
            'emergency_contact_phone'    => ['nullable', 'string', 'max:40'],
            'emergency_contact_email'    => ['nullable', 'email', 'max:160'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:80'],

            // Role-specific extras — captured as a generic object so we don't
            // grow the users table for every new field a role needs.
            'role_extras'     => ['nullable', 'array'],

            // Provider bio — home-daycare providers describe themselves for parents.
            // Saved to their centre (centres.provider_bio), required for providers.
            'provider_bio'    => ['nullable', 'string', 'max:4000'],

            // Additional emergency contacts (optional): [{name, phone, email, relation}, ...]
            'extra_contacts'            => ['nullable', 'array'],
            'extra_contacts.*.name'     => ['nullable', 'string', 'max:120'],
            'extra_contacts.*.phone'    => ['nullable', 'string', 'max:40'],
            'extra_contacts.*.email'    => ['nullable', 'email', 'max:160'],
            'extra_contacts.*.relation' => ['nullable', 'string', 'max:80'],

            // Optional username — lets one person hold several accounts under one
            // email and sign in to the right one. Letters/numbers/._- only.
            'username'        => ['nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],

            // How far through the wizard they got. Onboarding is saved after every
            // step now (complete=false), so an interrupted run resumes at this step
            // instead of starting over with everything typed so far thrown away.
            'onboarding_step' => ['nullable', 'integer', 'min:0', 'max:30'],

            /* ASKED AS THEY JOIN (2026-09-18).

               Text alerts are consent-gated per person and the only place to say yes was a
               toggle inside Settings, which a parent never opens: iLearn reached 52 people
               with 1 opted in, so an agency-wide broadcast reached one person. Asking here
               is what stops the problem growing - every new family answers on the way in.

               Nullable on purpose. An absent key means "this client did not ask", which
               must leave the column alone; only an explicit true or false is an answer. */
            'sms_opt_in'      => ['nullable', 'boolean'],

            // Mark as done (default true)
            'complete'        => ['nullable', 'boolean'],
        ]);

        $user = $request->user();

        // A person cannot be their OWN emergency contact — that defeats the point.
        // The email is the reliable identity signal; the client also checks name/phone.
        if (! empty($data['emergency_contact_email'])
            && mb_strtolower(trim($data['emergency_contact_email'])) === mb_strtolower(trim((string) $user->email))) {
            return response()->json([
                'message' => 'Your emergency contact can’t be yourself — please give someone else who can be reached in an emergency.',
                'errors' => ['emergency_contact_email' => ['Enter a different person’s email.']],
            ], 422);
        }

        // Username uniqueness (case-insensitive), ignoring this user's own row.
        if (! empty($data['username'])) {
            $taken = DB::table('users')
                ->whereRaw('LOWER(username) = ?', [mb_strtolower(trim($data['username']))])
                ->where('id', '!=', $user->id)
                ->whereNull('deleted_at')
                ->exists();
            if ($taken) {
                return response()->json([
                    'message' => 'That username is already taken.',
                    'errors' => ['username' => ['That username is already taken — try another.']],
                ], 422);
            }
        }
        $existingExtras = is_string($user->profile_extras ?? null)
            ? (json_decode($user->profile_extras, true) ?: [])
            : (is_array($user->profile_extras ?? null) ? $user->profile_extras : []);

        $extras = array_replace($existingExtras, array_filter([
            'direct_phone'            => $data['direct_phone']    ?? null,
            'home_phone'              => $data['home_phone']      ?? null,
            'address_line1'           => $data['address_line1']   ?? null,
            'address_line2'           => $data['address_line2']   ?? null,
            'city'                    => $data['city']            ?? null,
            'province'                => $data['province']        ?? null,
            'postal_code'             => $data['postal_code']     ?? null,
            'country'                 => $data['country']         ?? null,
            'ethnicity'               => $data['ethnicity']       ?? null,
            'device_type'             => $data['device_type']     ?? null,
            'device_detail'           => $data['device_detail']   ?? null,
            'emergency_contact_name'     => $data['emergency_contact_name']     ?? null,
            'emergency_contact_phone'    => $data['emergency_contact_phone']    ?? null,
            'emergency_contact_email'    => $data['emergency_contact_email']    ?? null,
            'emergency_contact_relation' => $data['emergency_contact_relation'] ?? null,
            'extra_contacts'          => !empty($data['extra_contacts'])
                ? array_values(array_filter($data['extra_contacts'], fn ($c) => !empty($c['name']) || !empty($c['phone']) || !empty($c['email'])))
                : null,
            'role_extras'             => $data['role_extras']     ?? null,
            'onboarding_step'         => $data['onboarding_step'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''));

        $userUpdate = array_filter([
            'first_name'     => $data['first_name']     ?? null,
            'last_name'      => $data['last_name']      ?? null,
            'sex'            => $data['sex']            ?? null,
            'preferred_name' => $data['preferred_name'] ?? null,
            'phone'          => $data['phone']          ?? null,
            'locale'         => $data['locale']         ?? null,
            'timezone'       => $data['timezone']       ?? null,
            'date_of_birth'  => ! empty($data['date_of_birth']) ? substr((string) $data['date_of_birth'], 0, 10) : null,
        ], fn ($v) => $v !== null && $v !== '');

        if (! empty($data['username'])) {
            $userUpdate['username'] = trim($data['username']);
        }

        $smsReceipt = false;
        /* The consent record, not just the flag. What they were shown is stored with it,
           so the agency can say WHAT was agreed to and not merely that a box was ticked -
           which is the difference between evidence and an assertion if a carrier ever
           asks. A no is recorded too, so "never asked" and "said no" stay distinguishable
           in the coverage view. */
        /* ALREADY YES IS NOT A NEW YES (2026-09-28).

           The wizard autosaves on every step change (saveProgress in
           screen-onboarding.js), and every save carries the ticked box. Each one used to
           rewrite the consent timestamp and send the confirmation text AND email again:
           Mike Saganek got four of each in eight minutes on 26 Sep. Only a change from
           not-opted-in to opted-in is a decision worth recording and confirming. */
        $alreadyOptedIn = (int) DB::table('users')->where('id', $user->id)->value('sms_opt_in') === 1;
        if (array_key_exists('sms_opt_in', $data) && $data['sms_opt_in'] !== null && ! ($data['sms_opt_in'] && $alreadyOptedIn)) {
            if ($data['sms_opt_in']) {
                $userUpdate['sms_opt_in'] = 1;
                $userUpdate['sms_opt_in_at'] = now();
                $userUpdate['sms_opt_out_at'] = null;
                $userUpdate['sms_consent_source'] = 'onboarding';
                $userUpdate['sms_consent_text'] = \App\Http\Controllers\Api\SmsConsentController::CONSENT_VERSION
                    . ' :: ' . \App\Http\Controllers\Api\SmsConsentController::CONSENT_TEXT;
                /* Receipt sent after the row is written, further down - see the note by
                   the update() call. An unticked box sends nothing, because it is not an
                   answer and a "you said no" email would be the first they had heard of
                   a decision they never made. */
                $smsReceipt = true;
            } else {
                /* AN UNTICKED BOX IS NOT A REFUSAL.

                   The first version of this wrote sms_opt_out_at on a false, which would
                   have filed everyone who simply did not notice the checkbox as having
                   DECLINED - and declined people are deliberately excluded from the
                   "ask everyone" email, so one unnoticed checkbox would have silenced
                   them permanently with nobody able to tell why.

                   Leaving consent unset keeps them in "never asked", which is the truth:
                   they were shown the question and did not say yes. A real no still
                   exists and is recorded - the "No thanks" button on the emailed page, a
                   director recording one, or a STOP reply - those set the timestamp. */
                $userUpdate['sms_opt_in'] = 0;
            }
        }
        $wasOnboarded = ! empty($user->onboarded_at);
        $isCompleting = ($data['complete'] ?? true) === true;
        /* A RESTORED FAMILY RE-CONFIRMS (rrc1201, 2026-12-01, Anthony: "update their account details including adding
           parent and child photo (no exceptions)"). The photos on file at the restore do not count: the wizard cannot
           finish until the parent's own photo and every enrolled child's photo are new (App\Support\RestoreReconfirm). */
        $reconfirm = \App\Support\RestoreReconfirm::pending((int) $user->id);
        if ($isCompleting && $reconfirm && ($reconfirm['parent_photo'] || $reconfirm['children'])) {
            $owed = [];
            if ($reconfirm['parent_photo']) $owed[] = 'a current photo of you';
            if ($reconfirm['children']) {
                $names = DB::table('children')->whereIn('id', $reconfirm['children'])->orderBy('first_name')
                    ->get(['first_name', 'preferred_name'])->map(fn ($c) => trim((string) ($c->preferred_name ?: $c->first_name)))->filter()->all();
                $owed[] = 'a current photo of ' . ($names ? implode(', ', $names) : 'each child');
            }
            return response()->json([
                'message' => 'Your account was restored, so please add ' . implode(' and ', $owed) . ' before finishing.',
                'errors' => ['photo' => ['A new photo is required.']],
                'reconfirm' => $reconfirm,
            ], 422);
        }

        /* AN EDUCATOR CANNOT FINISH WITHOUT THESE (2026-10-09: "DOB and address info
           needs to be mandatory for educators being onboarded including emergency
           contact"). Checked on the FINISH only — the wizard autosaves each step with
           complete=false, and a half-done run must still save. Read from what is already
           on file merged with this request, so a value given on an earlier step counts. */
        if ($isCompleting && DB::table('role_assignments')->where('user_id', $user->id)
                ->where('role', 'educator')->where('active', 1)->exists()) {
            $have = $extras + ['date_of_birth' => $userUpdate['date_of_birth'] ?? $user->date_of_birth];
            $need = [
                'date_of_birth' => 'Date of birth',
                'address_line1' => 'Street address',
                'city' => 'City',
                'province' => 'Province',
                'postal_code' => 'Postal code',
                'emergency_contact_name' => 'Emergency contact name',
                'emergency_contact_relation' => 'Emergency contact relationship',
                'emergency_contact_phone' => 'Emergency contact phone',
            ];
            $missing = [];
            foreach ($need as $k => $label) {
                if (trim((string) ($have[$k] ?? '')) === '') { $missing[$k] = [$label . ' is required.']; }
            }
            if ($missing) {
                return response()->json([
                    'message' => 'Please complete: ' . implode(', ', array_map(fn ($k) => $need[$k], array_keys($missing))) . '.',
                    'errors' => $missing,
                ], 422);
            }
        }
        // Done — drop the resume point, so that if an admin later reopens
        // onboarding the wizard starts at the beginning rather than dropping the
        // user on the final step of the run they are being asked to redo.
        if ($isCompleting) { unset($extras['onboarding_step']); }
        $userUpdate['profile_extras'] = json_encode($extras);
        $userUpdate['updated_at']     = now();
        if ($isCompleting) {
            $userUpdate['onboarded_at'] = now();
            if ($reconfirm) {   // everything re-confirmed (rrc1201)
                $userUpdate['reconfirm_required_at'] = null;
                $userUpdate['reconfirm_family_id'] = null;
                $userUpdate['reconfirm_photos'] = null;
            }

            /* ANY FORM SIGNED BEFORE THIS ACCOUNT EXISTED NOW GETS FILED.
 
               A signed form is filed onto the signer's record at signature time, and
               that filing is best-effort so it can never fail the submission itself. The
               cost is that a form signed while the account was still half-made - invited,
               unmatched, created moments later by a different route - can end up complete
               in Forms Manager and absent from the family's Documents, with nothing
               anywhere saying so.
 
               Finishing onboarding is the moment that gap is closable for this person, so
               it is closed here rather than waiting for the nightly pass. Cheap when there
               is nothing to do: one indexed lookup that returns no rows, and no writes. */
            try {
                $filed = \App\Support\SignedFormFiler::syncForUser((int) $user->id);
                if ($filed > 0) {
                    \Illuminate\Support\Facades\Log::info('onboarding: filed signed forms that had no document', [
                        'user_id' => (int) $user->id, 'filed' => $filed,
                    ]);
                }
            } catch (\Throwable $e) {
                /* Never worth failing onboarding over - the nightly pass will catch it. */
                \Illuminate\Support\Facades\Log::warning('onboarding: form document sync failed', [
                    'user_id' => (int) $user->id, 'err' => $e->getMessage(),
                ]);
            }

            /* And make the account active. Setting onboarded_at alone left status at
               'invited', and the mail gate blocks every routine email to an invited
               account — so people who had finished onboarding and were working daily
               silently received no email for days. Only ever a promotion: a suspended
               or deactivated account must not be revived by finishing a form. */
            if (in_array((string) ($user->status ?? ''), ['invited', 'not_invited'], true)) {
                $userUpdate['status'] = 'active';
            }
        }

        // Provider bio — a home-daycare provider (a centre matched by email) must
        // write a full bio during onboarding so families know who will care for
        // their child. Required when completing; saved to their centre. Checked
        // BEFORE the user update so a missing bio doesn't mark them onboarded.
        // Educators only — never admins, directors or home visitors (2026-10-10).
        $obRoles = DB::table('role_assignments')->where('user_id', $user->id)->where('active', true)->pluck('role')->unique()->all();
        $obBio = in_array('educator', $obRoles, true)
            && ! array_intersect($obRoles, ['agency_admin', 'centre_director', 'platform_admin', 'home_visitor', 'auditor', 'sales_rep', 'reseller_admin']);
        $providerCentre = ($user->email && $obBio)
            ? DB::table('centres')
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $user->email))])
                ->whereNull('deleted_at')
                ->first(['id', 'provider_bio'])
            : null;
        if ($providerCentre) {
            $bio = trim((string) ($data['provider_bio'] ?? ''));
            if ($isCompleting && mb_strlen($bio) < 40) {
                return response()->json([
                    'message' => 'Please write a short bio (at least a sentence or two) so families know who will be caring for their child.',
                    'errors' => ['provider_bio' => ['Your provider bio is required — tell families a little about yourself.']],
                ], 422);
            }
            if ($bio !== '') {
                DB::table('centres')->where('id', $providerCentre->id)->update([
                    'provider_bio' => $bio, 'updated_at' => now(),
                ]);
            }
        }

        DB::table('users')->where('id', $user->id)->update($userUpdate);

        /* The text-alert receipt, after the row exists so it quotes what was stored.
           Only on a yes: an unticked box is not an answer, and "you said no" would be the
           first they had heard of a decision they never made. A failed receipt must not
           fail onboarding - the consent is recorded either way and email_logs shows it. */
        if ($smsReceipt) {
            try { \App\Services\SmsConsentReceipt::send((int) $user->id, true, 'onboarding'); } catch (\Throwable $e) {}
        }

        // Onboarding-success confirmation — sent ONCE, the first time onboarding
        // completes. Uses the branded layout (logo header + privacy/terms footer);
        // AccountNotice carries X-KT-Invite so it reaches a just-onboarded user
        // (agency master suppression still applies). Never block finishing on it.
        /* Educators, directors and home visitors get the staff welcome instead, with their
           director and the agency admins CC'd (App\Services\StaffWelcome, 2026-09-29).
           It returns false for any other role, which then gets the general welcome below. */
        $staffWelcomed = false;
        if ($isCompleting && ! $wasOnboarded && ! $reconfirm) {
            try { $staffWelcomed = \App\Services\StaffWelcome::send((int) $user->id); } catch (\Throwable $e) { $staffWelcomed = false; }
        }
        if ($isCompleting && ! $wasOnboarded && ! $reconfirm && ! $staffWelcomed) {
            try {
                $name   = trim((($data['first_name'] ?? $user->first_name) ?? '') . ' ' . (($data['last_name'] ?? $user->last_name) ?? ''));
                $portal = config('app.url', 'https://app.kiddietrac.com');
                $body   = "You're all set — your Kiddietrac account is ready to use.\n\n"
                        . "Sign in anytime to access your portal, stay up to date, and manage your details. "
                        . "We've saved your profile and preferences, so you can jump right in.\n\n"
                        . "Need a hand? Reply to your administrator or contact info@kiddietrac.com. "
                        . "Our Privacy Policy and Terms of Use are linked at the bottom of this email.";
                $ctaLabel = 'Go to your portal';

                // Use the agency-editable "onboarding-welcome" template when set (#77).
                // Resolve the user's agency (staff → role_assignments, parent → family).
                $onbAgencyId = DB::table('role_assignments')->where('user_id', $user->id)->where('active', true)->whereNotNull('agency_id')->value('agency_id')
                    ?: DB::table('role_assignments as ra')->join('centres as c', 'c.id', '=', 'ra.centre_id')->where('ra.user_id', $user->id)->where('ra.active', true)->value('c.agency_id')
                    ?: DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')->join('centres as c', 'c.id', '=', 'f.centre_id')->where('g.user_id', $user->id)->value('c.agency_id');
                if ($onbAgencyId) {
                    $agencyName = (string) (DB::table('agencies')->where('id', $onbAgencyId)->value('name') ?? 'Kiddietrac');
                    $md = ['name' => $name ?: 'there', 'agency_name' => $agencyName, 'portal_url' => $portal];
                    $flat = fn ($s) => trim(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", (string) $s)));
                    $hd = $flat(\App\Support\EmailTemplates::block((int) $onbAgencyId, 'onboarding-welcome', 'heading', $md));
                    $bd = $flat(\App\Support\EmailTemplates::block((int) $onbAgencyId, 'onboarding-welcome', 'body', $md));
                    $cl = $flat(\App\Support\EmailTemplates::block((int) $onbAgencyId, 'onboarding-welcome', 'cta_label', $md));
                    if ($bd !== '') $body = ($hd !== '' ? $hd . "\n\n" : '') . $bd;
                    if ($cl !== '') $ctaLabel = $cl;
                }
                /* Queued: the request context is gone by the time this sends, so the
                   agency has to be resolved NOW and carried on the message itself. */
                $noticeAgencyId = \App\Support\MailScope::agencyOfUser((int) $user->id);
                \Illuminate\Support\Facades\Mail::to($user->email, $name ?: null)->queue(
                    (new \App\Mail\AccountNotice(
                        recipientName: $name ?: 'there',
                        subjectLine:   'Welcome to Kiddietrac — your account is ready',
                        bodyText:      $body,
                        ctaLabel:      $ctaLabel,
                        ctaUrl:        $portal,
                        agencyId:      $noticeAgencyId,
                        showApp:       true,   // Google Play card (2026-10-28)
                    ))->onQueue('mail')
                );
            } catch (\Throwable $e) {
                // email must never block onboarding completion
            }
        }

        return response()->json($this->formatUser(User::find($user->id)));
    }

    private function pickPrimaryRole(array $roles): ?string
    {
        // v22p39: platform_admin gets the agency_admin shell so users who
        // hold only the platform role still render a nav and a dashboard.
        // Before this fix, Safia Ali (platform_admin only) hit
        // primary_role=null on login and the shell hung on 'Loading your
        // workspace…'. Mapping to agency_admin works because the v17 nav
        // already includes the platform-overview / all-agencies links
        // via agency-switcher injection.
        return match (true) {
            in_array('agency_admin', $roles, true) => 'agency_admin',
            in_array('platform_admin', $roles, true) => 'agency_admin',
            in_array('centre_director', $roles, true) => 'centre_director',
            in_array('educator', $roles, true) => 'educator',
            in_array('guardian', $roles, true) => 'guardian',
            in_array('home_visitor', $roles, true) => 'home_visitor',
            in_array('sales_rep', $roles, true) => 'sales_rep',
            // A reseller admin manages one reseller's brand and nothing inside its agencies.
            in_array('reseller_admin', $roles, true) => 'reseller_admin',
            in_array('auditor', $roles, true) => 'auditor',
            default => $roles[0] ?? null,
        };
    }

    /**
     * Who, and which agency, does a refused sign-in concern?
     *
     * ONE definition, used by every refusal branch, so the login log and the reset log
     * cannot drift apart on the question they both have to answer. Returns the owning
     * account when the identifier names one, the agency either way when it can be
     * established, and HOW it was decided so the payload can say so.
     *
     * Nothing here is disclosed to the caller: the response above is unchanged and
     * identical for every outcome. This only decides which audit log the row lands in.
     *
     * @return array{0: ?object, 1: ?int, 2: ?string}
     */
    private function attributeRefusedLogin(Request $request, string $login, string $uname): array
    {
        $owner = null;

        /* An archived account is not a typo - it still knows which agency it belonged
           to, and that is exactly the account somebody is locked out of. */
        if ($uname !== '') {
            $owner = DB::table('users')->whereRaw('LOWER(username) = ?', [mb_strtolower($uname)])
                ->first(['id', 'first_name', 'last_name', 'status', 'deleted_at']);
        }
        if (! $owner && str_contains($login, '@')) {
            /* Only when the address names exactly ONE account. A shared address would
               otherwise attribute the attempt to whichever row sorted first, which on a
               cross-agency address is a row filed under the wrong tenant. */
            $onEmail = DB::table('users')->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($login))])
                ->get(['id', 'first_name', 'last_name', 'status', 'deleted_at']);
            if ($onEmail->count() === 1) {
                $owner = $onEmail->first();
            }
        }
        if (! $owner && $login !== '' && ! str_contains($login, '@')) {
            $owner = DB::table('users')->whereRaw('LOWER(username) = ?', [mb_strtolower(trim($login))])
                ->first(['id', 'first_name', 'last_name', 'status', 'deleted_at']);
        }

        if ($owner) {
            /* Any assignment, active or not: the roles on an archived account are
               switched off, and that is the account being asked about. */
            $agency = DB::table('role_assignments')->where('user_id', $owner->id)
                ->whereNotNull('agency_id')->orderByRaw("role = 'guardian' ASC")
                ->value('agency_id');

            return [$owner, $agency ? (int) $agency : null, 'identifier'];
        }

        /* NO ACCOUNT ANYWHERE MATCHES. The device can still say where this belongs:
           an identifier that names nobody, typed at a machine that signs in to one
           agency and only one, is that agency's problem to see. Bounded to 30 days so
           a long-dead lease cannot keep attributing, and refused outright when the
           address has reached more than one agency. */
        /* ANY agency-stamped activity from this device, not only a sign-in row.

           Restricting it to the login action missed the very case this was written
           for: Bruni last SIGNED IN on 24 August and worked from that address every
           day since on the token it minted, so inside a 30-day window her device had
           no login at all and her eight attempts stayed unattributed. What a device
           does while signed in says where it belongs at least as well as how it got
           there, and it says so far more recently. Measured across the 313: 124
           attributable this way against 102 by sign-in rows alone.

           user_id is required as well as agency_id, so this reads only rows written
           by a signed-in person - an unattributed row cannot vouch for anybody. */
        $agencies = DB::table('audit_logs')
            ->where('ip_address', (string) $request->ip())
            ->whereNotNull('agency_id')
            ->whereNotNull('user_id')
            ->where('created_at', '>=', now()->subDays(30))
            ->distinct()->pluck('agency_id');

        if ($agencies->count() === 1) {
            return [null, (int) $agencies->first(), 'same_ip_recent_login'];
        }

        return [null, null, null];
    }

    private function audit(Request $request, ?int $userId, string $action, ?string $targetType = null, ?int $targetId = null, string|array|null $details = null, ?int $agencyId = null): void
    {
        /* A PASSWORD TYPED INTO THE SIGN-IN BOX IS NEVER STORED (2026-10-09). Every refused
           sign-in records what was typed as the identifier. When that matched no account and
           could not even be a username or an address (a username is letters, digits, dot,
           dash, underscore), it is almost always the password in the wrong box — and it was
           written verbatim into the audit log every admin can read. Here, once, for every
           refusal path: the first character and the length, nothing more. */
        if ($action === 'login_failed' && is_array($details) && isset($details['login'])
            && ($details['reason'] ?? '') !== 'wrong_password') {
            $typed = (string) $details['login'];
            if ($typed !== '' && ! preg_match('/^[^@\s]+@[^@\s]+\.[A-Za-z]{2,}$/', $typed) && ! preg_match('/^[A-Za-z0-9._-]{1,50}$/', $typed)) {   // not an address, not a username ("@mydaycare2!" contains an @ and is neither)
                $masked = mb_substr($typed, 0, 1) . '… (hidden: ' . mb_strlen($typed) . ' characters, not a valid username, possibly a password)';
                foreach ($details as $k => $v) {
                    if (is_string($v) && str_contains($v, $typed)) { $details[$k] = str_replace($typed, $masked, $v); }
                }
            }
        }
        try {
            \App\Support\Audit::write([
                'user_id' => $userId,
                // Stamp the acting agency so login/mfa events are agency-scoped in
                // the per-agency audit log + activity feed (no cross-tenant bleed).
                /* SIGNED-OUT EVENTS COULD NOT BE SEEN (2026-09-21).

                   Anthony: "password reset requests are not showing up in the audit log
                   - why?" Because they were written with agency_id NULL, and the viewer
                   shows ONLY rows stamped with the active agency (deliberately - an
                   unstamped row used to leak across tenants).

                   AuditScope::resolve() answers the question "which agency was this ACTOR
                   working inside", and it reads X-Active-Agency-Id to do it. A password
                   reset arrives from a signed-out browser with no such header, so for a
                   platform_admin it returned NULL every time - which is correct for a
                   platform-level ACTION and wrong for an event ABOUT an account.

                   For these events the question is different: not "where was this person
                   working" but "whose account is this". ownAgency() answers that, needs
                   no header, and cannot be spoofed by one. Measured before the change: 9
                   of 43 reset requests unstamped, and every one of the 17 unmatched
                   attempts - those genuinely have no account and stay platform-level. */
                /* AN EVENT WITH NO SIGNED-IN USER CAN STILL BELONG TO AN AGENCY
                   (2026-09-21). A refused reset has no $userId by definition - that is
                   what "unmatched" means - but the identifier still names somebody's
                   account often enough to be worth attributing. $agencyId carries that
                   in; see forgotPassword(). Everything else keeps the old behaviour. */
                'agency_id' => $agencyId
                    ?: ($userId
                        ? (\App\Support\AuditScope::ownAgency((int) $userId)
                            ?: \App\Support\AuditScope::resolve((int) $userId, $request))
                        : null),
                'action' => $action,
                'entity_type' => $targetType,
                'entity_id' => $targetId,
                // audit_logs.payload has a json_valid() CHECK — a bare string
                // (e.g. "email: x") violated it, so login_failed / mfa_failed were
                // silently dropped. Encode to valid JSON so they're actually logged.
                'payload' => $details === null ? null : json_encode($details),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 500),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Don't fail the request just because audit failed
            Log::warning('Audit log failed', ['error' => $e->getMessage()]);
        }
    }
}
