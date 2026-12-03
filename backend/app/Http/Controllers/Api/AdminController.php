<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin controller: agency-admin level CRUD for centres, users, families, children.
 * All endpoints require role:agency_admin middleware.
 * All queries scope to the agency_admin's own agency_id.
 */
final class AdminController extends Controller
{
    use \App\Http\Controllers\Concerns\ClosesCentres;

    // ════════════════════════════════════════════════════════════════
    //   Helpers
    // ════════════════════════════════════════════════════════════════

    private function getAgencyId(Request $request): ?int
    {
        // v22p20: honor X-Active-Agency-Id header for multi-agency admins.
        // v22p21: platform_admin trumps tenant scope — they can target ANY agency.
        $isPlatformAdmin = \App\Support\UserRoles::has($request, 'platform_admin');
        $activeId = (int) $request->header('X-Active-Agency-Id');
        if ($isPlatformAdmin) {
            // SECURITY (v22p98): a platform_admin must EXPLICITLY select an agency.
            // The old "default to the first agency" silently returned iLearn's
            // centres/families/contacts to a super-admin whenever the active-agency
            // header was missing (fresh tab, race, or a call that bypasses app.js)
            // — e.g. the announcement composer's centre picker leaked iLearn. Return
            // null (→ "No agency access") instead of defaulting to a real tenant.
            return ($activeId && DB::table('agencies')->where('id', $activeId)->whereNull('deleted_at')->exists())
                ? $activeId : null;
        }
        if ($activeId && DB::table('role_assignments')
                ->where('user_id', $request->user()->id)
                ->where('role', 'agency_admin')
                ->where('agency_id', $activeId)
                ->where('active', true)
                ->exists()) {
            return $activeId;
        }
        return DB::table('role_assignments')
            ->where('user_id', $request->user()->id)
            ->where('role', 'agency_admin')
            ->where('active', true)
            ->value('agency_id');
    }

    /**
     * WHO A READ-ONLY LIST MAY COVER (2026-10-05).
     *
     * listCentres / listFamilies / listAgencyChildren / listUsers were agency_admin
     * only, and every director screen built on them (closures, conferences, background
     * checks, vacation holds, billing schedule, expenses, tuition plans, report cards…)
     * met a 403 and showed an empty dropdown. Anthony: open them to directors, own
     * centre only.
     *
     * getAgencyId() is deliberately NOT widened: it only knows agency admins, and
     * every other method here relies on that. An agency-wide caller keeps exactly what
     * it had. A centre director gets the agency of their own director assignment and
     * the centres Visibility gives them — CENTRE_SCOPED, intersected with the agency,
     * failing closed to [].
     *
     * @return array{0:?int,1:array<int,int>,2:bool} [agencyId, centreIds, agencyWide]
     */
    private function listScope(Request $request): array
    {
        $agencyId = $this->getAgencyId($request);
        if ($agencyId) {
            return [$agencyId, $this->getCentreIds($agencyId), true];
        }
        $user = $request->user();
        $dir = DB::table('role_assignments')->where('user_id', $user->id)
            ->where('role', 'centre_director')->where('active', true)
            ->whereNotNull('agency_id')->pluck('agency_id')->map(fn ($v) => (int) $v)->unique()->values();
        if ($dir->isEmpty()) {
            return [null, [], false];
        }
        $active = (int) $request->header('X-Active-Agency-Id');
        $agency = ($active && $dir->contains($active)) ? $active : (int) $dir->first();
        return [$agency, \App\Support\Visibility::centreIds($agency, $user), false];
    }

    /**
     * A PURE AUDITOR OF THE AGENCY ON SCREEN (2026-11-27, Anthony: auditors get read-only Compliance and Audit log).
     * The agency id when the caller's roles in the ACTIVE agency (AgencyRole::names) include auditor and nothing that
     * already has its own path here (agency admin, platform admin, centre director); else null. Auditors are
     * agency-wide readers (Visibility::AGENCY_WIDE); EnforceAuditorReadOnly refuses every write they send.
     */
    private function auditorAgencyId(Request $request): ?int
    {
        $names = \App\Support\AgencyRole::names($request);
        if (! in_array('auditor', $names, true) || array_intersect($names, ['agency_admin', 'platform_admin', 'centre_director'])) {
            return null;
        }
        $agency = \App\Support\AgencyRole::activeAgency($request);
        $q = DB::table('role_assignments')->where('user_id', $request->user()->id)->where('role', 'auditor')->where('active', true);
        if ($agency) {
            return (clone $q)->where('agency_id', $agency)->exists() ? (int) $agency : null;
        }
        $first = $q->whereNotNull('agency_id')->value('agency_id');
        return $first ? (int) $first : null;
    }

    private function getCentreIds(int $agencyId): array
    {
        return DB::table('centres')
            ->where('agency_id', $agencyId)
            ->whereNull('deleted_at')
            ->pluck('id')
            ->all();
    }

    /**
     * A CENTRE DIRECTOR MANAGES THEIR OWN CENTRE'S PEOPLE (2026-10-07).
     *
     * Anthony: directors may edit the details of their own centre's staff and parents
     * — names, phone, address, profile — and nothing about how anyone signs in. So for
     * each person this says whether a director may open and edit them, and why not.
     *
     * In scope only when EVERYTHING the person belongs to is inside the director's
     * centres: every active staff assignment is at one of them, and every family they
     * are a guardian of is at one of them. Somebody who also works at, or has a child
     * at, another centre belongs to more than this director, so an agency admin edits
     * them. Agency-level accounts (agency admin, auditor, platform) never are. Fails
     * closed: no centres, a centre-less assignment or a family with no centre = no.
     *
     * @param  array<int,int>  $userIds
     * @param  array<int,int>  $centreIds  the director's centres (listScope)
     * @return array<int,?string>  user id => null when in scope, else the reason
     */
    private function directorScopeErrors(array $userIds, int $agencyId, array $centreIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (! $userIds) return [];
        if (! $centreIds) return array_fill_keys($userIds, 'You have no centre to manage.');
        $mine = array_flip(array_map('intval', $centreIds));
        $in = []; $out = [];

        $rows = DB::table('role_assignments')->whereIn('user_id', $userIds)->where('active', true)
            ->get(['user_id', 'role', 'agency_id', 'centre_id']);
        foreach ($rows as $r) {
            $u = (int) $r->user_id;
            if (in_array($r->role, ['platform_admin', 'agency_admin', 'auditor'], true)) {
                $out[$u] = 'This is an agency-level account. Ask an agency admin.';
                continue;
            }
            if ($r->role === 'guardian') continue;      // judged by their families below
            if ((int) $r->agency_id === $agencyId && $r->centre_id !== null && isset($mine[(int) $r->centre_id])) {
                $in[$u] = true;
            } else {
                $out[$u] = $out[$u] ?? 'They also work outside your centre. Ask an agency admin.';
            }
        }

        $links = DB::table('guardians')->join('families', 'families.id', '=', 'guardians.family_id')
            ->whereIn('guardians.user_id', $userIds)->get(['guardians.user_id', 'families.centre_id']);
        foreach ($links as $l) {
            $u = (int) $l->user_id;
            if ($l->centre_id !== null && isset($mine[(int) $l->centre_id])) {
                $in[$u] = true;
            } else {
                $out[$u] = $out[$u] ?? 'They also have a family at another centre. Ask an agency admin.';
            }
        }

        $res = [];
        foreach ($userIds as $u) {
            $res[$u] = $out[$u] ?? (isset($in[$u]) ? null : 'They are not at your centre.');
        }
        return $res;
    }

    /**
     * Who may manage $userId, for the Manage dialog's endpoints.
     *
     * Returns [agencyId, isDirector, refusal]. Yourself: always allowed, as before. An
     * agency-wide caller: the agency check these endpoints always had. A centre director
     * (no agency-wide role): directorScopeErrors(). Anyone else: refused.
     *
     * @return array{0:?int,1:bool,2:?JsonResponse}
     */
    private function manageGate(Request $request, int $userId): array
    {
        $self = $userId === (int) $request->user()->id;
        $agencyId = $this->getAgencyId($request);
        if ($agencyId) {
            if (! $self && ! $this->userBelongsToAgency($userId, $agencyId)) {
                return [$agencyId, false, response()->json(['message' => 'User not in your agency'], 403)];
            }
            return [$agencyId, false, null];
        }
        [$dirAgency, $centreIds, $wide] = $this->listScope($request);
        if (! $dirAgency || $wide) {
            return [null, false, $self ? null : response()->json(['message' => 'No agency access'], 403)];
        }
        if (! $self) {
            // array_key_exists, not ??: an in-scope person is a NULL entry, and ?? read
            // that null as "missing", which refused every director edit.
            $errs = $this->directorScopeErrors([$userId], $dirAgency, $centreIds);
            $why = array_key_exists($userId, $errs) ? $errs[$userId] : 'They are not at your centre.';
            if ($why !== null) {
                return [$dirAgency, true, response()->json(['message' => $why], 403)];
            }
        }
        return [$dirAgency, true, null];
    }

    /**
     * Persist a centre's geocoded map coordinates (called by the provider map
     * once it geocodes an address) so the map plots instantly next time — for
     * everyone, not just the browser that did the geocoding. Agency-scoped.
     */
    public function saveCentreCoords(Request $request, int $centre): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        $data = $request->validate([
            'latitude'  => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $updated = DB::table('centres')->where('id', $centre)->where('agency_id', $agencyId)
            ->update(['latitude' => $data['latitude'], 'longitude' => $data['longitude'], 'updated_at' => now()]);
        if (! $updated) return response()->json(['message' => 'Centre not in your agency'], 403);

        return response()->json(['ok' => true]);
    }

    private function audit(int $userId, string $action, ?string $entityType, ?int $entityId, array $payload = []): void
    {
        \App\Support\Audit::write([
            'user_id' => $userId,
            'agency_id' => \App\Support\AuditScope::resolve($userId),
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'payload' => json_encode($payload),
            'created_at' => now(),
        ]);
    }

    // ════════════════════════════════════════════════════════════════
    //   WHITE-LABEL EMAIL (per-agency own M365 / Google)
    // ════════════════════════════════════════════════════════════════

    /**
     * A white-label agency can send its own email from its OWN Microsoft 365
     * (Graph) or Google/Gmail (SMTP) instead of KiddieTrac's default sender.
     * Scoped by getAgencyId(), so an agency_admin manages only their own agency
     * and a platform_admin manages whichever agency they've selected.
     */
    /**
     * The agency whose mail config to manage. A platform_admin may target ANY
     * agency explicitly (agency_id — the agency Edit screen), while an
     * agency_admin is always locked to their own agency via getAgencyId().
     */
    private function mailTargetAgency(Request $request): ?int
    {
        $isPlatformAdmin = DB::table('role_assignments')
            ->where('user_id', $request->user()->id)->where('role', 'platform_admin')->where('active', true)->exists();
        if ($isPlatformAdmin) {
            $req = (int) $request->input('agency_id');
            if ($req && DB::table('agencies')->where('id', $req)->whereNull('deleted_at')->exists()) {
                return $req;
            }
        }
        return $this->getAgencyId($request);
    }

    public function agencyMailConfig(Request $request): JsonResponse
    {
        $agencyId = $this->mailTargetAgency($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);

        $agency = DB::table('agencies')->where('id', $agencyId)->first(['id', 'name']);

        return response()->json([
            'agency_id'   => $agencyId,
            'agency_name' => $agency->name ?? null,
            'config'      => \App\Support\AgencyMail::publicConfig($agencyId),
            'active'      => \App\Support\AgencyMail::configFor($agencyId) !== null,
        ]);
    }

    public function saveAgencyMailConfig(Request $request): JsonResponse
    {
        $agencyId = $this->mailTargetAgency($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);

        $data = $request->validate([
            'agency_id'           => 'nullable|integer',
            // 'google' sends over SMTP, which the host blocks (2026-11-27): it can never deliver, so it cannot be chosen.
            'provider'            => ['required', 'in:default,graph'],
            'from'                => 'nullable|email|max:160',
            'from_name'           => 'nullable|string|max:120',
            'graph_tenant'        => 'nullable|string|max:120',
            'graph_client_id'     => 'nullable|string|max:120',
            'graph_client_secret' => 'nullable|string|max:400',   // only when (re)setting
            'google_username'     => 'nullable|email|max:160',
            'google_password'     => 'nullable|string|max:300',    // only when (re)setting
            'google_host'         => 'nullable|string|max:120',
            'google_port'         => 'nullable|integer|min:1|max:65535',
        ]);

        // Don't half-enable a provider: require its pieces (secret may already be set).
        $existing = \App\Support\AgencyMail::publicConfig($agencyId);
        if ($data['provider'] === 'graph') {
            $haveSecret = ! empty($data['graph_client_secret']) || ($existing['graph']['secret_set'] ?? false);
            if (empty($data['from']) || empty($data['graph_tenant']) || empty($data['graph_client_id']) || ! $haveSecret) {
                return response()->json(['message' => 'Microsoft 365 needs a from address, tenant, client ID and client secret.'], 422);
            }
        } elseif ($data['provider'] === 'google') {
            $havePass = ! empty($data['google_password']) || ($existing['google']['password_set'] ?? false);
            if (empty($data['from']) || empty($data['google_username']) || ! $havePass) {
                return response()->json(['message' => 'Google needs a from address, SMTP username and an app password.'], 422);
            }
        }

        \App\Support\AgencyMail::save($agencyId, $data);
        $this->audit($request->user()->id, 'agency.mail_config.updated', 'agency', $agencyId, ['provider' => $data['provider']]);

        $agency = DB::table('agencies')->where('id', $agencyId)->value('name');
        \App\Support\CriticalNotifier::send('White-label email settings updated', array_values(array_filter([
            'Agency: ' . ($agency ?: ('#' . $agencyId)),
            'Email provider set to: ' . ($data['provider'] === 'graph' ? 'their own Microsoft 365' : ($data['provider'] === 'google' ? 'their own Google/Gmail' : 'KiddieTrac default')),
            ! empty($data['from']) ? 'Sends from: ' . $data['from'] : null,
            ! empty($data['graph_client_secret']) ? 'The Microsoft 365 client secret was changed.' : null,
            ! empty($data['google_password']) ? 'The Google app password was changed.' : null,
        ])));

        return response()->json([
            'ok'     => true,
            'config' => \App\Support\AgencyMail::publicConfig($agencyId),
            'active' => \App\Support\AgencyMail::configFor($agencyId) !== null,
        ]);
    }

    /** Send a real test through the agency's OWN configured transport. */
    public function testAgencyMail(Request $request): JsonResponse
    {
        $agencyId = $this->mailTargetAgency($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);

        $data = $request->validate(['to' => 'required|email', 'agency_id' => 'nullable|integer']);
        $cfg = \App\Support\AgencyMail::configFor($agencyId);
        if (! $cfg) {
            return response()->json(['ok' => false, 'message' => 'This agency is on the KiddieTrac default email — pick and save Microsoft 365 or Google first, then test.'], 422);
        }

        $email = (new \Symfony\Component\Mime\Email())
            ->from(new \Symfony\Component\Mime\Address($cfg['from'], (string) ($cfg['from_name'] ?? '')))
            ->to($data['to'])
            ->subject('KiddieTrac white-label email test')
            ->html('<p>This is a KiddieTrac test email sent ' . \App\Support\AgencyTime::now()->format('M j, g:i A')
                . ' through your own <strong>' . ($cfg['provider'] === 'graph' ? 'Microsoft 365' : 'Google') . '</strong> email, from <strong>'
                . e($cfg['from']) . '</strong>. If you received this, your white-label email is working.</p>');

        try {
            if ($cfg['provider'] === 'graph') {
                (new \App\Mail\GraphTransport($cfg['graph']))->send($email);
            } else {
                $g = $cfg['google'];
                $t = new \Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport($g['host'], (int) $g['port'], (int) $g['port'] === 465);
                $t->setUsername($g['username']);
                $t->setPassword($g['password']);
                $t->send($email);
            }
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'via' => $cfg['provider'], 'message' => substr($e->getMessage(), 0, 300)]);
        }

        return response()->json(['ok' => true, 'via' => $cfg['provider'], 'from' => $cfg['from']]);
    }

    // ════════════════════════════════════════════════════════════════
    //   CENTRES
    // ════════════════════════════════════════════════════════════════

    public function listCentres(Request $request): JsonResponse
    {
        [$agencyId, $scopeIds, $wide] = $this->listScope($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);

        $centres = DB::table('centres')
            ->where('agency_id', $agencyId)
            ->when(! $wide, fn ($q) => $q->whereIn('id', $scopeIds ?: [0]))   // a director: their own centres
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get();

        // Active rooms per centre, grouped once (avoids an N+1 in the map). Lets
        // admins/directors pick ANY provider's room in screens that span the whole
        // agency (educator "log a moment", lesson plans) — previously this list had
        // no rooms, so those screens fell back to a single centre.
        $roomsByCentre = DB::table('rooms')
            ->whereIn('centre_id', $centres->pluck('id')->all() ?: [0])
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'centre_id', 'name', 'age_group', 'capacity'])
            ->groupBy('centre_id');

        // Provider photo fallback: a home-daycare provider IS a centre, linked to the
        // person by a matching email. Surface that user's photo so Providers & rooms
        // cards show the provider's face even when the centre has no logo.
        $__cids = $centres->pluck('id')->all() ?: [0];
        $provPhotoByCentre = DB::table('centres as pc')
            ->join('users as pu', DB::raw('LOWER(pu.email)'), '=', DB::raw('LOWER(pc.email)'))
            ->whereIn('pc.id', $__cids)->whereNotNull('pc.email')->whereNotNull('pu.photo_url')
            ->pluck('pu.photo_url', 'pc.id')->all();

        $result = $centres->map(function ($c) use ($roomsByCentre, $provPhotoByCentre) {
            // Enrolled children are counted through the AUTHORITATIVE link —
            // the child's family centre — not room enrolments: many agencies
            // don't place children in rooms (or haven't created rooms yet), and
            // the old rooms-join silently returned 0 for them.
            $childrenCount = DB::table('children as c')
                ->join('families as f', 'f.id', '=', 'c.family_id')
                ->where('f.centre_id', $c->id)
                ->where('c.enrollment_status', 'enrolled')
                ->whereNull('c.deleted_at')
                ->count();

            $familyCount = DB::table('families')
                ->where('centre_id', $c->id)
                ->whereNull('deleted_at')
                ->count();

            /* Educators = the home's team (App\Support\CentreTeam, 2026-10-21) so agency office
               accounts filed at a home stop inflating it; plus the centre's own directors. */
            $staffCount = count(\App\Support\CentreTeam::forCentres([(int) $c->id])[(int) $c->id] ?? [])
                + DB::table('role_assignments')->where('centre_id', $c->id)->where('role', 'centre_director')
                    ->where('active', true)->distinct()->count('user_id');

            /* Resolved ONCE per centre. Inlined into the builder it ran a centres
               lookup per bound, and per-row fan-out is what saturates this host at 9am. */
            [$dayFrom, $dayTo] = \App\Support\AgencyTime::dayRangeForCentre((int) $c->id);

            return [
                'id' => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
                'license_number' => $c->license_number,
                'license_capacity' => $c->license_capacity,
                /* Read back from the centre's single room, which is where the limit
                   actually lives. Null when the centre has several rooms — the form
                   must not show one room's number as if it were the centre's. */
                /* Children PRESENT right now, defined identically to
                   RatioEngine::presentChildrenCount so the card and the ratio engine can
                   never report different numbers for the same room. */
                'children_present' => \Illuminate\Support\Facades\DB::table('check_events as ce1')
                    ->join('rooms as r', 'r.id', '=', 'ce1.room_id')
                    ->where('r.centre_id', $c->id)
                    ->where('ce1.event_type', 'check_in')
                    // Agency day as instants — a UTC date emptied this tile every evening.
                    ->where('ce1.occurred_at', '>=', $dayFrom)
                    ->where('ce1.occurred_at', '<', $dayTo)
                    ->whereNotExists(function ($q) {
                        $q->select(\Illuminate\Support\Facades\DB::raw(1))
                          ->from('check_events as ce2')
                          ->whereColumn('ce2.child_id', 'ce1.child_id')
                          ->where('ce2.event_type', 'check_out')
                          ->whereColumn('ce2.occurred_at', '>', 'ce1.occurred_at');
                    })
                    ->distinct()->count('ce1.child_id'),
                'max_concurrent_children' => \Illuminate\Support\Facades\DB::table('rooms')
                    ->where('centre_id', $c->id)->count() === 1
                    ? \Illuminate\Support\Facades\DB::table('rooms')->where('centre_id', $c->id)
                        ->value('max_concurrent_children')
                    : null,
                'address_line1' => $c->address_line1,
                'address_line2' => $c->address_line2,
                'city' => $c->city,
                'province' => $c->province,
                'postal_code' => $c->postal_code,
                /* Was missing, so the edit form showed Country blank on a record that
                   has one — and would have saved that blank straight back over it. */
                'country' => $c->country ?? null,
                // Persisted map coordinates — lets the provider map plot instantly
                // instead of geocoding every address on each load.
                'latitude'  => isset($c->latitude) ? (float) $c->latitude : null,
                'longitude' => isset($c->longitude) ? (float) $c->longitude : null,
                'date_of_birth' => $c->date_of_birth ?? null,
                'phone' => $c->phone,
                'email' => $c->email,
                'status' => $c->status,
                'cwelcc_enrolled' => (bool) $c->cwelcc_enrolled,
                'open_time'  => $c->open_time ?? null,
                'close_time' => $c->close_time ?? null,
                // v22p3.4: per-centre branding
                'logo_url'     => $c->logo_url ?? null,
                'provider_photo_url' => $provPhotoByCentre[$c->id] ?? null,
                'brand_color'  => $c->brand_color ?? null,
                'accent_color' => $c->accent_color ?? null,
                'tagline'      => $c->tagline ?? null,
                'provider_bio' => $c->provider_bio ?? null,
                // v22p5.1: kiosk state surface in admin centres list
                'kiosk_enabled' => (bool) ($c->kiosk_enabled ?? false),
                'kiosk_token'   => $c->kiosk_token ?? null,
                'enrolled_count' => $childrenCount,
                'family_count' => $familyCount,
                'staff_count' => $staffCount,
                'capacity_pct' => $c->license_capacity > 0 ? round(($childrenCount / $c->license_capacity) * 100) : 0,
                // Email delivery switch (centres.settings.email_enabled) so the
                // list can badge each location on/off. Absent → on (default).
                'email_enabled' => (function ($s) {
                    $d = $s ? (json_decode($s, true) ?: []) : [];
                    return ($d['email_enabled'] ?? true) !== false;
                })($c->settings ?? null),
                // Days the centre is open (1=Mon..7=Sun); default Mon–Fri. Drives
                // which day columns the weekly-menu shows.
                'open_days' => self::openDaysFromSettings($c->settings ?? null),
                // Active rooms for this centre — so agency-wide screens (educator
                // roster picker, lesson plans) can target any provider's room.
                'rooms' => array_values(($roomsByCentre[$c->id] ?? collect())->map(fn ($r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'centre_id' => $r->centre_id,
                    'age_group' => $r->age_group ?? null,
                    'capacity' => $r->capacity ?? null,
                ])->all()),
                'created_at' => $c->created_at,
            ];
        });

        return response()->json(['centres' => $result->all()]);
    }

    /** Normalise an incoming open_days array to sorted unique ints in 1..7. */
    private static function normaliseOpenDays($raw): array
    {
        if (!is_array($raw)) return [];
        $days = array_values(array_unique(array_filter(array_map('intval', $raw), fn ($d) => $d >= 1 && $d <= 7)));
        sort($days);
        return $days;
    }

    /** Read open_days from a centre's settings JSON; default Mon–Fri when unset. */
    private static function openDaysFromSettings($settings): array
    {
        $arr = $settings ? json_decode($settings, true) : null;
        if (is_array($arr) && !empty($arr['open_days']) && is_array($arr['open_days'])) {
            $d = self::normaliseOpenDays($arr['open_days']);
            if ($d) return $d;
        }
        return [1, 2, 3, 4, 5];
    }

    public function createCentre(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if ($capped = \App\Support\CentreCap::refusal((int) $agencyId)) return $capped;   // the licence's centre cap (App\Support\CentreCap, 2026-11-26)

        $data = $request->validate([
            'name' => ['required', 'string', 'max:180'],
            'supervisor_first_name' => ['nullable', 'string', 'max:80'],
            'supervisor_last_name' => ['nullable', 'string', 'max:80'],
            'license_number' => ['nullable', 'string', 'max:60'],
            'license_capacity' => ['nullable', 'integer', 'min:0', 'max:500'],
            'max_concurrent_children' => ['nullable', 'integer', 'min:0', 'max:500'],
            'address_line1' => ['nullable', 'string', 'max:200'],
            // The column existed and was never accepted, so a unit number had nowhere to
            // go but the end of line 1.
            'address_line2' => ['nullable', 'string', 'max:200'],
            'city' => ['nullable', 'string', 'max:80'],
            'province' => ['nullable', 'string', 'max:40'],
            'postal_code' => ['nullable', 'string', 'max:12'],
            // Was hardcoded to CA on insert. It decides the holiday calendar, the currency
            // and whether the form says "Postal code" or "ZIP".
            'country' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:180'],
            'cwelcc_enrolled' => ['nullable', 'boolean'],
            'open_time'  => ['nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'close_time' => ['nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'open_days' => ['nullable', 'array'],
            'open_days.*' => ['integer', 'between:1,7'],
        ]);

        $slug = Str::slug($data['name']);
        // Ensure unique slug within agency
        $baseSlug = $slug;
        $i = 1;
        while (DB::table('centres')->where('agency_id', $agencyId)->where('slug', $slug)->exists()) {
            $slug = $baseSlug . '-' . ++$i;
        }

        $centreId = DB::table('centres')->insertGetId([
            'agency_id' => $agencyId,
            'name' => $data['name'],
            'supervisor_first_name' => $data['supervisor_first_name'] ?? null,
            'supervisor_last_name' => $data['supervisor_last_name'] ?? null,
            'slug' => $slug,
            'license_number' => $data['license_number'] ?? null,
            'license_capacity' => $data['license_capacity'] ?? 0,
            'address_line1' => $data['address_line1'] ?? null,
            'address_line2' => $data['address_line2'] ?? null,
            'city' => $data['city'] ?? null,
            'province' => $data['province'] ?? 'ON',
            'postal_code' => $data['postal_code'] ?? null,
            // Was the literal 'CA'. A US agency's centres were all created as Canadian.
            'country' => $data['country'] ?? 'CA',
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'cwelcc_enrolled' => !empty($data['cwelcc_enrolled']) ? 1 : 0,
            'open_time' => $data['open_time'] ?? null,
            'close_time' => $data['close_time'] ?? null,
            'settings' => !empty($data['open_days']) ? json_encode(['open_days' => self::normaliseOpenDays($data['open_days'])]) : null,
            'status' => 'onboarding',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit($request->user()->id, 'centre.created', 'centre', $centreId, ['name' => $data['name']]);

        return response()->json(['id' => $centreId, 'message' => 'Centre created'], 201);
    }

    public function updateCentre(Request $request, int $centreId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        $centre = DB::table('centres')->where('id', $centreId)->where('agency_id', $agencyId)->whereNull('deleted_at')->first();
        if (!$centre) return response()->json(['message' => 'Centre not found'], 404);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:180'],
            // Settable on create and not correctable afterwards, until now.
            'supervisor_first_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'supervisor_last_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:200'],
            'country' => ['sometimes', 'nullable', 'string', 'max:80'],
            'license_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            /* nullable (2026-10-09): the edit form sends null for a blank capacity, so any
               centre without one could not be saved at all — Lorraine Cooper's centre kept
               the wrong provider name because the correction was refused. The column is
               NOT NULL DEFAULT 0, and create() already stores blank as 0; see below. */
            'license_capacity' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:500'],
            'max_concurrent_children' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:500'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:200'],
            'city' => ['sometimes', 'nullable', 'string', 'max:80'],
            'province' => ['sometimes', 'nullable', 'string', 'max:40'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:12'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:180'],
            'cwelcc_enrolled' => ['sometimes', 'boolean'],
            // Centre operating hours (HH:MM, seconds optional).
            'open_time'  => ['sometimes', 'nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'close_time' => ['sometimes', 'nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'status' => ['sometimes', 'in:onboarding,active,paused,closed'],
            // v22p3.4: branding fields
            'brand_color'  => ['sometimes', 'nullable', 'string', 'max:20'],
            'accent_color' => ['sometimes', 'nullable', 'string', 'max:20'],
            'tagline'      => ['sometimes', 'nullable', 'string', 'max:200'],
            'provider_bio' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'open_days'    => ['sometimes', 'array'],
            'open_days.*'  => ['integer', 'between:1,7'],
        ]);

        /* Not a centres column — it lives on rooms, because ratios are enforced per
           room. Pulled out here so it never reaches the centre column update, and
           written through only when the centre has exactly ONE room. With several the
           number is ambiguous, so it is left alone rather than applied to all of them. */
        if (array_key_exists('max_concurrent_children', $data)) {
            $limit = $data['max_concurrent_children'];
            unset($data['max_concurrent_children']);

            $roomIds = DB::table('rooms')->where('centre_id', $centre->id)->pluck('id');
            if ($roomIds->count() === 1) {
                DB::table('rooms')->where('id', $roomIds->first())->update([
                    'max_concurrent_children' => $limit === null || $limit === '' ? null : (int) $limit,
                    'updated_at' => now(),
                ]);
            }
        }

        if (array_key_exists('license_capacity', $data) && $data['license_capacity'] === null) {
            $data['license_capacity'] = 0;   // "not set", as on create
        }

        // open_days lives inside the settings JSON, not a column — merge it in so
        // other settings keys survive, and don't pass it to the column update.
        if (array_key_exists('open_days', $data)) {
            $settings = json_decode($centre->settings ?? '{}', true) ?: [];
            $settings['open_days'] = self::normaliseOpenDays($data['open_days']);
            unset($data['open_days']);
            $data['settings'] = json_encode($settings);
        }

        /* Setting status to 'closed' IS closing the centre (2026-10-09): the same guard
           as Archive (no enrolled children) and the same clean-up, or the centre is
           "closed" while its staff, enrolments and families carry on as if it were not. */
        $closing = ($data['status'] ?? null) === 'closed' && ($centre->status ?? null) !== 'closed';
        // Reopening a closed centre makes it count against the licence's centre cap again (2026-11-26).
        if (isset($data['status']) && ! in_array($data['status'], \App\Support\Live::CLOSED_CENTRE_STATUSES, true) && in_array((string) ($centre->status ?? ''), \App\Support\Live::CLOSED_CENTRE_STATUSES, true)
            && ($capped = \App\Support\CentreCap::refusal((int) $agencyId))) return $capped;
        if ($closing) {
            $enrolled = DB::table('children')->join('families', 'families.id', '=', 'children.family_id')
                ->where('families.centre_id', $centreId)->where('children.enrollment_status', 'enrolled')
                ->whereNull('children.deleted_at')->count();
            if ($enrolled > 0) {
                return response()->json([
                    'message' => $enrolled . ' ' . ($enrolled === 1 ? 'child is' : 'children are')
                        . ' still enrolled here. Transfer or withdraw them before closing the centre.',
                    'count' => $enrolled,
                ], 422);
            }
        }

        $data['updated_at'] = now();
        $links = null;
        DB::transaction(function () use ($centreId, $data, $closing, &$links) {
            DB::table('centres')->where('id', $centreId)->update($data);
            if ($closing) {
                $links = $this->closeCentreLinks($centreId);
            }
        });

        $this->audit($request->user()->id, 'centre.updated', 'centre', $centreId, $data + ($links ? ['closure' => $links] : []));

        return response()->json(array_filter([
            'message' => 'Centre updated',
            'closure' => $links,
            'warning' => $links ? $this->familiesStillOpenNote($links) : null,
        ], fn ($v) => $v !== null));
    }

    /** Can this user archive/restore/delete the given centre? platform_admin →
     *  any; agency_admin → centres in their agency; centre_director → their centre. */
    private function canManageCentre(Request $request, $centre): bool
    {
        $uid = $request->user()->id;
        if (DB::table('role_assignments')->where('user_id', $uid)->where('role', 'platform_admin')->where('active', true)->exists()) {
            return true;
        }
        if (DB::table('role_assignments')->where('user_id', $uid)->where('role', 'agency_admin')->where('agency_id', $centre->agency_id)->where('active', true)->exists()) {
            return true;
        }
        if (DB::table('role_assignments')->where('user_id', $uid)->where('role', 'centre_director')->where('centre_id', $centre->id)->where('active', true)->exists()) {
            return true;
        }
        return false;
    }

    public function archiveCentre(Request $request, int $centreId): JsonResponse
    {
        $centre = DB::table('centres')->where('id', $centreId)->whereNull('deleted_at')->first();
        if (!$centre || !$this->canManageCentre($request, $centre)) {
            return response()->json(['message' => 'Centre not found'], 404);
        }
        /* GUARD (2026-08-25): archiving used to be this one update and nothing else — no
           enrolment ended, no parent told, no provider account closed. A provider archived
           mid-roster left their children still `enrolled` at a closed centre with working
           parent logins and silence. permanentDeleteCentre has always refused to run while
           children remain; archive simply never used the same check.

           Only ENROLLED children block it. A centre whose children have all been withdrawn
           or transferred is exactly what archive is for. */
        $blocking = DB::table('children')
            ->join('families', 'families.id', '=', 'children.family_id')
            ->where('families.centre_id', $centreId)
            ->where('children.enrollment_status', 'enrolled')
            ->whereNull('children.deleted_at')
            ->select('children.first_name', 'children.last_name', 'children.preferred_name')
            ->get();

        if ($blocking->isNotEmpty()) {
            $names = $blocking->map(fn ($c) => trim(($c->preferred_name ?: $c->first_name).' '.($c->last_name ?? '')))->all();
            return response()->json([
                'message' => $blocking->count().' '.($blocking->count() === 1 ? 'child is' : 'children are')
                    .' still enrolled here. Transfer or withdraw them first — archiving now would leave '
                    .($blocking->count() === 1 ? 'them' : 'them').' enrolled at a closed centre.',
                'enrolled_children' => $names,
                'count' => $blocking->count(),
            ], 422);
        }

        $links = null;
        DB::transaction(function () use ($centreId, &$links) {
            DB::table('centres')->where('id', $centreId)->update(['deleted_at' => now(), 'status' => 'closed']);
            $links = $this->closeCentreLinks($centreId);
        });
        $this->audit($request->user()->id, 'centre.archived', 'centre', $centreId, [
            'name' => $centre->name ?? null,
            'closure' => $links,
        ]);
        return response()->json(array_filter([
            'message' => 'Centre archived',
            'closure' => $links,
            'warning' => $this->familiesStillOpenNote($links),
        ], fn ($v) => $v !== null));
    }

    public function restoreCentre(Request $request, int $centreId): JsonResponse
    {
        $centre = DB::table('centres')->where('id', $centreId)->whereNotNull('deleted_at')->first();
        if (!$centre || !$this->canManageCentre($request, $centre)) {
            return response()->json(['message' => 'Archived centre not found'], 404);
        }
        if ($capped = \App\Support\CentreCap::refusal((int) $centre->agency_id)) return $capped;   // a restored centre counts again (2026-11-26)
        DB::table('centres')->where('id', $centreId)->update(['deleted_at' => null, 'status' => 'active']);
        $this->audit($request->user()->id, 'centre.restored', 'centre', $centreId, []);
        return response()->json(['message' => 'Centre restored']);
    }

    public function permanentDeleteCentre(Request $request, int $centreId): JsonResponse
    {
        $centre = DB::table('centres')->where('id', $centreId)->first(); // includes archived
        if (!$centre || !$this->canManageCentre($request, $centre)) {
            return response()->json(['message' => 'Centre not found'], 404);
        }
        // Guard: never permanently destroy a centre that still has children.
        $hasKids = DB::table('children')
            ->join('families', 'families.id', '=', 'children.family_id')
            ->where('families.centre_id', $centreId)
            ->whereNull('children.deleted_at')
            ->exists();
        if ($hasKids) {
            return response()->json(['message' => 'This centre still has children — archive it instead, or remove the children first.'], 422);
        }
        DB::table('centres')->where('id', $centreId)->delete();
        $this->audit($request->user()->id, 'centre.deleted', 'centre', $centreId, ['name' => $centre->name ?? null]);
        return response()->json(['message' => 'Centre permanently deleted']);
    }

    // ════════════════════════════════════════════════════════════════
    //   AUDIT LOG VIEWER — v22p39
    // ════════════════════════════════════════════════════════════════

    /**
     * GET /api/v1/admin/audit-logs
     *
     * Filterable, paginated audit-log viewer for agency admins. Each row
     * is enriched with the actor's name / email so the UI doesn't need
     * separate lookups.
     *
     * Scope: by default returns logs where the actor's role_assignment OR
     * the entity itself is within the caller's agency. platform_admin sees
     * every row across the platform.
     *
     * Query params:
     *   entity_type — filter to one type (user, centre, agency, invoice, ...)
     *   action      — filter to a single action (user.created, ...)
     *   user_id     — filter to events by this actor
     *   since       — ISO datetime, lower bound on created_at
     *   until       — ISO datetime, upper bound on created_at
     *   q           — free-text match on action or payload
     *   limit       — page size (default 50, max 200)
     *   offset      — pagination offset
     */
    /**
     * ONE ROW AS THE AUDIT LOG SHOWS IT (2026-12-02): the subject, sentence, record name, summary and details. The
     * screen (auditLogs) and the watcher (kt:audit-vague) both use this, so "vague" means what a reader sees.
     * Set the reader's agency first (auditReader).
     */
    public function presentAuditRow(object $r, ?string $auditTz): object
    {
        /* WHICH ONE (2026-12-02, "read a help article - but which article?"): rows written before the subject was
           recorded get it now from their own path, named only if the record is this row's agency's
           (App\Support\AuditSubject). AuditNarrator then shows "Read a help article: Audit log". */
        try {
            $__p = json_decode((string) $r->payload, true);
            if (is_array($__p) && empty($__p['subject']) && ! empty($__p['path']) && ! empty($__p['method'])) {
                $__s = \App\Support\AuditSubject::forPath((string) $__p['method'], (string) $__p['path'], $r->agency_id !== null ? (int) $r->agency_id : null);
                if (($__s === null || $__s === '') && is_array($__p['input'] ?? null)) {
                    $__s = \App\Support\AuditSubject::fromBody($__p['input'], $r->agency_id !== null ? (int) $r->agency_id : null);
                }
                if ($__s !== null && $__s !== '') { $__p['subject'] = $__s; $r->payload = json_encode($__p); }
            }
        } catch (\Throwable $e) {
        }
        // Plain words for every row, raw request lines included (App\Support\AuditLabels).
        $r->action_label = $this->humanizeAuditAction($r->action, $r->payload);
        // "childId" / "u" (route parameter names) -> the record kind, so names resolve.
        $r->entity_type  = \App\Support\AuditLabels::entityType($r->entity_type);
        $r->entity_name  = $this->describeAuditEntity($r->entity_type, $r->entity_id ? (int) $r->entity_id : null, $r->payload);
        $__pl = json_decode((string) $r->payload, true);
        $r->summary      = \App\Support\AuditDescriber::describe((string) $r->action, is_array($__pl) ? $__pl : [], $auditTz)
            ?? $this->summarizeAuditPayload($r->payload, $auditTz);
        // Every recorded field in words, for the detail popup (it used to print the raw JSON).
        $r->details      = $this->auditDetails($r->payload, $auditTz);
        // An IP address tells an auditor nothing. Where it came from does.
        // cache-only: warm() above resolved the whole page in one call. If that
        // failed, show the IP rather than making a blocking lookup per row.
        $r->location     = \App\Support\GeoIp::locate($r->ip_address, true);
        $r->payload      = $this->trimAuditPayloadBlobs($r->payload);
        return $r;
    }

    /** Whose log is being read: which agency's records may be named (null + platform = the platform tab). */
    public function auditReader(?int $agencyId, bool $platform): void
    {
        $this->auditRefAgencyId = $agencyId;
        $this->auditRefPlatform = $platform;
        $this->auditRefCache = [];
    }

    /** "post:api/v1/admin/centres" → "Created · admin › centres"; "user.deleted" → "User deleted". */
    private function humanizeAuditAction(?string $action, ?string $payload = null): string
    {
        /* THE CATALOGUE FIRST (2026-10-20): a sentence per API route, so no row reads as a
           URL. Anything it does not cover (named events) falls through to the rules below. */
        try {
            $decoded = $payload ? json_decode($payload, true) : null;
            $label = \App\Support\AuditLabels::label((string) $action, is_array($decoded) ? $decoded : null);
            if ($label !== null) {
                return $label;
            }
        } catch (\Throwable $e) {
        }
        $action = (string) $action;
        $failed = str_contains($action, '[fail]');
        $action = trim(str_replace('[fail]', '', $action));
        if (preg_match('#^(post|put|patch|delete):(.+)$#', $action, $m)) {
            $verb = ['post' => 'Created', 'put' => 'Updated', 'patch' => 'Updated', 'delete' => 'Deleted'][$m[1]] ?? ucfirst($m[1]);
            $path = preg_replace('#^api/v1/#', '', $m[2]);

            // Drop the record ids from the path. They read as noise ("managed-forms
            // › 9 › sign") and the record they point at is already named in the
            // "What" column, resolved to a real name.
            $segments = array_values(array_filter(explode('/', $path), function ($s) {
                return $s !== '' && ! ctype_digit($s);
            }));

            // A trailing verb segment IS the action — "…/9/sign" is a signature, not
            // the creation of something called "sign".
            static $tailVerbs = [
                'sign' => 'Signed', 'draft' => 'Saved a draft of', 'resend' => 'Resent',
                'send' => 'Sent', 'promote' => 'Promoted', 'decline' => 'Declined',
                'remind' => 'Sent a reminder for', 'approve' => 'Approved', 'reject' => 'Rejected',
                'restore' => 'Restored', 'archive' => 'Archived', 'suspend' => 'Suspended',
                'resume' => 'Resumed', 'cancel' => 'Cancelled', 'submit' => 'Submitted',
                'clock-in' => 'Clocked in', 'clock-out' => 'Clocked out', 'react' => 'Reacted to',
                'mark-read' => 'Marked read', 'typing' => 'Typing in', 'nudge' => 'Nudged',
            ];
            // Friendly names for the resources themselves.
            static $resources = [
                'managed-forms' => 'a form', 'photos' => 'a photo', 'care' => 'a care record',
                'logs' => 'a daily-care log', 'children' => 'a child record',
                'families' => 'a family', 'users' => 'a user', 'centres' => 'a centre',
                'rooms' => 'a room', 'invoices' => 'an invoice', 'payments' => 'a payment',
                'announcements' => 'an announcement', 'observations' => 'an observation',
                'incidents' => 'an incident report', 'chats' => 'a chat message',
                'team-threads' => 'a staff message', 'awards' => 'an award',
                'lesson-plans' => 'a lesson plan', 'documents' => 'a document',
                'withdrawals' => 'a withdrawal request', 'tasks' => 'a task',
                'inspection-forms' => 'an inspection form', 'agreements' => 'an agreement',
                'attendance' => 'attendance', 'time-punches' => 'a time punch',
            ];

            $tail = end($segments);
            if ($tail !== false && isset($tailVerbs[$tail])) {
                array_pop($segments);
                $what = null;
                foreach (array_reverse($segments) as $seg) {
                    if (isset($resources[$seg])) { $what = $resources[$seg]; break; }
                }
                $label = $tailVerbs[$tail] . ($what ? ' ' . $what : '');
                return $label . ($failed ? ' (failed)' : '');
            }

            // Otherwise: verb + the most specific resource we recognise.
            $what = null;
            foreach (array_reverse($segments) as $seg) {
                if (isset($resources[$seg])) { $what = $resources[$seg]; break; }
            }
            if ($what !== null) return $verb . ' ' . $what . ($failed ? ' (failed)' : '');

            $pretty = trim(str_replace(['/', '-'], [' › ', ' '], implode('/', $segments)));
            return $verb . ' · ' . $pretty . ($failed ? '  (failed)' : '');
        }
        // Named events have a written sentence (2026-10-21): "Could not start onboarding",
        // not "Onboarding failed"; "Took a headcount", not "Headcount taken".
        $written = \App\Support\AuditNarrator::verbFor($action);
        if ($written !== null) {
            return $written . ($failed ? ' (failed)' : '');
        }
        return ucfirst(str_replace(['.', '_'], ' ', $action)) . ($failed ? ' (failed)' : '');
    }

    /** Human name for the entity an audit row touched (payload first, then a live lookup). */
    private function describeAuditEntity(?string $type, ?int $id, ?string $payload): ?string
    {
        $data = $payload ? (json_decode($payload, true) ?: []) : [];
        // Some older rows hold a JSON STRING ("email: x"), not an object (ticket #162).
        $data = is_array($data) ? $data : [];
        $input = is_array($data['input'] ?? null) ? $data['input'] : [];
        /* `to` is a list on most mail rows (email.suppressed, push) - it was skipped as
           not-a-string, so "What" sat empty and Details read "to: 1 entry" (2026-10-21). */
        $to = $data['to'] ?? null;
        if (is_array($to)) {
            $to = implode(', ', array_values(array_filter(array_map(
                fn ($x) => is_string($x) ? $x : (is_array($x) ? (string) ($x['email'] ?? $x['address'] ?? '') : ''), $to))));
        }
        $fromPayload = $data['name'] ?? $data['email'] ?? ($to !== '' ? $to : null) ?? $data['account'] ?? $data['title'] ?? $data['file'] ?? $data['file_name']
            ?? ($input['name'] ?? $input['email'] ?? $input['family_name'] ?? $input['title'] ?? null);
        if (is_string($fromPayload) && trim($fromPayload) !== '') {
            /* THE ENTITY COLUMN NAMES ONE THING, NOT A DISTRIBUTION LIST (2026-09-18).

               Anthony: "the audit table where the entity column is now much wider and has
               changed as to how it was prior."

               `to` on an email.sent row is the recipients JOINED WITH COMMAS, and a batch
               send puts all four addresses in one string:

                 mr.anthonyhosein@gmail.com, integration+ilearn@kiddietrac.com,
                 info@ilearnhcc.com, lloy_king@ilearnhcc.com

               106 characters with no break except the commas. The audit table lays out
               auto, so one row like that sets the width of the whole column and squeezes
               every other one — measured at 319px on iLearn against 187px on an agency
               with no batch sends in view.

               Name the first recipient and COUNT the rest. Nothing is lost: the full list
               is in the payload, which the detail modal prints in full when the row is
               clicked. */
            $name = trim($fromPayload);
            if (str_contains($name, ',')) {
                $parts = array_values(array_filter(array_map('trim', explode(',', $name)), fn ($x) => $x !== ''));
                if (count($parts) > 1) {
                    return $parts[0] . ' +' . (count($parts) - 1) . ' more';
                }
            }

            /* And a single value can still be long — a subject line, a pasted note. The
               column is a label, so bound it here too rather than relying on the browser. */
            return mb_strlen($name) > 72 ? mb_substr($name, 0, 72) . '…' : $name;
        }
        // The middleware derives entity_type from the URL, which frequently yields
        // junk like "id" (from ".../managed-forms/9/sign") — so the record was never
        // looked up and the "What" column sat empty. When the type is unusable, take
        // the resource segment that PRECEDES the id in the recorded path instead.
        if ($id && (! $type || in_array(strtolower((string) $type), ['id', 'ids', ''], true))) {
            $path = (string) ($data['path'] ?? '');
            if ($path !== '') {
                $segs = array_values(array_filter(explode('/', $path), fn ($s) => $s !== ''));
                foreach ($segs as $i => $seg) {
                    if (ctype_digit($seg) && (int) $seg === $id && $i > 0) { $type = $segs[$i - 1]; break; }
                }
            }
        }
        if (! $type || ! $id) {
            return $this->auditEntityFromRefs($data, $input);
        }
        $map = ['users' => 'user', 'user' => 'user', 'agencies' => 'agency', 'agency' => 'agency', 'centres' => 'centre', 'centre' => 'centre', 'children' => 'child', 'child' => 'child', 'families' => 'family', 'family' => 'family', 'rooms' => 'room', 'room' => 'room',
            'managed-forms' => 'managed_form', 'managed_forms' => 'managed_form'];
        $t = $map[strtolower($type)] ?? strtolower($type);
        try {
            switch ($t) {
                case 'user':
                    $r = DB::table('users')->where('id', $id)->first(['first_name', 'last_name', 'email']);
                    if (! $r) return null;
                    $n = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? ''));
                    return $n !== '' ? $n : $r->email;
                case 'agency': return DB::table('agencies')->where('id', $id)->value('name') ?: null;
                case 'centre': return DB::table('centres')->where('id', $id)->value('name') ?: null;
                case 'family': return DB::table('families')->where('id', $id)->value('family_name') ?: null;
                case 'child':
                    $r = DB::table('children')->where('id', $id)->first(['first_name', 'last_name']);
                    return $r ? (trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: null) : null;
                case 'room': return DB::table('rooms')->where('id', $id)->value('name') ?: null;
                case 'managed_form':
                    return \Illuminate\Support\Facades\Schema::hasTable('managed_forms')
                        ? (DB::table('managed_forms')->where('id', $id)->value('title') ?: null)
                        : null;
            }
            /* ANY RECORD, NOT TWELVE KINDS (2026-12-02 sweep): "walkie_transmission #6", "support_ticket #406",
               "headcount #91" named nothing. App\Support\AuditSubject names it from its own table, only when it is
               proven to be this reader's agency's (the platform tab may name anything). */
            if ($this->auditRefPlatform || $this->auditRefAgencyId) {
                $n = \App\Support\AuditSubject::forEntity($t, $id, $this->auditRefPlatform ? null : $this->auditRefAgencyId);
                if ($n !== null && $n !== '') return $n;
            }
        } catch (\Throwable $e) {
        }
        return $this->auditEntityFromRefs($data, $input);
    }

    /**
     * "What" from the ids a row carries in its body (2026-10-21): a care log for three
     * children, a photo, a clock-in at a centre. Those names were already in Details but
     * the What column sat empty. Resolved through resolveAuditRef(), so the same agency
     * scoping applies - a name outside the reader's agency is never printed.
     */
    private function auditEntityFromRefs(array $data, array $input): ?string
    {
        foreach (['child_ids', 'child_id', 'children', 'family_id', 'guardian_id', 'user_id', 'educator_id',
                  'target_user_id', 'room_id', 'centre_id'] as $k) {
            foreach ([$input, $data] as $src) {
                if (! array_key_exists($k, $src) || $src[$k] === null || $src[$k] === '' || $src[$k] === []) {
                    continue;
                }
                $ref = $this->resolveAuditRef($k, $src[$k]);
                if ($ref !== null && str_contains($ref, ': ')) {
                    return explode(': ', $ref, 2)[1];
                }
            }
        }
        foreach (['centre', 'room', 'child', 'person'] as $k) {
            if (isset($data[$k]) && is_string($data[$k]) && trim($data[$k]) !== '') {
                return trim($data[$k]);
            }
        }

        return null;
    }

    /** Short human summary of what changed, drawn from the audit payload. */
    private function summarizeAuditPayload(?string $payload, ?string $tz = null): ?string
    {
        $data = $payload ? (json_decode($payload, true) ?: []) : [];
        if (! is_array($data)) return null;
        // Any controller can supply a ready-made, human-readable summary in its audit
        // payload — prefer it verbatim (e.g. "Anthony Hosein clocked IN at Sunny
        // Meadows · shift 6h 12m"). This is how per-event detail is surfaced cleanly.
        if (isset($data['summary']) && is_string($data['summary']) && $data['summary'] !== '') {
            return $data['summary'];
        }
        $bits = [];
        if (isset($data['status']) && ((int) $data['status'] < 200 || (int) $data['status'] >= 300)) {
            /* Why it failed, in words (2026-10-21) - "HTTP 403" told an administrator nothing. */
            $code = (int) $data['status'];
            $bits[] = match (true) {
                $code === 401 => 'Refused: they were signed out',
                $code === 403 => 'Refused: their role is not allowed to open this',
                $code === 404 => 'Refused: the record or page does not exist',
                $code === 409 => 'Refused: it clashed with a change made at the same time',
                $code === 419 => 'Refused: the page had expired',
                $code === 422 || $code === 400 => 'Refused: some details were missing or not valid',
                $code === 429 => 'Refused: too many attempts in a short time',
                $code >= 500 => 'Failed: a server error on our side (' . $code . ')',
                default => 'Refused (' . $code . ')',
            };
        }
        foreach (['to', 'cc', 'bcc'] as $__k) {
            if (isset($data[$__k]) && is_array($data[$__k]) && $data[$__k]) {
                $__list = array_values(array_filter(array_map(fn ($x) => is_string($x) ? $x : (is_array($x) ? (string) ($x['email'] ?? '') : ''), $data[$__k])));
                if ($__list) {
                    $data[$__k] = implode(', ', array_slice($__list, 0, 3)) . (count($__list) > 3 ? ' +' . (count($__list) - 3) . ' more' : '');
                }
            }
        }
        $input = is_array($data['input'] ?? null) ? $data['input'] : (isset($data['method']) ? [] : $data);
        $skip = ['method', 'path', 'status', 'input', 'active_agency_id', 'fields', 'user_agent', 'ip_address'];
        // Uploaded blobs and data: URLs (signatures, files, logos). Their VALUE is
        // meaningless to a reader and megabytes long — say that one was included.
        $blobKeys = ['signature', 'file', 'filled_file', 'photo', 'video', 'attachment', 'brand_logo_url', 'avatar', 'image'];
        $fields = [];
        foreach ($input as $k => $v) {
            if (in_array($k, $skip, true) || $v === '' || $v === null || $v === []) continue;
            /* Bookkeeping, not detail (2026-10-20): row ids, the actor's own id (the "Who"
               column already names them), a child's name repeated next to the child, and
               flags that are only interesting when true. */
            if (in_array($k, ['event_id', 'by_user_id', 'actor_kind', 'pattern_id', 'enrolment_id', 'signoff_id', 'conversation_id', 'message_id'], true)) continue;
            if ($k === 'on_behalf' && ! $v) continue;
            if ($k === 'child_name' && (isset($input['child_id']) || isset($input['child']))) continue;
            if ($k === 'by_name') { $fields[] = 'by: ' . (string) $v; if (count($fields) >= 6) break; continue; }

            // Resolve id references to the actual record's NAME so an auditor reads
            // "child: Aria Hosein" instead of "child_id: 6" — singly or as a list.
            $ref = $this->resolveAuditRef((string) $k, $v);
            if ($ref !== null) { $fields[] = $ref; if (count($fields) >= 6) break; continue; }
            [$skipIt, $v] = $this->auditRawValue((string) $k, $v);
            if ($skipIt) continue;

            $label = $this->auditFieldLabel((string) $k);

            if (in_array(strtolower((string) $k), $blobKeys, true)
                || (is_string($v) && str_starts_with($v, 'data:'))) {
                $fields[] = $label . ': (attached)';
                if (count($fields) >= 6) break;
                continue;
            }

            if (! is_scalar($v)) {
                // Nested structures (e.g. a form's field_values): say how much, not what.
                if (is_array($v)) { $fields[] = $label . ': ' . count($v) . ' ' . (count($v) === 1 ? 'entry' : 'entries'); if (count($fields) >= 6) break; }
                continue;
            }

            // Timestamps in the AGENCY's timezone, matching the "When" column.
            $ts = $this->formatAuditTs($v, $tz);
            if ($ts !== null) { $fields[] = $label . ': ' . $ts; if (count($fields) >= 6) break; continue; }

            $val = is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v;
            // check_in -> check in: a code value read as words.
            if (preg_match('/^[a-z]+(_[a-z]+)+$/', $val)) $val = str_replace('_', ' ', $val);
            if (mb_strlen($val) > 60) $val = mb_substr($val, 0, 60) . '…';
            $fields[] = $label . ': ' . $val;
            if (count($fields) >= 6) break;
        }
        if (isset($data['fields']) && is_array($data['fields'])) {
            $fields = array_merge($fields, array_map('strval', array_slice($data['fields'], 0, 6)));
        }
        if ($fields) $bits[] = implode(', ', $fields);
        return $bits ? implode(' · ', $bits) : null;
    }

    /**
     * Everything a row recorded, as [label, value] pairs a person can read (2026-10-31). The detail popup showed the
     * raw payload JSON; this is the same data with ids resolved to names, times in the agency's zone and codes in
     * words. Bookkeeping keys are left out.
     */
    private function auditDetails(?string $payload, ?string $tz = null): array
    {
        $data = $payload ? (json_decode($payload, true) ?: []) : [];
        if (! is_array($data)) return [];
        $src = $data;
        if (is_array($data['input'] ?? null)) { $src = $data['input'] + array_diff_key($data, ['input' => 1]); }
        $skip = ['summary', 'method', 'path', 'input', 'active_agency_id', 'user_agent', 'ip_address', 'to_user', 'route', 'ms',
            'event_id', 'by_user_id', 'pattern_id', 'enrolment_id', 'signoff_id', 'conversation_id', 'message_id', 'mailer'];
        $out = [];
        foreach ($src as $k => $v) {
            if (in_array($k, $skip, true) || $v === '' || $v === null || $v === []) continue;
            $ref = $this->resolveAuditRef((string) $k, $v);
            if ($ref !== null) { [$l, $val] = array_pad(explode(': ', $ref, 2), 2, ''); $out[] = [ucfirst($l), $val]; continue; }
            [$skipIt, $v] = $this->auditRawValue((string) $k, $v);
            if ($skipIt) continue;
            $label = ucfirst($this->auditFieldLabel((string) $k));
            if (is_string($v) && str_starts_with($v, 'data:')) { $out[] = [$label, '(attached file)']; continue; }
            if (is_bool($v)) { $out[] = [$label, $v ? 'Yes' : 'No']; continue; }
            if (is_array($v)) {
                if (array_is_list($v)) {
                    $items = array_map(fn ($x) => is_scalar($x) ? (string) $x : (is_array($x) ? (string) ($x['name'] ?? $x['email'] ?? (count($x) . ' fields')) : ''), $v);
                    $out[] = [$label, mb_substr(implode(', ', array_filter($items)), 0, 400)];
                } else {
                    $bits = [];
                    foreach ($v as $kk => $vv) {
                        if (is_array($vv)) { $vv = array_is_list($vv) ? implode(', ', array_map('strval', array_filter($vv, 'is_scalar'))) : (isset($vv['from']) || isset($vv['to']) ? (json_encode($vv['from'] ?? null) . ' → ' . json_encode($vv['to'] ?? null)) : count($vv) . ' fields'); }
                        if ($vv === null || $vv === '') continue;
                        $bits[] = $this->auditFieldLabel((string) $kk) . ': ' . (is_bool($vv) ? ($vv ? 'yes' : 'no') : (string) $vv);
                    }
                    $out[] = [$label, mb_substr(implode(' · ', $bits), 0, 400)];
                }
                continue;
            }
            $ts = $this->formatAuditTs($v, $tz);
            if ($ts !== null) { $out[] = [$label, $ts]; continue; }
            $val = (string) $v;
            // A browser's user-agent string -> "Chrome on Windows".
            if (str_contains($val, 'Mozilla/') || str_contains($val, 'AppleWebKit')) {
                $out[] = [$label, \App\Support\AuditDescriber::device($val)];
                continue;
            }
            // Codes a person would not recognise, in words.
            $codes = ['fcm' => 'Phone app', 'webpush' => 'Web browser', 'agency_router' => 'Agency mail', 'graph' => 'Microsoft 365 mail',
                'telnyx' => 'Telnyx (texts)', 'twilio' => 'Twilio (texts)', 'web-demo' => 'Website demo phone', 'ilearn' => 'iLearn',
                'web' => 'Web browser', 'android' => 'Android app', 'ios' => 'iPhone app'];
            if (isset($codes[$val])) {
                $val = $codes[$val];
            } elseif (preg_match('/^#([a-z0-9-]+)/', $val, $mm)) {
                $val = ucfirst(str_replace('-', ' ', $mm[1])) . ' screen';
            } elseif (preg_match('/^[a-z]+(_[a-z]+)+$/', $val)) {
                $val = str_replace('_', ' ', $val);
            }
            $out[] = [$label, mb_substr($val, 0, 400)];
            if (count($out) >= 40) break;
        }
        return $out;
    }

    /** Per-request cache of resolved id→name lookups so the audit list isn't N+1 heavy. */
    private array $auditRefCache = [];

    /* The agency whose audit log is being READ. Names are resolved only for records
       inside it - see auditRefName(). Null means "not established", which resolves
       nothing at all rather than everything. */
    private ?int $auditRefAgencyId = null;

    /* The super admin's Platform tab (2026-10-21): rows that belong to no agency, read by
       the one role that may see every agency. Without this every id on that tab stayed a
       number, because the resolver above is pinned to the agency switched into. */
    private bool $auditRefPlatform = false;

    /**
     * If a payload key is a reference to another record (child_id, family_id,
     * user_id, centre_id, agency_id, assigned_to, …), return a readable
     * "label: Name" string instead of "key: 6". Returns null for non-reference
     * fields so the caller prints them normally.
     */
    private function resolveAuditRef(string $key, $value): ?string
    {
        $k = strtolower($key);
        $spec = $this->auditRefSpec($k);
        if ($spec === null) return null;

        // PLURAL / LIST forms: child_ids arrives as a real array, a JSON string
        // ("[59]" — that is how the photo upload posts it) or a comma list. These
        // used to fall straight through to the generic branch, which printed the
        // literal "child_ids: [59]" an auditor cannot read. Resolve every id.
        $ids = $this->auditRefIds($value);
        if (count($ids) > 1 || (count($ids) === 1 && ! is_scalar($value)) || (is_string($value) && preg_match('/^\s*[\[,]/', $value))) {
            $names = [];
            foreach (array_slice($ids, 0, 6) as $one) {
                $n = $this->auditRefName($spec[1], $one);
                if ($n !== null) $names[] = $n;
            }
            if (! $names) return null;
            $label = count($ids) > 1 ? $this->auditRefPlural($spec[0]) : $spec[0];
            $more = count($ids) > count($names) ? ' +' . (count($ids) - count($names)) . ' more' : '';
            return $label . ': ' . implode(', ', $names) . $more;
        }

        if (! is_scalar($value)) return null;
        $id = (int) $value;
        if ((string) $id !== (string) $value || $id <= 0) return null;   // only plain positive ids
        $name = $this->auditRefName($spec[1], $id);
        return $name !== null ? ($spec[0] . ': ' . $name) : null;
    }

    /**
     * What is left of a field once names could not be resolved (2026-11-02 audit sweep): [skip, value].
     * A bare record id ("id", "medication_id", "token_id", "upload_id") means nothing to a reader and is
     * left out; a list of ids becomes how many ("seen_ids" -> 3); a JSON string ("field_values") is read
     * as the structure it is instead of printed as {"sap_provider":...}.
     */
    private function auditRawValue(string $key, $v): array
    {
        $k = strtolower($key);
        if (preg_match('/(^|_)ids$/', $k)) {
            $n = count($this->auditRefIds($v));
            return $n > 0 ? [false, $n] : [true, $v];
        }
        if ($k === 'id' || preg_match('/_id$/', $k)) {
            return [true, $v];
        }
        // A list of bare ids under another name ("participants": [1214, 1198, ...]) or of records -> how many.
        if (is_array($v) && $v && array_is_list($v)) {
            $allIds = count(array_filter($v, fn ($x) => is_int($x) || (is_string($x) && ctype_digit($x)))) === count($v);
            $records = count(array_filter($v, fn ($x) => is_array($x) && ! isset($x['name']) && ! isset($x['email']))) === count($v);
            if ($allIds || $records) return [false, count($v)];
        }
        if (is_string($v) && $v !== '' && ($v[0] === '{' || $v[0] === '[')) {
            $d = json_decode($v, true);
            if (is_array($d)) return [false, $d];
        }
        return [false, $v];
    }

    /** key → [display label, lookup table], singular or plural (child_id / child_ids). */
    private function auditRefSpec(string $k): ?array
    {
        $k = preg_replace('/_ids$/', '_id', $k);   // child_ids → child_id
        static $userKeys = ['user_id', 'assigned_to', 'assigned_by', 'guardian_id', 'educator_id',
            'home_visitor_id', 'staff_id', 'target_user_id', 'impersonated_user_id', 'created_by',
            'updated_by', 'reviewer_id', 'signer_id', 'recipient_id', 'actor_id'];
        if (in_array($k, $userKeys, true)) return [$this->auditRefLabel($k), 'users'];
        if (in_array($k, ['child_id', 'children_id'], true)) return ['child', 'children'];
        if ($k === 'family_id') return ['family', 'families'];
        if ($k === 'centre_id') return ['centre', 'centres'];
        if ($k === 'agency_id') return ['agency', 'agencies'];
        if ($k === 'room_id')   return ['room', 'rooms'];
        return null;
    }

    /** "children" from "child", "families" from "family" — for id LISTS. */
    private function auditRefPlural(string $label): string
    {
        static $map = ['child' => 'children', 'family' => 'families', 'centre' => 'centres',
            'agency' => 'agencies', 'room' => 'rooms', 'user' => 'users', 'parent' => 'parents',
            'educator' => 'educators', 'staff' => 'staff'];
        return $map[$label] ?? $label . 's';
    }

    /** Every positive id inside a scalar, JSON-encoded array, real array or CSV. */
    private function auditRefIds($value): array
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $v) if (is_scalar($v) && (int) $v > 0) $out[] = (int) $v;
            return array_values(array_unique($out));
        }
        if (! is_scalar($value)) return [];
        $s = trim((string) $value);
        if ($s === '') return [];
        if ($s[0] === '[' || $s[0] === '{') {
            $decoded = json_decode($s, true);
            if (is_array($decoded)) return $this->auditRefIds($decoded);
        }
        if (str_contains($s, ',')) {
            $out = [];
            foreach (explode(',', $s) as $part) {
                $part = trim($part);
                if ($part !== '' && ctype_digit($part) && (int) $part > 0) $out[] = (int) $part;
            }
            return array_values(array_unique($out));
        }
        return ctype_digit($s) && (int) $s > 0 ? [(int) $s] : [];
    }

    /**
     * Replace embedded blobs in the payload we RETURN (never in the stored row) with
     * a short marker. A single signature is ~40 KB of base64 that pushes the real
     * fields off the screen and makes the detail view unreadable — and 50 of them in
     * one response is megabytes over the wire for data nobody can interpret.
     */
    private function trimAuditPayloadBlobs(?string $payload): ?string
    {
        if ($payload === null || $payload === '') return $payload;
        if (strlen($payload) < 400 && ! str_contains($payload, 'data:')) return $payload;
        $data = json_decode($payload, true);
        if (! is_array($data)) {
            return strlen($payload) > 4000 ? substr($payload, 0, 4000).'… (truncated)' : $payload;
        }
        $walk = function ($node) use (&$walk) {
            if (is_array($node)) {
                $out = [];
                foreach ($node as $k => $v) $out[$k] = $walk($v);
                return $out;
            }
            if (is_string($node)) {
                if (str_starts_with($node, 'data:')) {
                    $kind = explode(';', substr($node, 5))[0] ?: 'file';
                    return '('.$kind.', '.number_format(strlen($node) / 1024, 0).' KB — not shown)';
                }
                if (strlen($node) > 600) return substr($node, 0, 600).'… (truncated)';
            }
            return $node;
        };
        return json_encode($walk($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Render a timestamp found inside an audit payload in the AGENCY's timezone.
     *
     * Clients post these as UTC ISO strings ("2026-08-12T11:50:00.000Z"), and the
     * log printed them verbatim — so a care log entered at 7:50 a.m. Eastern read
     * as 11:50, disagreeing with the very same event's "When" column right beside
     * it. Every displayed time in the portal is agency-local; this is no exception.
     */
    private function formatAuditTs($value, ?string $tz): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) return null;
        $s = trim((string) $value);
        if ($s === '') return null;
        // ISO-8601 (with or without a zone) or a MySQL datetime; a bare date too.
        if (! preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/', $s)) return null;
        try {
            $dateOnly = ! str_contains($s, ':');
            // No zone marker on a datetime means UTC here (that is how the server stores).
            $hasZone = (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $s);
            $c = \Carbon\Carbon::parse($s, $hasZone || $dateOnly ? null : 'UTC');
            if ($dateOnly) return $c->format('M j, Y');
            return $c->setTimezone($tz ?: 'UTC')->format('M j, Y, g:i a');
        } catch (\Throwable $e) { return null; }
    }

    /**
     * Readable label for a payload field. Raw request keys are developer names —
     * "log_type", "occurred_at", "week_starting" — and an audit trail is read by
     * administrators and auditors, not by the people who chose the column names.
     */
    private function auditFieldLabel(string $key): string
    {
        static $map = [
            'log_type' => 'type', 'occurred_at' => 'occurred', 'ended_at' => 'ended',
            'started_at' => 'started', 'week_starting' => 'week of', 'field_values' => 'fields filled',
            'details' => 'details', 'notes' => 'notes', 'body' => 'message', 'title' => 'title',
            'full_name' => 'name', 'first_name' => 'first name', 'last_name' => 'last name',
            'agreed' => 'agreed', 'enabled' => 'enabled', 'status' => 'status',
            'audiences' => 'audiences', 'brand_primary_color' => 'brand colour',
            'brand_support_email' => 'support email', 'effective_date' => 'effective',
            'due_date' => 'due', 'amount' => 'amount', 'reason' => 'reason',
        ];
        if (isset($map[$key])) return $map[$key];
        return str_replace('_', ' ', preg_replace('/(_at|_ids)$/', '', $key));
    }

    private function auditRefLabel(string $key): string
    {
        $map = ['user_id' => 'user', 'assigned_to' => 'assigned to', 'assigned_by' => 'assigned by',
            'guardian_id' => 'parent', 'educator_id' => 'educator', 'home_visitor_id' => 'home visitor',
            'staff_id' => 'staff', 'target_user_id' => 'user', 'impersonated_user_id' => 'viewing as',
            'created_by' => 'created by', 'updated_by' => 'updated by', 'reviewer_id' => 'reviewer'];
        return $map[$key] ?? str_replace('_', ' ', preg_replace('/_id$/', '', $key));
    }

    /** Cached id→display-name lookup for the audit reference tables. */
    private function auditRefName(string $table, int $id): ?string
    {
        /* NAMES ONLY FOR RECORDS INSIDE THE AGENCY WHOSE LOG THIS IS.

           This looked every id up by primary key alone. An audit payload is written
           from whatever a request CONTAINED, so an id from another tenant lands in the
           log routinely - a mistyped filter, a stale bookmark, a refused request - and
           this then rendered that tenant's real name back into the summary. Found
           2026-09-10 while probing: an iLearn admin's own audit log displayed
           "centre: Little Explorers Academy", a Test Agency centre, because a request
           carrying centre_id=19 had been refused and logged.

           It reads as trivial - one name on one line - but it is a directory. An admin
           can issue failing requests across a range of ids and then read their own
           audit log back to harvest the name of every centre, child, family and user on
           the platform. The log is the disclosure channel, not the request.

           Scoped at THIS choke point on purpose: every entity type the narrator can
           name passes through here, so one guard covers child, family, centre, room,
           user and agency rather than six that can drift apart. Fails closed - an
           unresolvable agency names nothing, and an id outside the agency returns null,
           which makes the summary omit the clause rather than print a foreign name. */
        $agencyId = $this->auditRefAgencyId;
        $cacheKey = ($this->auditRefPlatform ? 'P' : ($agencyId ?: 0)) . ':' . $table . ':' . $id;
        if (array_key_exists($cacheKey, $this->auditRefCache)) return $this->auditRefCache[$cacheKey];
        if ($this->auditRefPlatform) {
            $name = null;
            try {
                switch ($table) {
                    case 'users':
                        $r = DB::table('users')->where('id', $id)->first(['first_name', 'last_name', 'email']);
                        if ($r) { $n = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')); $name = $n !== '' ? $n : $r->email; }
                        break;
                    case 'children':
                        $r = DB::table('children')->where('id', $id)->first(['first_name', 'last_name']);
                        if ($r) $name = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: null;
                        break;
                    case 'families': $name = DB::table('families')->where('id', $id)->value('family_name') ?: null; break;
                    case 'centres':  $name = DB::table('centres')->where('id', $id)->value('name') ?: null; break;
                    case 'agencies': $name = DB::table('agencies')->where('id', $id)->value('name') ?: null; break;
                    case 'rooms':    $name = DB::table('rooms')->where('id', $id)->value('name') ?: null; break;
                }
            } catch (\Throwable $e) { $name = null; }
            return $this->auditRefCache[$cacheKey] = $name;
        }
        if (! $agencyId) return $this->auditRefCache[$cacheKey] = null;

        $name = null;
        try {
            $centreIds = fn () => DB::table('centres')->where('agency_id', $agencyId)->pluck('id');

            switch ($table) {
                case 'users':
                    // In this agency by a role, or as a guardian of one of its families.
                    $inAgency = DB::table('role_assignments')->where('user_id', $id)
                            ->where('agency_id', $agencyId)->exists()
                        || DB::table('role_assignments')->where('user_id', $id)
                            ->whereIn('centre_id', $centreIds())->exists()
                        || DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
                            ->where('g.user_id', $id)->whereIn('f.centre_id', $centreIds())->exists();
                    if (! $inAgency) break;
                    $r = DB::table('users')->where('id', $id)->first(['first_name', 'last_name', 'email']);
                    if ($r) { $n = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')); $name = $n !== '' ? $n : $r->email; }
                    break;
                case 'children':
                    $r = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
                        ->where('ch.id', $id)->whereIn('f.centre_id', $centreIds())
                        ->first(['ch.first_name', 'ch.last_name']);
                    if ($r) $name = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: null;
                    break;
                case 'families':
                    $name = DB::table('families')->where('id', $id)
                        ->whereIn('centre_id', $centreIds())->value('family_name') ?: null;
                    break;
                case 'centres':
                    $name = DB::table('centres')->where('id', $id)
                        ->where('agency_id', $agencyId)->value('name') ?: null;
                    break;
                case 'agencies':
                    // Only the one being viewed. Naming any other is the same disclosure.
                    $name = $id === $agencyId
                        ? (DB::table('agencies')->where('id', $id)->value('name') ?: null)
                        : null;
                    break;
                case 'rooms':
                    $name = DB::table('rooms')->where('id', $id)
                        ->whereIn('centre_id', $centreIds())->value('name') ?: null;
                    break;
            }
        } catch (\Throwable $e) { $name = null; }
        return $this->auditRefCache[$cacheKey] = $name;
    }

    public function auditLogs(Request $request)
    {
        // v22p47: viewable by agency_admin AND centre_director. Agency admins see
        // the whole agency; directors see only the centre(s) they direct.
        $caller = $request->user();
        $callerRoles = DB::table('role_assignments')
            ->where('user_id', $caller->id)->where('active', true)
            ->pluck('role')->all();
        $callerIsPlatformAdmin = in_array('platform_admin', $callerRoles, true);
        $callerIsAgencyAdmin   = in_array('agency_admin', $callerRoles, true);
        $callerIsDirector      = in_array('centre_director', $callerRoles, true);
        // Auditors read the whole agency on screen, read-only (2026-11-27).
        $auditorAgency         = $this->auditorAgencyId($request);
        if ($auditorAgency) {
            $callerIsPlatformAdmin = $callerIsAgencyAdmin = $callerIsDirector = false;
        }
        if (!$callerIsPlatformAdmin && !$callerIsAgencyAdmin && !$callerIsDirector && !$auditorAgency) {
            return response()->json(['logs' => [], 'total' => 0]);
        }

        $entityType = $request->input('entity_type');
        $action     = $request->input('action');
        $userId     = (int) $request->input('user_id');
        $since      = $request->input('since');
        $until      = $request->input('until');
        $q          = trim((string) $request->input('q', ''));
        /* Which half of the split to serve. 'payments' is the Payment integrations
           tab; anything else is the main log, which now excludes those rows. One
           definition drives both, so nothing is listed twice or lost between them. */
        $channel    = strtolower(trim((string) $request->input('channel', '')));
        /* PLATFORM-LEVEL ROWS (2026-10-21). An event that belongs to no agency - a sign-in
           attempt for an account that does not exist, sales/CRM work, platform settings,
           system jobs - was written with agency_id NULL and then shown to NOBODY, super
           admin included, because this view only ever lists one agency. A super admin can
           now ask for exactly those rows; nobody else can. */
        $platformScope = strtolower(trim((string) $request->input('scope', ''))) === 'platform';
        $limit      = min(200, max(1, (int) $request->input('limit', 50)));
        $offset     = max(0, (int) $request->input('offset', 0));

        // Build agency-scoped user id list (actors who belong to this agency).
        // SECURITY (v22p96): ALWAYS scope to the active agency — a platform_admin
        // is treated as an agency_admin of whichever agency they've switched into
        // (getAgencyId resolves the X-Active-Agency-Id header), so audit logs are
        // never shown across tenants. The prior `$scopedUserIds = null` bypass
        // surfaced every agency's audit trail to platform_admins — removed.
        $scopedUserIds = null;
        $activeAgencyId = null;   // the agency this log view is scoped to
        if ($callerIsPlatformAdmin || $callerIsAgencyAdmin || $auditorAgency) {
            // Whole active agency: actors scoped by agency_id or any agency centre.
            $agencyId = $auditorAgency ?: $this->getAgencyId($request);
            if (!$agencyId && !($platformScope && $callerIsPlatformAdmin)) return response()->json(['logs' => [], 'total' => 0]);
            $activeAgencyId = $agencyId ? (int) $agencyId : null;
            $centreIds = $agencyId ? $this->getCentreIds($agencyId) : [];
            $scopedUserIds = DB::table('role_assignments')
                ->where('active', true)
                ->where(function ($x) use ($agencyId, $centreIds) {
                    $x->where('agency_id', $agencyId);
                    if (!empty($centreIds)) $x->orWhereIn('centre_id', $centreIds);
                })
                ->pluck('user_id')->unique()->values()->all();
        } else {
            // centre_director: limit to the centre(s) they actually direct.
            $centreIds = DB::table('role_assignments')
                ->where('user_id', $caller->id)->where('role', 'centre_director')
                ->where('active', true)->whereNotNull('centre_id')
                ->pluck('centre_id')->unique()->values()->all();
            $activeAgencyId = (int) (DB::table('centres')->whereIn('id', $centreIds ?: [0])->value('agency_id') ?: 0) ?: null;
            $scopedUserIds = DB::table('role_assignments')
                ->where('active', true)->whereIn('centre_id', $centreIds ?: [0])
                ->pluck('user_id')->unique()->values()->all();
        }
        // Include guardian users tied to the in-scope centres + the viewer.
        $guardianIds = DB::table('guardians as g')
            ->join('families as f', 'f.id', '=', 'g.family_id')
            ->whereIn('f.centre_id', $centreIds ?: [0])
            ->pluck('g.user_id')->all();
        $scopedUserIds = array_values(array_unique(array_merge($scopedUserIds, $guardianIds, [(int) $caller->id])));

        $base = DB::table('audit_logs as al')
            ->leftJoin('users as u', 'u.id', '=', 'al.user_id')
            /* id is the tie-break, and it is not decoration: created_at is a TIMESTAMP
                (whole seconds), and one request routinely writes several rows sharing
                the same value. Without this MySQL may return them in any order, so a
                cause can appear below its own effect — differently on each refresh. */
            ->orderByDesc('al.created_at')->orderByDesc('al.id');

        if ($platformScope && $callerIsPlatformAdmin) {
            $base->whereNull('al.agency_id');
            $scopedUserIds = null;          // no agency, so no agency membership to check
        }
        if ($scopedUserIds !== null) {
            // Primary, LEAK-PROOF filter: rows stamped with THIS agency's id only.
            // (agency_id is stamped at write time — see App\Support\AuditScope.)
            //
            // Legacy rows written before agency stamping have agency_id = NULL; for
            // those we fall back to the older actor/email scoping so historical
            // entries still appear, scoped to this agency's users. A backfill tags
            // most of them, shrinking this fallback to near-nothing.
            // STRICT tenant isolation (2026-08-11): a row is shown ONLY when it is
            // stamped with THIS agency's id (al.agency_id). The previous fallback
            // ALSO matched untagged (agency_id NULL) rows by actor user_id/email —
            // which LEAKED cross-agency entries: a platform-admin's actions in one
            // agency (or any unstamped legacy row) surfaced under every agency that
            // shared that actor. Measured: iLearn's view was 1026 rows, 764 of them
            // NOT iLearn's. Untagged legacy rows are now excluded from EVERY agency
            // view (a backfill re-tags the ones whose owning agency is knowable).
            if (! $activeAgencyId) {
                return response()->json(['logs' => [], 'total' => 0]);
            }
            $base->where('al.agency_id', $activeAgencyId);

            // DEFENCE IN DEPTH (2026-08-14). The stamp alone is not enough. A row
            // carrying the wrong agency_id — mis-stamped by an older code path, or
            // by a request whose header was trusted before that was hardened —
            // sails straight through a filter that only checks the stamp. Measured
            // on live data: of 902 rows stamped for iLearn, 56 were written by
            // someone with no role in iLearn at all.
            //
            // So a row must ALSO have been written by someone who genuinely belongs
            // to this agency (or by a platform admin, who legitimately acts inside
            // it, or by the system with no actor). Two independent conditions have
            // to agree before one tenant sees a row, which means a single bad stamp
            // can no longer leak anything.
            $platformActorIds = DB::table('role_assignments')
                ->where('role', 'platform_admin')->where('active', true)
                ->pluck('user_id')->all();
            $permittedActors = array_values(array_unique(array_merge(
                $scopedUserIds ?: [], $platformActorIds, [(int) $caller->id]
            )));
            $base->where(function ($q) use ($permittedActors) {
                $q->whereIn('al.user_id', $permittedActors ?: [0])
                  ->orWhereNull('al.user_id');          // system-generated, no actor
            });

            // Centre directors (not agency/platform admins) additionally see only
            // their own centre's actors.
            if ($callerIsDirector && ! $callerIsAgencyAdmin && ! $callerIsPlatformAdmin) {
                $base->whereIn('al.user_id', $scopedUserIds ?: [0]);
            }
        }
        if ($channel === 'payments') {
            \App\Support\PaymentAuditActions::only($base, 'al.action');
        } else {
            \App\Support\PaymentAuditActions::except($base, 'al.action');
        }
        // Older rows stored the route parameter name ("childId") - include every spelling.
        if ($entityType) $base->whereIn('al.entity_type', \App\Support\AuditLabels::entityVariants((string) $entityType));
        /* ONE FAMILY'S AUDIT LOG (wbk1201, 2026-12-01): the family record's Audit log tab - entries about the family and its
           children, inside the agency scope already applied above. */
        $familyFilter = (int) $request->input('family_id');
        if ($familyFilter > 0) {
            $kidIds = DB::table('children')->where('family_id', $familyFilter)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $base->where(function ($w) use ($familyFilter, $kidIds) {
                $w->where(fn ($s) => $s->whereIn('al.entity_type', \App\Support\AuditLabels::entityVariants('family'))->where('al.entity_id', $familyFilter));
                if ($kidIds) $w->orWhere(fn ($s) => $s->whereIn('al.entity_type', \App\Support\AuditLabels::entityVariants('child'))->whereIn('al.entity_id', $kidIds));
            });
        }
        if ($action)     $base->where('al.action', $action);
        /* "This person" means what they DID and what was done TO them (2026-10-21): an
           administrator resetting Rachel's password is an entry about Rachel. */
        if ($userId)     $base->where(function ($w) use ($userId) {
            $w->where('al.user_id', $userId)
              ->orWhere(function ($s) use ($userId) {
                  $s->whereIn('al.entity_type', \App\Support\AuditLabels::entityVariants('user'))
                    ->where('al.entity_id', $userId);
              });
        });
        if ($since)      $base->where('al.created_at', '>=', $since);
        if ($until)      $base->where('al.created_at', '<=', $until);
        /* SEARCH FINDS THE PERSON IT WAS ABOUT, NOT ONLY THE ONE WHO DID IT (2026-10-21).
           Anthony: "the reset your password for rachel didnt show up in the audit log but
           showed up in the email log". It was there - "User password reset - Rachel Blane -
           by Safia Ali" - but search matched only the actor (Safia) and the payload, so
           typing "Rachel" found nothing. Names of people, children and families this view
           may see are matched to the record the entry is filed under. Scoped to the same
           agency set as the rows themselves, so a name can never pull in another tenant. */
        $subjUsers = $subjChildren = $subjFamilies = [];
        if ($q !== '' && $scopedUserIds !== null) {
            $like = "%{$q}%";
            $subjUsers = DB::table('users')->whereIn('id', $scopedUserIds ?: [0])
                ->where(function ($w) use ($like) {
                    $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)
                      ->orWhere('email', 'like', $like)->orWhere('username', 'like', $like)
                      ->orWhereRaw("CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')) like ?", [$like]);
                })->limit(500)->pluck('id')->all();
            $subjChildren = DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')
                ->whereIn('f.centre_id', $centreIds ?: [0])
                ->where(function ($w) use ($like) {
                    $w->where('c.first_name', 'like', $like)->orWhere('c.last_name', 'like', $like)
                      ->orWhereRaw("CONCAT(COALESCE(c.first_name,''),' ',COALESCE(c.last_name,'')) like ?", [$like]);
                })->limit(500)->pluck('c.id')->all();
            $subjFamilies = DB::table('families')->whereIn('centre_id', $centreIds ?: [0])
                ->where(function ($w) use ($like) {
                    $w->where('family_name', 'like', $like)->orWhere('primary_email', 'like', $like);
                })->limit(500)->pluck('id')->all();
        }
        if ($q !== '')   $base->where(function ($x) use ($q, $subjUsers, $subjChildren, $subjFamilies) {
            foreach ([['user', $subjUsers], ['child', $subjChildren], ['family', $subjFamilies]] as [$kind, $ids]) {
                if ($ids) {
                    $x->orWhere(function ($s) use ($kind, $ids) {
                        $s->whereIn('al.entity_type', \App\Support\AuditLabels::entityVariants($kind))
                          ->whereIn('al.entity_id', $ids);
                    });
                }
            }
            $x->orWhere('al.action', 'like', "%{$q}%")
              ->orWhere('al.payload', 'like', "%{$q}%")
              ->orWhere('u.first_name', 'like', "%{$q}%")
              ->orWhere('u.last_name', 'like', "%{$q}%")
              ->orWhere('u.username', 'like', "%{$q}%")
              ->orWhere('u.email', 'like', "%{$q}%")
              ->orWhereRaw("CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) like ?", ["%{$q}%"]);
        });

        /* Counting needs no names (2026-11-10, "why when going to audit log its slow?"): the users join only matters when
           searching by a person, and it cannot change the number (users.id is unique). Without it, and with
           idx_audit_agency_action_user, the count is read from the index instead of 60k rows with their payloads. */
        $countQ = clone $base;
        if ($q === '') $countQ->joins = null;
        $countQ->orders = null;
        $total = $countQ->count('al.id');

        $rows = $base->limit($limit)->offset($offset)->get([
            'al.id', 'al.action', 'al.entity_type', 'al.entity_id',
            'al.payload', 'al.ip_address', 'al.user_agent', 'al.created_at',
            'al.user_id',
            DB::raw("COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), u.email) as actor_name"),
            'u.email as actor_email',
        ]);

        // Enrich each row: readable action, the affected entity's NAME (from
        // payload first so it survives deletes, else a live lookup), and a short
        // human summary of what changed.
        // One timezone for the whole view: the agency being audited. Times inside
        // payloads are rendered in it so they agree with the "When" column.
        $auditTz = 'UTC';
        try { $auditTz = \App\Support\AgencyTime::tz($activeAgencyId ?: null) ?: 'UTC'; } catch (\Throwable $e) {}

        /* Every address on this page in ONE request.
           locate() blocks for ~1.15 s per uncached address and the map() below calls
           it per row -- that is why this endpoint recorded 10.7 s against itself
           while its SQL runs in under 4 ms. */
        \App\Support\GeoIp::warm($rows->pluck('ip_address')->all());

        /* Establish whose audit log this is BEFORE a single row is narrated, so the
           id-to-name resolver knows which agency's records it may name. */
        $this->auditRefAgencyId = $this->getAgencyId($request);
        $this->auditRefPlatform = $platformScope && $callerIsPlatformAdmin;
        $this->auditRefCache = [];

        $rows = $rows->map(fn ($r) => $this->presentAuditRow($r, $auditTz));

        // Distinct values for the UI filter dropdowns.
        //
        // These MUST come from the agency-scoped set, NOT from $base — $base has
        // the user's filters applied, so picking an action collapsed the dropdown
        // to that single action, and a filter with no results emptied it entirely.
        // That is the "sometimes it has options, sometimes it doesn't".
        //
        // And from the rows this view can show (2026-11-10): this agency's (no agency's on the platform tab), by the same
        // actors as the list. They used to read every agency's rows by actor - 87k rows, 0.3-2 s on each open - and so
        // also named other agencies' actions. Answered from idx_audit_agency_action_user / _entity_user, cached 5 minutes.
        $optionsBase = DB::table('audit_logs as al');
        if ($platformScope && $callerIsPlatformAdmin) $optionsBase->whereNull('al.agency_id');
        elseif ($activeAgencyId) $optionsBase->where('al.agency_id', $activeAgencyId);
        else $optionsBase->whereRaw('1 = 0');
        $optionActors = null;
        if ($scopedUserIds !== null) {
            $optionActors = ($callerIsDirector && ! $callerIsAgencyAdmin && ! $callerIsPlatformAdmin) ? $scopedUserIds : ($permittedActors ?? $scopedUserIds);
            sort($optionActors);
            $optionsBase->where(function ($w) use ($optionActors) {
                $w->whereIn('al.user_id', $optionActors ?: [0])->orWhereNull('al.user_id');
            });
        }
        /* Turn the raw rows into sentences. The middleware records HTTP verbs and
           bare ids -- "post:api/v1/provider/team-threads/5/send", entity_id=5 --
           which tells a reader nothing about who was messaged or which child was
           checked out. AuditNarrator resolves those, batched per page.

           Applied at read time so the ~10,800 rows already in the table become
           readable too, and the wording can be corrected later without a migration. */
        try {
            /* Who may be NAMED on this page: everyone on the platform tab, otherwise only
               this agency's own people (plus platform admins acting inside it). */
            $__visible = $this->auditRefPlatform ? null : array_values(array_unique(array_merge(
                $scopedUserIds ?: [], $permittedActors ?? [], [(int) $caller->id])));
            $rows = \App\Support\AuditNarrator::narrate($rows, $__visible, (bool) $callerIsPlatformAdmin);
            $rows = $rows->map(function ($r) { unset($r->user_agent); return $r; });
        } catch (\Throwable $e) {
            // Unreadable beats unavailable: show the raw rows rather than nothing.
        }

        $optKey = 'kt-audit-opts:' . md5(json_encode([$activeAgencyId, $platformScope && $callerIsPlatformAdmin, $optionActors]));
        [$distinctActions, $distinctEntities] = \Illuminate\Support\Facades\Cache::remember($optKey, 300, fn () => [
            (clone $optionsBase)->select('al.action')->distinct()->orderBy('al.action')->limit(80)->pluck('al.action')->filter()->values()->all(),
            (clone $optionsBase)->select('al.entity_type')->distinct()->orderBy('al.entity_type')->limit(40)->pluck('al.entity_type')->filter()->values()->all(),
        ]);

        // v22p46: CSV export — pulls up to 5000 rows (above the 200 default)
        // so a date-range export can produce a full history slice in one shot.
        if (strtolower((string) $request->query('format', '')) === 'csv') {
            $csvRows = (clone $base)->limit(5000)->offset(0)->get([
                'al.id', 'al.action', 'al.entity_type', 'al.entity_id',
                'al.payload', 'al.ip_address', 'al.created_at', 'al.user_id',
                DB::raw("COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), u.email, 'system') as actor_name"),
                'u.email as actor_email',
            ]);
            return $this->streamCsv('audit-log', [
                'When', 'Action', 'Entity type', 'Entity ID',
                'Actor', 'Email', 'IP', 'Payload',
            ], $csvRows->map(fn ($r) => [
                $r->created_at, $r->action, $r->entity_type, $r->entity_id,
                $r->actor_name, $r->actor_email, $r->ip_address, $r->payload,
            ])->all());
        }

        return response()->json([
            'logs' => $rows,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'filters' => [
                'actions' => $distinctActions,
                'entity_types' => $distinctEntities,
            ],
        ]);
    }

    // ════════════════════════════════════════════════════════════════
    //   PRESENCE — v22p42
    // ════════════════════════════════════════════════════════════════

    /**
     * GET /api/v1/admin/presence
     *
     * Returns the list of currently-online user_ids in the agency, derived
     * from personal_access_tokens.last_used_at within the last 5 minutes.
     * Cheap proxy for 'who is in the portal right now' without needing a
     * websocket or a dedicated presence table.
     *
     * platform_admin sees everyone; agency_admin sees only their agency.
     */
    public function presence(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['online' => [], 'window_minutes' => 5]);

        $cutoff = now()->subMinutes(5);
        $base = DB::table('personal_access_tokens as t')
            ->where('t.tokenable_type', \App\Models\User::class)
            ->whereNotNull('t.last_used_at')
            ->where('t.last_used_at', '>=', $cutoff)
            ->groupBy('t.tokenable_id');

        // SECURITY (v22p96): presence is ALWAYS scoped to the active agency,
        // platform_admin included (getAgencyId resolves the switched-into agency).
        // The prior platform bypass showed every online user across all tenants.
        $centreIds = $this->getCentreIds($agencyId);
        $scoped = DB::table('role_assignments')
            ->where('active', true)
            ->where(function ($x) use ($agencyId, $centreIds) {
                $x->where('agency_id', $agencyId);
                if (!empty($centreIds)) $x->orWhereIn('centre_id', $centreIds);
            })
            ->pluck('user_id')->unique()->values()->all();
        $guardianIds = DB::table('guardians as g')
            ->join('families as f', 'f.id', '=', 'g.family_id')
            ->where(fn ($w) => $w->whereIn('f.centre_id', $centreIds ?: [0])->orWhereIn('f.id', $this->heldFamilyIds($agencyId)))   // or held on the agency waitlist (provider closed, 2026-11-24)
            ->pluck('g.user_id')->all();
        $scoped = array_values(array_unique(array_merge($scoped, $guardianIds)));
        $base->whereIn('t.tokenable_id', $scoped ?: [0]);

        $rows = $base->get(['t.tokenable_id', DB::raw('MAX(t.last_used_at) as last_seen')]);

        return response()->json([
            'online' => $rows->map(fn ($r) => [
                'user_id' => (int) $r->tokenable_id,
                'last_seen_at' => $r->last_seen,
            ])->values(),
            'window_minutes' => 5,
        ]);
    }

    // ════════════════════════════════════════════════════════════════
    //   COMPLIANCE — v22p47
    // ════════════════════════════════════════════════════════════════

    /**
     * GET /api/v1/admin/compliance
     *
     * Aggregates three of the most-asked-for compliance signals into one
     * payload so the admin dashboard can render a single 'what needs
     * attention' surface without firing N requests.
     *
     *   expired_certs[]      — staff_certifications.expires_at past or
     *                          within 30 days, joined to user + cert_type
     *   mfa_laggards[]       — agency_admin + centre_director users in this
     *                          agency without two_factor_secret set
     *   centre_ratios[]      — for every centre: licensed capacity vs
     *                          enrolled headcount and a status pill
     *
     * Scoped to the caller's agency. platform_admin sees every agency-
     * filtered slice for whichever X-Active-Agency-Id is set (same
     * pattern as the rest of AdminController).
     */
    public function compliance(Request $request): JsonResponse
    {
        // A centre director: their own centres' staff, MFA and capacity (2026-10-05).
        // An auditor: the whole agency on screen, read-only (2026-11-27).
        $auditorAgency = $this->auditorAgencyId($request);
        [$agencyId, $centreIds, $wide] = $auditorAgency
            ? [$auditorAgency, $this->getCentreIds($auditorAgency), true]
            : $this->listScope($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);

        $now = now();
        $soon = $now->copy()->addDays(30);

        // Staff users whose role is pinned to this agency or one of its centres
        $staffUserIds = DB::table('role_assignments')
            ->where('active', true)
            ->whereIn('role', ['agency_admin', 'centre_director', 'educator'])
            ->where(function ($q) use ($agencyId, $centreIds, $wide) {
                if (! $wide) { $q->whereIn('centre_id', $centreIds ?: [0]); return; }
                $q->where('agency_id', $agencyId);
                if (!empty($centreIds)) $q->orWhereIn('centre_id', $centreIds);
            })
            ->pluck('user_id')->unique()->all();

        // Expired or expiring certs
        $expiredCerts = empty($staffUserIds) ? collect() : DB::table('staff_certifications as c')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->whereIn('c.user_id', $staffUserIds)
            ->where('c.active', true)
            ->whereNotNull('c.expires_at')
            ->where('c.expires_at', '<=', $soon->toDateString())
            ->orderBy('c.expires_at')
            ->limit(200)
            ->get([
                'c.id', 'c.cert_type', 'c.certifier', 'c.issued_at', 'c.expires_at',
                'c.user_id',
                DB::raw("COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), u.email) as user_name"),
                'u.email as user_email',
                DB::raw("CASE WHEN c.expires_at < '{$now->toDateString()}' THEN 'expired' ELSE 'expiring_soon' END as status"),
            ]);

        // MFA laggards — directors + agency admins without two_factor_secret
        $mfaLaggards = empty($staffUserIds) ? collect() : DB::table('users as u')
            ->whereIn('u.id', function ($q) use ($agencyId, $centreIds, $wide) {
                $q->select('user_id')->from('role_assignments')
                    ->whereIn('role', ['agency_admin', 'centre_director'])
                    ->where('active', true)
                    ->where(function ($x) use ($agencyId, $centreIds, $wide) {
                        if (! $wide) { $x->whereIn('centre_id', $centreIds ?: [0]); return; }
                        $x->where('agency_id', $agencyId);
                        if (!empty($centreIds)) $x->orWhereIn('centre_id', $centreIds);
                    });
            })
            ->whereNull('u.two_factor_secret')
            ->whereNull('u.deleted_at')
            ->orderBy('u.first_name')
            ->limit(200)
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.email', 'u.last_login_at']);

        // Centre capacity vs enrolled
        $centreRatios = empty($centreIds) ? collect() : collect($centreIds)->map(function ($cid) {
            $centre = DB::table('centres')->where('id', $cid)->first();
            if (!$centre) return null;
            $enrolled = DB::table('children as c')
                ->join('families as f', 'f.id', '=', 'c.family_id')
                ->where('f.centre_id', $cid)
                ->where('c.enrollment_status', 'enrolled')
                ->whereNull('c.deleted_at')
                ->count();
            $cap = (int) ($centre->license_capacity ?? 0);
            $pct = $cap > 0 ? round(($enrolled / $cap) * 100, 1) : 0;
            $status = $pct >= 100 ? 'over_capacity' : ($pct >= 95 ? 'tight' : 'ok');
            return [
                'centre_id' => $centre->id,
                'centre_name' => $centre->name,
                'enrolled' => $enrolled,
                'license_capacity' => $cap,
                'pct' => $pct,
                'status' => $status,
            ];
        })->filter()->values();

        return response()->json([
            'expired_certs' => $expiredCerts,
            'mfa_laggards' => $mfaLaggards,
            'centre_ratios' => $centreRatios,
            'summary' => [
                'expired_certs' => $expiredCerts->where('status', 'expired')->count(),
                'expiring_soon' => $expiredCerts->where('status', 'expiring_soon')->count(),
                'mfa_laggards' => $mfaLaggards->count(),
                'over_capacity' => $centreRatios->where('status', 'over_capacity')->count(),
                'tight' => $centreRatios->where('status', 'tight')->count(),
            ],
        ]);
    }

    // ════════════════════════════════════════════════════════════════
    //   AGENCY-WIDE CHILDREN — v22p47
    // ════════════════════════════════════════════════════════════════

    /**
     * GET /api/v1/admin/children
     *
     * Cross-centre list of every child in the agency. Same enrolled /
     * waitlist / withdrawn filter as the per-centre director endpoint,
     * but agency-scoped so admins don't have to drill into a centre to
     * see (or export) the full roster. Supports ?format=csv.
     */
    public function listAgencyChildren(Request $request)
    {
        [$agencyId, $centreIds] = $this->listScope($request);   // a director: own centres only
        if (!$agencyId) return response()->json(['children' => []]);
        if (empty($centreIds)) return response()->json(['children' => []]);

        $q = DB::table('children as c')
            ->join('families as f', 'f.id', '=', 'c.family_id')
            ->join('centres as ce', 'ce.id', '=', 'f.centre_id')
            ->whereIn('f.centre_id', $centreIds)
            ->whereNull('c.deleted_at')
            ->orderBy('c.last_name')->orderBy('c.first_name');

        if ($status = $request->input('status')) {
            $q->where('c.enrollment_status', $status);
        }

        $rows = $q->limit(2000)->get([
            'c.id', 'c.first_name', 'c.last_name', 'c.preferred_name',
            'c.date_of_birth', 'c.enrollment_status', 'c.enrolled_at',
            'c.allergies', 'c.health_alerts',
            'f.id as family_id', 'f.family_name',
            'ce.id as centre_id', 'ce.name as centre_name',
        ])->all();

        /* When each child was last actually here. Enrolment status says what the
           paperwork claims; this says whether they have been in. One grouped query
           for the page — a per-child lookup would be up to 2,000 of them.

           check_in only: a check_out tells you they left, which is the same visit,
           and using MAX over both would report a departure as an attendance. */
        try {
            $ids = array_values(array_filter(array_map(fn ($r) => (int) $r->id, $rows)));
            if ($ids) {
                $seen = DB::table('check_events')
                    ->whereIn('child_id', $ids)
                    ->where('event_type', 'check_in')
                    ->groupBy('child_id')
                    ->select('child_id', DB::raw('MAX(occurred_at) as seen'))
                    ->pluck('seen', 'child_id');
                foreach ($rows as $r) {
                    $r->last_seen_at = $seen[$r->id] ?? null;
                }
            }
        } catch (\Throwable $e) {
            /* The list must still render without attendance data. Every row gets the
               property so the front end never has to test for its absence. */
            foreach ($rows as $r) {
                if (! isset($r->last_seen_at)) { $r->last_seen_at = null; }
            }
        }

        /* Who is actually in the building right now: a check-in today with no later
           check-out. Deliberately the SAME query as ChildController's roster rather
           than a second definition of "present" — the daily-log screen asks every
           loader for this one flag, and because the agency-wide list omitted it,
           "All children" told admins the room was empty while children were standing
           in it. (2026-08-25)

           null means "we could not find out", which is not the same as false. */
        try {
            [$dayFrom, $dayTo] = \App\Support\AgencyTime::dayRange($agencyId);
            $present = DB::table('check_events as ci')
                // Agency day as instants, not a UTC date — see AgencyTime::dayRange.
                ->where('ci.occurred_at', '>=', $dayFrom)->where('ci.occurred_at', '<', $dayTo)
                ->where('ci.event_type', 'check_in')
                ->whereNotExists(fn ($qq) => $qq->select(DB::raw(1))
                    ->from('check_events as co')
                    ->whereColumn('co.child_id', 'ci.child_id')
                    ->where('co.event_type', 'check_out')
                    ->where('co.occurred_at', '>', DB::raw('ci.occurred_at')))
                ->pluck('ci.child_id')
                ->all();
            $present = array_flip(array_map('intval', $present));
            foreach ($rows as $r) {
                $r->is_at_centre = isset($present[(int) $r->id]);
            }
        } catch (\Throwable $e) {
            foreach ($rows as $r) {
                if (! isset($r->is_at_centre)) { $r->is_at_centre = null; }
            }
        }

        if (strtolower((string) $request->query('format', '')) === 'csv') {
            // Child IDs (2026-10-14): the visible reference ID, not the database row number.
            $__cref = \App\Support\RefCode::children(collect($rows)->pluck('id')->all());
            $__fref = \App\Support\RefCode::families(collect($rows)->pluck('family_id')->all());
            return $this->streamCsv('children', [
                'ID', 'First name', 'Last name', 'Preferred', 'Date of birth',
                'Status', 'Enrolled', 'Last seen', 'Family', 'Family ID', 'Centre',
                'Allergies', 'Health alerts',
            ], array_map(fn ($r) => [
                $__cref[(int) $r->id] ?? '', $r->first_name, $r->last_name, $r->preferred_name,
                $r->date_of_birth, $r->enrollment_status, $r->enrolled_at,
                $r->last_seen_at ?? '',
                $r->family_name, $__fref[(int) ($r->family_id ?? 0)] ?? '', $r->centre_name,
                $r->allergies, $r->health_alerts,
            ], $rows));
        }

        return response()->json(['children' => $rows]);
    }

    // ════════════════════════════════════════════════════════════════
    //   USERS
    // ════════════════════════════════════════════════════════════════

    public function listUsers(Request $request)
    {
        // Platform admins can pick the aggregate "All agencies" scope — the agency
        // switcher sends X-Active-Agency-Id: all. In that mode the Users list spans
        // every agency; otherwise it stays strictly scoped to the active agency.
        $isPlatform = DB::table('role_assignments')->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();
        $allMode = $isPlatform && strtolower(trim((string) $request->header('X-Active-Agency-Id'))) === 'all';

        $wide = true;
        if ($allMode) {
            $agencyId = null; $centreIds = [];
        } else {
            [$agencyId, $centreIds, $wide] = $this->listScope($request);
        }
        if (!$allMode && !$agencyId) return response()->json(['message' => 'No agency access'], 403);
        $roleFilter = $request->input('role');
        $searchQuery = $request->input('q');

        // SECURITY (v22p96): the Users view is ALWAYS scoped to the active agency
        // — including for platform_admins. getAgencyId() already resolves the
        // X-Active-Agency-Id header to the agency the super-admin has switched
        // INTO, so a platform_admin sees one agency at a time (the one selected),
        // never every tenant's users mixed together. To manage another agency's
        // users they switch their active agency to it. The prior v22p27 bypass
        // (drop the filter entirely for platform_admins) leaked every user on the
        // platform into whatever agency context was active — removed.
        // ?deactivated=1 flips the whole query to show SOFT-DELETED users (so an admin
        // can find and reactivate them). Deleting a user sets role_assignments.active=false
        // AND users.deleted_at, so both filters below invert together.
        $deactivated = $request->boolean('deactivated');

        $userIdsQuery = DB::table('role_assignments')
            ->when(! $deactivated, function ($q) { $q->where('active', true); })
            ->when(! $allMode && $wide, function ($q) use ($agencyId, $centreIds) {
                $q->where(function ($qq) use ($agencyId, $centreIds) {
                    $qq->where('agency_id', $agencyId);
                    if (!empty($centreIds)) {
                        $qq->orWhereIn('centre_id', $centreIds);
                    }
                });
            })
            /* A centre director: people assigned to THEIR centres only. Not agency_id —
               every educator's row carries the agency id too, so matching on it would
               list every centre's staff. */
            ->when(! $allMode && ! $wide, fn ($q) => $q->whereIn('centre_id', $centreIds ?: [0]));

        /* A comma-separated list is a list of roles (2026-10-15): the Background checks form
           asked for `educator,centre_director,agency_admin` and was matched as ONE role name,
           so its Staff dropdown came back empty. */
        $roleList = $roleFilter ? array_values(array_filter(array_map('trim', explode(',', (string) $roleFilter)))) : [];
        if ($roleList) {
            $userIdsQuery->whereIn('role', $roleList);
        }

        $userIds = $userIdsQuery->pluck('user_id')->unique()->all();

        // Also include guardians of families at this agency's centres
        // (v22p96: always scoped to the active agency, platform_admin included).
        if (! $roleList || in_array('guardian', $roleList, true)) {
            if ($allMode) {
                $guardianUserIds = DB::table('guardians')->whereNotNull('user_id')->pluck('user_id')->all();
            } else {
                $heldFam = ! empty($wide) ? \App\Support\AgencyWaitlist::familyIds((int) $agencyId) : [];   // waitlisted (2026-11-24)
                $guardianUserIds = DB::table('guardians')
                    ->join('families', 'families.id', '=', 'guardians.family_id')
                    ->where(fn ($w) => $w->whereIn('families.centre_id', $centreIds ?: [0])->orWhereIn('families.id', $heldFam ?: [0]))
                    ->pluck('guardians.user_id')->all();
            }
            $userIds = array_unique(array_merge($userIds, $guardianUserIds));
        }

        if (empty($userIds)) {
            return response()->json(['users' => []]);
        }

        $usersQuery = DB::table('users')
            ->whereIn('id', $userIds)
            /* Integration and no-reply inboxes hold real roles, so they match the
               query above — but they are not people and should not be listed as
               staff. Nothing else changes: they keep working, they are just not
               shown, messaged, or mailed as users. */
            ->where(function ($q) {
                $q->whereNull('email')
                  ->orWhere(function ($w) {
                      $w->where('email', 'not like', '%integration+%')
                        ->where('email', 'not like', 'noreply@%')
                        ->where('email', 'not like', 'no-reply@%');
                  });
            })
            /* OFF-BOARDED MEANS SWITCHED OFF, NOT JUST SOFT-DELETED (2026-09-15).

               This split the two tabs on deleted_at alone, and the platform has TWO
               ways of ending someone's access that write different things:

                 - deleting a user from this screen soft-deletes them (deleted_at set,
                   status 'deactivated');
                 - de-boarding a FAMILY closes its guardians' accounts by setting
                   status 'deactivated' and leaves deleted_at NULL.

               So the de-boarded ones were sorted the wrong way on both counts: 23
               guardians in agency 2 — every one of them matching a family with a
               departure already applied, Jessie Fuller, Lisa Williams, Deborah Black
               and the rest — were listed under ACTIVE USERS, and were missing from the
               tab named after them.

               Audience::OFF_STATUSES is the platform's one definition of "this account
               is switched off"; the login gate and EmailAccounts already use it, and
               using it here makes the two tabs agree with the front door. */
            ->when($deactivated,
                function ($q) {
                    $q->where(function ($w) {
                        $w->whereNotNull('deleted_at')
                          ->orWhereIn('status', \App\Support\Audience::OFF_STATUSES);
                    });
                },
                function ($q) {
                    $q->whereNull('deleted_at')
                      ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES);
                });

        // A staff or parent reference ID finds that person (2026-10-14).
        $refUserIds = [];
        if ($searchQuery && $agencyId) {
            $ri = \App\Support\RefCode::searchIds((string) $searchQuery, (int) $agencyId);
            if ($ri) $refUserIds = array_values(array_unique(array_merge($ri['S'], $ri['P'])));
        }
        if ($searchQuery) {
            $usersQuery->where(function ($q) use ($searchQuery, $refUserIds) {
                $q->where('email', 'like', "%{$searchQuery}%")
                  ->orWhere('first_name', 'like', "%{$searchQuery}%")
                  ->orWhere('last_name', 'like', "%{$searchQuery}%");
                if ($refUserIds) $q->orWhereIn('users.id', $refUserIds);
            });
        }

        $users = $usersQuery->orderBy('first_name')->limit(200)->get();

        /* HOW EACH PERSON CAN ACTUALLY BE REACHED (2026-09-21).

           Anthony: "add a field that shows what they are opt'd into (SMS, email etc) for
           communication with their child."

           Deliberately NOT a list of preference flags. notification_prefs holds five rows
           for five people out of 116 - almost nobody has ever touched their preferences -
           so echoing that column would show "no preferences set" for everyone and answer
           nothing. The question an admin is really asking is "if something happens to this
           child today, does the parent hear about it, and how?"

           So each channel is reported as whether it would REACH them, with the reason when
           it would not: SMS needs consent AND a number, push needs a registered device,
           and a preference row can still switch one off for a particular event.

           Batched into three queries for the whole page rather than three per user - this
           list loads 200 people and an N+1 here would be 600 round trips. */
        $userIds = $users->pluck('id')->all();

        $deviceCount = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('device_tokens') && $userIds) {
                $deviceCount = DB::table('device_tokens')->whereIn('user_id', $userIds)
                    ->whereIn('platform', ['android', 'ios'])
                    ->selectRaw('user_id, COUNT(*) n')->groupBy('user_id')
                    ->pluck('n', 'user_id')->all();
            }
        } catch (\Throwable $e) {
        }

        // Which of them have the KiddieTrac app on a phone (App\Support\AppInstalls, 2026-10-23).
        $appInstalls = [];
        try { $appInstalls = \App\Support\AppInstalls::forUsers($userIds); } catch (\Throwable $e) {}

        /* OTHER ACCOUNTS THE SAME PERSON HOLDS (2026-09-21).

           Anthony: Safia "only received one password reset for one account and not the
           other". She has THREE live accounts, on three DIFFERENT addresses -
           safia_a@hotmail.com, info@ilearnhcc.com and safia03@gmail.com. A reset request
           for one address reaches that account and cannot reach the others, which is
           correct and also completely invisible to her. Lloydene King has FIVE across
           four addresses.

           The self-service reset itself is sound: verified today that one request against
           a shared address mints a token per live account and delivers one email each.
           What was missing is anybody being able to SEE that a person is split across
           several accounts before wondering why one reset did not cover them all.

           Two kinds of sibling, reported separately because they are not equally certain:
             - SAME ADDRESS: a fact. One reset request covers all of them.
             - SAME NAME, different address: a strong hint and nothing more. Two people
               can share a name, and treating a name as an identity is what once renamed
               the super admin by email match. Never acted on automatically; shown so a
               human can judge.

           Batched for the page, like the comms lookup below it. */
        /* INSIDE THE TENANT (2026-10-05). The sibling pool, role names and guardian links
           below were read platform-wide, so an agency admin saw the email and username of
           a same-named person in ANOTHER agency, the roles they hold there, and the name
           of a family that left another agency. Bounded to this agency's people now; a
           centre director's sibling search to the people they can already see. The
           platform "All agencies" view is the only one that still spans tenants. */
        $agencyCentres = $allMode ? [] : $this->getCentreIds($agencyId);
        $poolIds = null;
        if (! $allMode) {
            if ($wide) {
                $poolIds = array_values(array_unique(array_merge(
                    DB::table('role_assignments')->where(function ($w) use ($agencyId, $agencyCentres) {
                        $w->where('agency_id', $agencyId)->orWhereIn('centre_id', $agencyCentres ?: [0]);
                    })->pluck('user_id')->all(),
                    DB::table('guardians')->join('families', 'families.id', '=', 'guardians.family_id')
                        ->whereIn('families.centre_id', $agencyCentres ?: [0])
                        ->whereNotNull('guardians.user_id')->pluck('guardians.user_id')->all()
                )));
            } else {
                $poolIds = $userIds;
            }
        }

        $siblings = [];
        try {
            if ($userIds) {
                $me = DB::table('users')->whereIn('id', $userIds)
                    ->get(['id', 'email', 'first_name', 'last_name'])->keyBy('id');

                $emails = $me->pluck('email')->filter()->map(fn ($e) => mb_strtolower(trim($e)))->unique()->all();
                $names = $me->map(fn ($u) => mb_strtolower(trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''))))
                    ->filter()->unique()->all();

                $pool = DB::table('users')->whereNull('deleted_at')->where('status', '!=', 'deactivated')
                    ->when($poolIds !== null, fn ($q) => $q->whereIn('id', $poolIds ?: [0]))
                    ->where(function ($w) use ($emails, $names) {
                        if ($emails) { $w->whereIn(DB::raw('LOWER(TRIM(email))'), $emails); }
                        if ($names) {
                            $w->orWhereIn(
                                DB::raw("LOWER(TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))))"),
                                $names
                            );
                        }
                    })
                    ->get(['id', 'email', 'username', 'first_name', 'last_name', 'status']);

                foreach ($me as $id => $u) {
                    $myEmail = mb_strtolower(trim((string) $u->email));
                    $myName = mb_strtolower(trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')));
                    $list = [];
                    foreach ($pool as $o) {
                        if ((int) $o->id === (int) $id) { continue; }
                        $oEmail = mb_strtolower(trim((string) $o->email));
                        $oName = mb_strtolower(trim(($o->first_name ?? '') . ' ' . ($o->last_name ?? '')));
                        $sameEmail = $myEmail !== '' && $oEmail === $myEmail;
                        $sameName = $myName !== '' && $oName === $myName;
                        if (! $sameEmail && ! $sameName) { continue; }
                        $list[] = [
                            'user_id' => (int) $o->id,
                            'email' => $o->email,
                            'username' => $o->username,
                            'match' => $sameEmail ? 'email' : 'name',
                        ];
                    }
                    if ($list) { $siblings[$id] = $list; }
                }
            }
        } catch (\Throwable $e) {
        }

        $prefRows = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('notification_prefs') && $userIds) {
                // "call:<reason>" rows are phone-call choices (ContactCategories), not an event
                // with email/text/in-app channels, so they are not listed here.
                foreach (DB::table('notification_prefs')->whereIn('user_id', $userIds)
                    ->where('event_key', 'not like', 'call:%')
                    ->get(['user_id', 'event_key', 'email', 'sms', 'push']) as $pr) {
                    $prefRows[(int) $pr->user_id][] = [
                        'event' => str_replace('_', ' ', (string) $pr->event_key),
                        'email' => (bool) $pr->email,
                        'sms' => (bool) $pr->sms,
                        'push' => (bool) $pr->push,
                    ];
                }
            }
        } catch (\Throwable $e) {
        }

        // Get all roles for these users
        $allAssignments = DB::table('role_assignments')
            ->whereIn('user_id', $users->pluck('id'))
            ->when(! $deactivated, function ($q) { $q->where('active', true); })
            ->when(! $allMode, function ($q) use ($agencyId, $agencyCentres) {   // this agency's roles only
                $q->where(function ($w) use ($agencyId, $agencyCentres) {
                    $w->where('agency_id', $agencyId)->orWhereIn('centre_id', $agencyCentres ?: [0]);
                });
            })
            ->get()
            ->groupBy('user_id');
        // Custom roles held (2026-11-28): shown beside the base role in User management.
        $customRoleRows = DB::table('roles')->whereIn('id', $allAssignments->flatten()->pluck('custom_role_id')->filter()->unique()->values()->all() ?: [0])
            ->get(['id', 'name', 'base_role'])->keyBy('id');

        /* families.deleted_at is pulled deliberately. Without it this join treated a
           departed family exactly like a current one, so a de-boarded guardian was still
           given a 'guardian' role below and read, in User management, as a current
           guardian of a family that had already left. */
        $allGuardianLinks = DB::table('guardians')
            ->join('families', 'families.id', '=', 'guardians.family_id')
            ->whereIn('guardians.user_id', $users->pluck('id'))
            ->when(! $allMode, fn ($q) => $q->whereIn('families.centre_id', $agencyCentres ?: [0]))   // this agency's families only
            ->select(
                'guardians.user_id',
                'families.centre_id',
                'families.family_name',
                'families.deleted_at as family_deleted_at',
                'families.departure_date as family_departure_date',
                'families.suspended_at as family_suspended_at'
            )
            ->get()
            ->groupBy('user_id');

        /* Invite delivery, for the status tooltip. One query for the page, keyed by
           lowercased email. Newest row per address wins, so a re-invite supersedes
           the original. Wrapped because email_logs is optional in older installs. */
        $inviteBy = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('email_logs')) {
                $emails = $users->pluck('email')->filter()
                    ->map(fn ($e) => mb_strtolower(trim((string) $e)))->values()->all();
                if (! empty($emails)) {
                    foreach (DB::table('email_logs')
                        ->whereIn(DB::raw('LOWER(TRIM(to_email))'), $emails)
                        ->where(function ($q) {
                            $q->where('subject', 'like', '%invited%')
                              ->orWhere('subject', 'like', 'Welcome to Kiddietrac%')
                              ->orWhere('subject', 'like', 'Reminder: finish setting up%');
                        })
                        ->orderBy('id')
                        ->get(['to_email', 'subject', 'status', 'opened_at', 'opens', 'created_at']) as $row) {
                        $key = mb_strtolower(trim((string) $row->to_email));
                        $prev = $inviteBy[$key] ?? null;
                        $inviteBy[$key] = [
                            'subject' => $row->subject,
                            'status' => $row->status,
                            'sent_at' => $row->created_at,
                            // Keep the best evidence across ALL their invites: one
                            // opened reminder still proves the address is live.
                            'opened_at' => $row->opened_at ?: ($prev['opened_at'] ?? null),
                            'opens' => (int) $row->opens + (int) ($prev['opens'] ?? 0),
                            'count' => (int) ($prev['count'] ?? 0) + 1,
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            // The Users table must render even if delivery data cannot be read.
        }

        /* $deviceCount and $prefRows must be imported HERE as well: the comms closure
           below is nested inside this one, and PHP closures capture nothing implicitly.
           Missing them off this line is what 500'd the whole users list. */
        $result = $users->map(function ($u) use ($allAssignments, $allGuardianLinks, $inviteBy, $deviceCount, $prefRows, $siblings, $appInstalls, $customRoleRows) {
            $roles = ($allAssignments[$u->id] ?? collect())->pluck('role')->unique()->values()->all();
            $guardianLinks = $allGuardianLinks[$u->id] ?? collect();
            // Only a family that is still here makes someone a current guardian.
            $liveLinks = $guardianLinks->filter(fn ($l) => empty($l->family_deleted_at));
            if ($liveLinks->isNotEmpty() && !in_array('guardian', $roles)) {
                $roles[] = 'guardian';
            }
            /* The most recent departure, for the status badge. Someone can appear in more
               than one family (a separated household keeps two), so a single stale link
               must not be allowed to label an account that is still active elsewhere. */
            $departed = null;
            if ($liveLinks->isEmpty()) {
                foreach ($guardianLinks as $l) {
                    if (empty($l->family_deleted_at)) {
                        continue;
                    }
                    $when = $l->family_departure_date ?: $l->family_deleted_at;
                    if ($departed === null || (string) $when > (string) $departed['on']) {
                        $departed = ['on' => $when, 'family' => $l->family_name];
                    }
                }
            }

            // v22p3.4: surface profile_extras (incl. role_extras) so the
            // Manage modal can render educator credentials, etc.
            $extras = null;
            if (! empty($u->profile_extras)) {
                $extras = is_string($u->profile_extras)
                    ? (json_decode($u->profile_extras, true) ?: null)
                    : $u->profile_extras;
            }
            return [
                'id' => $u->id,
                'email' => $u->email,
                'username' => $u->username ?? null,
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'phone' => $u->phone,
                'photo_url' => $u->photo_url,
                'status' => $u->status,
                /* Why the account is closed, when the reason is a family that left.
                   The badge reads 'De-boarded' rather than the bare enum word, so an
                   administrator can tell a departure from a manual switch-off. */
                'departed_on' => $departed['on'] ?? null,
                'departed_from' => $departed['family'] ?? null,
                'deactivated' => ! empty($u->deleted_at),
                'deactivated_at' => $u->deleted_at ?? null,
                /* When they were last ACTIVE. last_login_at freezes for anyone who
                   stays signed in, so it is not the question an admin is asking. */
                'last_seen_at' => $u->last_seen_at ?? null,
                'last_login_at' => $u->last_login_at,
                // The KiddieTrac app on their phone: android / ios with build + last active, or null.
                'app' => $appInstalls[$u->id] ?? null,
                'onboarded_at' => $u->onboarded_at ?? null,
                /* PASSWORD AGE (2026-09-21).

                   Anthony: "add a new field that shows last password reset and days
                   remaining for a password rotation/reset."

                   Two separate facts, because they answer different questions. WHEN it
                   was last set is the audit answer; DAYS LEFT is the operational one -
                   whether this is the account about to lock somebody out on Monday
                   morning. Computed here from the one policy class so the screen cannot
                   drift from what the login gate actually enforces.

                   Null when unknown rather than 0: an account with no recorded change
                   date is "we do not know", and rendering that as "expires today" would
                   send an admin chasing something that is not true. */
                'password_changed_at' => $u->password_changed_at ?? null,
                'password_days_left' => \App\Services\PasswordPolicy::daysLeft($u->password_changed_at ?? null),
                'password_expired' => \App\Services\PasswordPolicy::isExpired($u->password_changed_at ?? null),
                'password_max_age_days' => \App\Services\PasswordPolicy::maxAgeDays(),
                /* Already being asked to change it - an admin reset, or an expiry the
                   gate has caught. Without this the screen would show "3 days left" for
                   somebody who is locked out of everything right now. */
                'must_change_password' => (bool) ($u->must_change_password ?? false),
                /* What would actually reach this person. See the note by the batch above:
                   these are capabilities, not stored preferences. */
                /* Why a password reset for one address does not cover the others. */
                'other_accounts' => $siblings[$u->id] ?? [],
                'comms' => (function () use ($u, $deviceCount, $prefRows) {
                    $hasPhone = trim((string) ($u->phone ?? '')) !== '';
                    $hasEmail = trim((string) ($u->email ?? '')) !== '';
                    $devices = (int) ($deviceCount[$u->id] ?? 0);

                    return [
                        'email' => [
                            'on' => $hasEmail,
                            /* On by default for everyone with an address - the agency and
                               centre switches are applied in the mail layer, not here, so
                               this says "we hold a way to email them", not "nothing can
                               stop it". */
                            'why' => $hasEmail ? null : 'No email address on file',
                        ],
                        'sms' => [
                            'on' => (bool) ($u->sms_opt_in ?? false) && $hasPhone,
                            'why' => ! ($u->sms_opt_in ?? false)
                                ? (($u->sms_opt_out_at ?? null) ? 'Declined text alerts' : 'Has not opted in')
                                : (! $hasPhone ? 'No mobile number on file' : null),
                            'since' => $u->sms_opt_in_at ?? null,
                            'source' => $u->sms_consent_source ?? null,
                        ],
                        'push' => [
                            'on' => $devices > 0,
                            'why' => $devices > 0 ? null : 'No phone app signed in',
                            'devices' => $devices,
                        ],
                        'voice' => [
                            'on' => ! ($u->voice_opt_out ?? false) && $hasPhone,
                            'why' => ($u->voice_opt_out ?? false) ? 'Asked not to be called'
                                : (! $hasPhone ? 'No phone number on file' : null),
                        ],
                        /* Only when they have actually customised something - an empty
                           list is the normal case and saying so would be noise. */
                        'overrides' => $prefRows[$u->id] ?? [],
                    ];
                })(),
                'invite' => (function () use ($u, $inviteBy) {
                    $k = mb_strtolower(trim((string) ($u->email ?? '')));
                    $i = $inviteBy[$k] ?? null;
                    if (! $i) {
                        return ['state' => 'never_sent'];
                    }
                    return [
                        'state' => $i['status'] === 'suppressed' ? 'blocked'
                            : (! empty($i['opened_at']) ? 'opened' : 'sent'),
                        'sent_at' => $i['sent_at'],
                        'opened_at' => $i['opened_at'],
                        'opens' => $i['opens'],
                        'count' => $i['count'],
                        'subject' => $i['subject'],
                    ];
                })(),
                'profile_extras' => $extras,
                'roles' => $roles,
                'custom_roles' => ($allAssignments[$u->id] ?? collect())->pluck('custom_role_id')->filter()->unique()
                    ->map(fn ($id) => $customRoleRows->get((int) $id))->filter()
                    ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'base_role' => $r->base_role])->values()->all(),
                'created_at' => $u->created_at,
            ];
        });

        $rows = $result->all();

        // Visible reference IDs (App\Support\RefCode, 2026-10-14) — refA.
        if (! $allMode && $agencyId && $rows) {
            $refCodes = \App\Support\RefCode::userCodesMany(array_column($rows, 'id'), (int) $agencyId);
            foreach ($rows as &$refRow) {
                $rc = $refCodes[(int) $refRow['id']] ?? [];
                $refRow['ref_codes'] = $rc;
                $refRow['ref_code'] = $rc['S'] ?? ($rc['P'] ?? null);
            }
            unset($refRow);
        }

        /* A centre director sees which of these people they may open in Manage (their
           own centre's, wholly) and why not for the rest — the same test the Manage
           endpoints apply, so the button and the server agree. */
        if (! $allMode && ! $wide && $rows) {
            $why = $this->directorScopeErrors(array_column($rows, 'id'), (int) $agencyId, $centreIds);
            $meId = (int) $request->user()->id;
            foreach ($rows as &$row) {
                $rid = (int) $row['id'];
                $w = ($rid === $meId) ? null : (array_key_exists($rid, $why) ? $why[$rid] : 'They are not at your centre.');
                $row['can_manage'] = $w === null;
                $row['manage_block'] = $w;
            }
            unset($row);
        }

        /* Sign-in locks (2026-11-10, Anthony: "two users are now locked but the status on those user accounts didn't
           change"). A lock leaves users.status as it is, so it travels beside it: the Status badge and the export say so. */
        if ($agencyId && $rows) {
            $__locks = \App\Support\SignInLocks::lockMap(array_column($rows, 'id'), (int) $agencyId);
            foreach ($rows as &$row) { $row['signin_lock'] = $__locks[(int) $row['id']] ?? null; }
            unset($row);
        }
        // Guardians of a family held on the agency waitlist show Waitlisted (2026-11-24).
        if ($agencyId && $rows && ($__held = \App\Support\AgencyWaitlist::familyIds((int) $agencyId))) {
            $__hu = array_flip(DB::table('guardians')->whereIn('family_id', $__held)->whereNotNull('user_id')
                ->pluck('user_id')->map(fn ($v) => (int) $v)->all());
            foreach ($rows as &$row) { $row['waitlisted'] = isset($__hu[(int) $row['id']]); }
            unset($row);
        }

        // v22p45: CSV export — ?format=csv streams an Excel-friendly file
        if (strtolower((string) $request->query('format', '')) === 'csv') {
            // The person's reference ID at this agency (staff code preferred), 2026-10-14.
            $__uref = $agencyId ? \App\Support\RefCode::users(array_column($rows, 'id'), (int) $agencyId) : [];
            return $this->streamCsv('users', [
                'ID', 'Name', 'Email', 'Phone', 'Status', 'Roles', 'Last login', 'Created',
            ], array_map(fn ($u) => [
                $__uref[(int) $u['id']] ?? '', $u['name'], $u['email'], $u['phone'] ?? '',
                $u['status'] . (! empty($u['signin_lock']) ? ' (sign-in locked)' : ''), implode(' / ', $u['roles']),
                $u['last_login_at'] ?? '', $u['created_at'],
            ], $rows));
        }

        return response()->json(['users' => $rows]);
    }

    /**
     * v22p45 — shared CSV streamer. Used by listUsers + listFamilies and
     * any future list endpoint that wants a download. UTF-8 BOM so Excel
     * opens special characters cleanly.
     */
    private function streamCsv(string $label, array $header, array $rows): StreamedResponse
    {
        $filename = $label . '-' . \App\Support\AgencyTime::today() . '.csv';
        return new StreamedResponse(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header);
            foreach ($rows as $r) fputcsv($out, $r);
            fclose($out);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * GET /admin/username-available?username=X[&exclude_id=N]
     * Live check so the admin knows a username is free before submitting.
     * Case-insensitive, ignores soft-deleted rows; matches the create/update rules.
     */
    public function usernameAvailable(Request $request): JsonResponse
    {
        $u = trim((string) $request->query('username', ''));
        $exclude = (int) $request->query('exclude_id', 0);
        if ($u === '') {
            return response()->json(['available' => false, 'reason' => 'empty']);
        }
        if (! preg_match('/^[A-Za-z0-9._-]{3,50}$/', $u)) {
            return response()->json(['available' => false, 'reason' => 'invalid']);
        }
        $taken = DB::table('users')
            ->whereRaw('LOWER(username) = ?', [mb_strtolower($u)])
            ->whereNull('deleted_at')
            ->when($exclude > 0, fn ($q) => $q->where('id', '!=', $exclude))
            ->exists();
        return response()->json(['available' => ! $taken]);
    }

    public function createUser(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        /* KiddieTrac HR hire by a centre director (2026-11-28, Anthony). HrHiringController::hire calls this in process
           after checking the director's own centre, the applicant's post and the role (educator / home visitor), and
           marks the request with a server-side attribute no HTTP client can set. Everything below applies unchanged. */
        if (($hrAgency = (int) $request->attributes->get('kt_hr_hire_agency'))
            && in_array($request->input('role'), ['educator', 'home_visitor'], true) && filled($request->input('centre_id'))) {
            $agencyId = $hrAgency;
        }
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);

        $data = $request->validate([
            // v23: email no longer has to be unique — one person can hold several
            // accounts under one email, told apart by an optional username at login.
            'email' => ['required', 'email', 'max:180'],
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:40'],
            'role' => ['required', 'in:agency_admin,centre_director,educator,auditor,platform_admin,home_visitor,sales_rep'],
            'centre_id' => ['nullable', 'integer'],
            'send_invite' => ['nullable', 'boolean'],
            // Optional per-account username (unique). Needed when a person has more
            // than one account on the same email so they can sign in to the right one.
            /* Mandatory once the email is already in use. The first account on an
               address needs no username and nothing existing changes; a SECOND one
               cannot be told apart at login without it, and today that ambiguity
               cancelled a live invite and double-delivered a broadcast. `nullable`
               stays so the first account still validates. */
            'username' => [
                'nullable',
                /* ONLY AN ACCOUNT THAT CAN SIGN IN CREATES AMBIGUITY (2026-09-14).

                   This counted every non-deleted row on the address, deactivated ones
                   included. But login refuses `deactivated` and `suspended` outright
                   (AuthController, fixed 2026-08-25), so such an account can never turn
                   up at a sign-in prompt and can never be confused with anything.

                   The effect was that re-adding somebody was blocked by whatever old,
                   switched-off account happened to still carry their address — for
                   Lloydene King it was a deactivated Test Agency account from July that
                   nobody remembered, and re-adding her to iLearn demanded a username to
                   tell her apart from herself. The admin's first attempt was refused 422.

                   Counting only accounts that could actually appear at a login prompt
                   keeps the rule doing its real job — a second LIVE account on one
                   address still needs a username. */
                Rule::requiredIf(fn () => filled($request->input('email'))
                    && DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $request->input('email')))])
                        ->whereNull('deleted_at')
                        ->whereNotIn('status', ['deactivated', 'suspended'])
                        ->exists()),
                'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('users', 'username')->whereNull('deleted_at'),
            ],
        ], [
            // Named causes, not field names. Somebody who has never needed a username
            // needs to know why this one appeared.
            'username.required' => 'This email address already has an account that can sign in. '
                . 'Add a username so the two can be told apart at sign-in.',
            'username.unique' => 'That username is already taken — please choose another.',
            'username.regex' => 'A username can use letters, numbers, dots, dashes and underscores only.',
            'username.min' => 'A username needs at least 3 characters.',
        ]);

        // v22p23: only platform_admin can mint another platform_admin. sales_rep too (2026-11-05
        // leak sweep), as in setUserRole: it opens the platform CRM, so an agency admin must not mint one.
        if ($data['role'] === 'platform_admin' || $data['role'] === 'sales_rep') {
            $callerIsPlatform = DB::table('role_assignments')
                ->where('user_id', $request->user()->id)
                ->where('role', 'platform_admin')
                ->where('active', true)
                ->exists();
            if (! $callerIsPlatform) {
                return response()->json([
                    'message' => 'Only platform admins can create platform admins.',
                    'errors' => ['role' => ['Insufficient privilege for that role.']],
                ], 403);
            }
        }

        // v22p18: non-admin roles MUST be tied to a specific centre — otherwise
        // the role_assignment row has no scope and the user becomes invisible
        // in listUsers (its WHERE clause requires agency_id OR centre_id).
        // home_visitor works across the agency's families, not at one centre, so it may
        // be created agency-wide. The scope requirement is satisfied by agency_id — the
        // rule exists so listUsers (agency_id OR centre_id) can still see the row.
        if (! in_array($data['role'], ['agency_admin', 'platform_admin', 'sales_rep', 'home_visitor'], true) && empty($data['centre_id'])) {
            return response()->json([
                'message' => 'Centre is required for this role.',
                'errors' => ['centre_id' => ['Please pick a centre for centre directors, educators, and auditors.']],
            ], 422);
        }

        // Validate centre belongs to this agency if provided
        if (!empty($data['centre_id'])) {
            $centre = DB::table('centres')->where('id', $data['centre_id'])->where('agency_id', $agencyId)->first();
            if (!$centre) return response()->json(['message' => 'Invalid centre'], 422);
        }

        // Random temporary password (user resets via invite email or forgot-password)
        $tempPassword = Str::random(24);

        // v22p31: if a soft-deleted user with this email already exists, revive
        // it rather than creating a duplicate row. Re-create-after-delete is the
        // most natural admin workflow for fixing a misadded user, and persisting
        // a stable user.id keeps audit logs, payments, and message history
        // attached to the same person on re-add.
        // v23: only revive a soft-deleted row by email when there is NO active
        // account already using that email. If an active account exists, this is a
        // deliberate SECOND account for the same person/email → create a new row.
        $activeSameEmail = DB::table('users')->where('email', $data['email'])->whereNull('deleted_at')->exists();
        $existing = $activeSameEmail ? null : DB::table('users')->where('email', $data['email'])->whereNotNull('deleted_at')->first();
        /* Revive only someone who was THIS agency's (2026-11-05 leak sweep). Any agency typing an email
           brought back another tenant's deleted person - same id, so their old messages, payments and
           family links came with them into this agency. A person with history elsewhere gets a new row. */
        if ($existing && $this->hasHistoryOutside((int) $existing->id, (int) $agencyId)) {
            $existing = null;
        }
        $isRevive = (bool) $existing;
        if ($isRevive) {
            $userId = (int) $existing->id;
            DB::table('users')->where('id', $userId)->update(array_filter([
                'deleted_at' => null,
                'password' => Hash::make($tempPassword),
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'] ?? null,
                'username' => $data['username'] ?? null,
                'status' => 'invited',
                'updated_at' => now(),
            ], fn ($v) => $v !== null) + ['deleted_at' => null]);
            // Drop the old (deactivated) role_assignment rows for this user; a
            // fresh one is inserted below. This avoids a recreated educator
            // accidentally inheriting a stale platform_admin row.
            // Never strip roles from the protected super-admin account.
            if (!$this->isProtectedEmail($data['email'] ?? null)) {
                DB::table('role_assignments')->where('user_id', $userId)->delete();
                // Their role is being replaced; anything signed in is holding the old one.
                \App\Support\RoleChange::endSessions($userId);
            }
        } else {
            $userId = DB::table('users')->insertGetId([
                'email' => $data['email'],
                'username' => $data['username'] ?? null,
                'password' => Hash::make($tempPassword),
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'phone' => $data['phone'] ?? null,
                'status' => 'invited',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // v22p18 + v22p23: stamp agency_id so the user is discoverable in
        // listUsers (filter requires agency_id OR centre_id). platform_admin
        // is exempt and gets both NULL since it spans the entire platform.
        $assignmentAgencyId = $data['role'] === 'platform_admin' ? null : $agencyId;
        $assignmentCentreId = (! in_array($data['role'], ['agency_admin', 'platform_admin', 'sales_rep'], true))
            ? ($data['centre_id'] ?? null)
            : null;
        DB::table('role_assignments')->insert([
            'user_id' => $userId,
            'role' => $data['role'],
            'agency_id' => $assignmentAgencyId,
            'centre_id' => $assignmentCentreId,
            'active' => 1,
            'created_at' => now(),
        ]);

        \App\Support\HrTalent::coursesForUser((int) $userId);   // KiddieTrac HR: courses that go to everyone in this role
        $this->audit($request->user()->id, $isRevive ? 'user.revived' : 'user.created', 'user', $userId, [
            'email' => $data['email'],
            'role' => $data['role'],
        ]);

        // Email the user a set-password invite. This was previously an
        // unimplemented TODO — invited users never received anything, which is
        // why enrollment invites silently "sent" but never arrived. Mirrors
        // PlatformController's agency-admin invite (password_resets token +
        // branded HTML + email_logs row).
        $inviteSent = false;
        if (!empty($data['send_invite'])) {
            try {
                $token = bin2hex(random_bytes(32));
                DB::table('password_resets')->insert([
                    'email'      => $data['email'],
                    'user_id'    => $userId,
                    'token'      => hash('sha256', $token),
                    'expires_at' => now()->addDays(7),
                    'created_at' => now(),
                ]);
                $agencyName = (string) (DB::table('agencies')->where('id', $agencyId)->value('name') ?? 'Kiddietrac');
                $this->sendUserInvite($data['email'], $data['first_name'], $data['last_name'], $agencyName,
                    'https://app.kiddietrac.com/set-password.html?token=' . $token, (int) $agencyId, (int) $userId);
                $inviteSent = true;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('User invite email failed', ['email' => $data['email'], 'error' => $e->getMessage()]);
            }
        }

        // Let the agency's admins + directors SEE that a user was added / invited,
        // in the portal (bell + notifications inbox). Best-effort — never blocks.
        try {
            $this->notifyStaffOfNewUser(
                (int) $agencyId,
                trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')),
                (string) $data['role'],
                $inviteSent,
                (int) $request->user()->id
            );
        } catch (\Throwable $e) { /* notification is best-effort */ }

        return response()->json([
            'id' => $userId,
            'message' => $isRevive
                ? 'User restored — they previously existed and have been reinstated with the role you selected.'
                : 'User created',
            'revived' => $isRevive,
            'invite_sent' => $inviteSent,
            'note' => $inviteSent
                ? 'An invite email with a set-password link has been sent.'
                : 'Have the user click "Forgot password" on the login page to set their password.',
        ], 201);
    }

    /** Any role or family link of this user outside the agency (inactive rows count: they are history). */
    private function hasHistoryOutside(int $userId, int $agencyId): bool
    {
        $centres = DB::table('centres')->where('agency_id', $agencyId)->pluck('id')->all() ?: [0];
        return DB::table('role_assignments')->where('user_id', $userId)
                ->where(fn ($w) => $w->where(fn ($a) => $a->whereNotNull('agency_id')->where('agency_id', '!=', $agencyId))
                    ->orWhere(fn ($c) => $c->whereNull('agency_id')->whereNotNull('centre_id')->whereNotIn('centre_id', $centres))
                    ->orWhere('role', 'platform_admin'))
                ->exists()
            || DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
                ->where('g.user_id', $userId)->whereNotIn('f.centre_id', $centres)->exists();
    }

    /**
     * Email a newly-created user a branded set-password link. Synchronous send
     * (sendmail) + logs to email_logs with a tracking token; the X-KT-Logged
     * header stops the global MessageSent listener writing a duplicate row.
     */
    private function sendUserInvite(string $email, string $firstName, string $lastName, string $agencyName, string $link, ?int $agencyId = null, ?int $inviteUserId = null): void
    {
        $trackToken = bin2hex(random_bytes(16));
        $apiBase = preg_replace('#/api/v1/?$#', '', rtrim((string) config('app.url', 'https://api.kiddietrac.com'), '/'));
        $pixel = '<img src="' . $apiBase . '/api/v1/e/o/' . $trackToken . '" width="1" height="1" alt="" style="display:none;border:0;">';
        $first = htmlspecialchars($firstName);
        $safeLink = htmlspecialchars($link);
        $safeAgency = htmlspecialchars($agencyName);

        // Wording comes from the agency-editable "invite" template (#77) when set;
        // falls back to the built-in copy. Guarded so a registry error never blocks
        // an invite from going out.
        $intro = ''; $instructions = ''; $signoff = '';
        if ($agencyId) {
            try {
                $d = ['name' => $firstName ?: 'there', 'agency_name' => $agencyName, 'portal_url' => 'https://app.kiddietrac.com'];
                $intro        = \App\Support\EmailTemplates::block($agencyId, 'invite', 'intro', $d);
                $instructions = \App\Support\EmailTemplates::block($agencyId, 'invite', 'instructions', $d);
                $signoff      = \App\Support\EmailTemplates::block($agencyId, 'invite', 'signoff', $d);
            } catch (\Throwable $e) { /* fall back to built-in copy */ }
        }
        if (trim(strip_tags($intro)) === '')        $intro = 'Hi ' . $first . ', you\'ve been invited to <strong>' . $safeAgency . '</strong> on Kiddietrac.';
        if (trim(strip_tags($instructions)) === '') $instructions = 'Set your password below and you\'ll be taken straight into your account.';

        $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . $intro . '</p>'
            . '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;">' . $instructions . '</p>'
            . \App\Services\EmailTemplate::button('Set my password →', $link)
            . (trim(strip_tags($signoff)) !== '' ? '<p style="margin:16px 0 0;font-size:15px;line-height:1.6;">' . $signoff . '</p>' : '')
            . '<p style="margin:16px 0 0;font-size:12px;color:#64748B;">Or paste this into your browser:<br>'
            . '<a href="' . $safeLink . '" style="color:#1F6080;">' . $safeLink . '</a></p>'
            . '<p style="margin:14px 0 0;font-size:12px;color:#94A3B8;">This link expires in 7 days. If you weren\'t expecting this, you can ignore this email.</p>'
            . $pixel;

        $html = \App\Services\EmailTemplate::wrap(null, $body, [
            'eyebrow'   => 'YOU\'RE INVITED',
            'title'     => $agencyName,
            'subtitle'  => 'Set your password to get started',
            'preheader' => 'Set your password and sign in to ' . $agencyName . ' on Kiddietrac.',
        ]);

        // Send in the background so the invite request returns immediately
        // instead of blocking ~1.3–5.5s on sendmail. Capture only scalars.
        $recipientName = trim($firstName . ' ' . $lastName);
        dispatch(function () use ($email, $recipientName, $html, $inviteUserId) {
            \Illuminate\Support\Facades\Mail::html($html, function ($m) use ($email, $recipientName, $inviteUserId) {
                $m->to($email, $recipientName)
                  ->from('noreply@kiddietrac.com', 'KiddieTrac')
                  ->replyTo('support@kiddietrac.com', 'Kiddietrac Support')
                  ->subject('You\'re invited to Kiddietrac — set your password');
                $m->getHeaders()->addTextHeader('X-KT-Logged', '1');
                // Exempt from the not-onboarded gate: the invite MUST reach a user
                // who hasn't accepted yet — that's the whole point of it.
                $m->getHeaders()->addTextHeader('X-KT-Invite', '1');
                // Carries a first-password link — see the invariant in SuppressAgencyMail.
                $m->getHeaders()->addTextHeader('X-KT-Onboarding-Invite', '1');
                /* WHICH account. One address can hold several accounts here, so the
                   gate cannot tell from the address alone whether this particular
                   invite is going to somebody who already has a password. */
                if ($inviteUserId) {
                    $m->getHeaders()->addTextHeader('X-KT-Invite-User', (string) $inviteUserId);
                }
                $m->getHeaders()->addTextHeader('List-Unsubscribe', '<mailto:support@kiddietrac.com>');
            });
        })->onQueue('mail');
        if (\Illuminate\Support\Facades\Schema::hasTable('email_logs')) {
            DB::table('email_logs')->insert([
                'to_email' => $email, 'to_name' => trim($firstName . ' ' . $lastName),
                'from_email' => 'noreply@kiddietrac.com', 'subject' => 'You\'re invited to Kiddietrac — set your password',
                'mailer' => config('mail.default'), 'status' => 'sent', 'tracking_token' => $trackToken,
                'opens' => 0, 'created_at' => now()->format(\App\Support\Audit::TS),
            ]);
        }
    }

    public function updateUser(Request $request, int $userId): JsonResponse
    {
        // A user may ALWAYS edit their own account, regardless of agency scope — a
        // platform-level superadmin isn't a member of any single agency, so the
        // tenancy check below would otherwise 403 them out of their own record.
        $self = ($userId === (int) $request->user()->id);
        // v22p30: the tenancy check goes through the shared helper (userBelongsToAgency,
        // which also covers the guardian path) — now via manageGate(), which also admits
        // a centre director for their own centre's people (2026-10-07).
        [, $isDirector, $refusal] = $this->manageGate($request, $userId);
        if ($refusal) return $refusal;

        /* A DIRECTOR EDITS DETAILS, NOT SIGN-IN (2026-10-07). Names and phone, yes. The
           email and username someone signs in with, and whether their account is open,
           stay with an agency admin — refused outright rather than silently dropped, so
           the dialog can say who to ask. */
        if ($isDirector) {
            $held = array_values(array_intersect(['email', 'username', 'status', 'rota_exempt'], array_keys($request->all())));
            if ($held) {
                return response()->json(['message' => 'Only an agency admin can change the sign-in email, username or account status. Ask an agency admin.',
                    'fields' => $held], 403);
            }
        }

        /* A PLATFORM ADMIN'S ACCOUNT IS EDITED BY A PLATFORM ADMIN (2026-10-06). The Manage
           dialog now edits names, email and username; an agency admin who can see the
           owner's account in their list must not be able to rename it or change the email
           it signs in with. */
        if (! $self && ! \App\Support\UserRoles::has($request, 'platform_admin')) {
            $targetIsPlatform = DB::table('role_assignments')->where('user_id', $userId)
                ->where('role', 'platform_admin')->where('active', true)->exists();
            $targetEmail = DB::table('users')->where('id', $userId)->value('email');
            if ($targetIsPlatform || $this->isProtectedEmail($targetEmail)) {
                return response()->json(['message' => 'Only a platform administrator can edit this account.'], 403);
            }
        }

        $data = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:80'],
            'last_name' => ['sometimes', 'string', 'max:80'],
            'preferred_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            // Email is intentionally NOT globally unique (multi-account-per-email); validate
            // format only. Admins/directors/super-admin can correct a user's login email.
            'email' => ['sometimes', 'email', 'max:190'],
            // Same rule as createUser: optional, unique among live accounts, simple characters.
            'username' => ['sometimes', 'nullable', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/',
                Rule::unique('users', 'username')->ignore($userId)->whereNull('deleted_at')],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'status' => ['sometimes', 'in:active,invited,not_invited,suspended,deactivated'],
            // Not on the staff rota: never auto-scheduled, never "expected", never told to clock in.
            'rota_exempt' => ['sometimes', 'boolean'],
        ], [
            'username.unique' => 'That username is already taken by another account.',
            'username.regex' => 'A username may use letters, numbers, dots, dashes and underscores only.',
        ]);
        if (array_key_exists('username', $data) && $data['username'] !== null) {
            $data['username'] = trim($data['username']) === '' ? null : trim($data['username']);
        }
        if (array_key_exists('rota_exempt', $data)) {
            $data['rota_exempt'] = $data['rota_exempt'] ? 1 : 0;
        }

        $before = DB::table('users')->where('id', $userId)->first();
        if (! $before) return response()->json(['message' => 'User not found'], 404);

        /* The sign-in identity and the account switch of someone who is also outside this agency
           are not this agency's to change (2026-11-05 leak sweep): a new email plus "forgot
           password" takes the account over, and a closed status locks them out everywhere. */
        $identity = array_filter(['email', 'username', 'status'], fn ($k) => array_key_exists($k, $data)
            && (string) ($data[$k] ?? '') !== (string) ($before->{$k} ?? ''));
        if ($identity && $userId !== (int) $request->user()->id && ($why = $this->closureCrossesTenants($request, $userId))) {
            return response()->json(['message' => 'This person also has access outside your agency, so their '
                . implode('/', $identity) . ' cannot be changed from here.'], 422);
        }

        /* One email, several accounts — the sign-in needs a username to tell them apart
           (createUser enforces the same thing). Moving this account onto an address
           another account already uses, with no username, would leave one of them unable
           to sign in. */
        if (isset($data['email']) && mb_strtolower(trim($data['email'])) !== mb_strtolower(trim((string) $before->email))) {
            $shared = DB::table('users')->whereRaw('LOWER(email) = ?', [mb_strtolower(trim($data['email']))])
                ->where('id', '!=', $userId)->whereNull('deleted_at')->exists();
            $uname = array_key_exists('username', $data) ? $data['username'] : $before->username;
            if ($shared && ! $uname) {
                return response()->json(['message' => 'Another account already uses that email. Give this account a username first, so each can sign in to the right one.',
                    'errors' => ['username' => ['Needed because another account uses this email.']]], 422);
            }
        }

        // Only what actually changed is written and audited, as before -> after.
        $changes = [];
        foreach ($data as $k => $v) {
            $old = $before->{$k} ?? null;
            if ((string) ($old ?? '') !== (string) ($v ?? '')) {
                $changes[$k] = ['from' => $old, 'to' => $v];
            }
        }
        if (! $changes) {
            return response()->json(['message' => 'Nothing changed']);
        }
        $data = array_intersect_key($data, $changes);
        $data['updated_at'] = now();
        DB::table('users')->where('id', $userId)->update($data);

        // Keep the roles in step with the account. closeRoles() stamps what it took so
        // reopenRoles() can put back exactly that and nothing an admin had revoked on
        // purpose -- which is why 'Reactivate' does not simply switch every row back on.
        if (array_key_exists('status', $data)) {
            if (in_array($data['status'], \App\Support\AccountStatus::CLOSED, true)) {
                \App\Support\AccountStatus::closeRoles([$userId]);
            } elseif ($data['status'] === 'active') {
                \App\Support\AccountStatus::reopenRoles([$userId]);
            }
        }

        $this->audit($request->user()->id, 'user.updated', 'user', $userId, [
            'summary' => 'Updated ' . implode(', ', array_keys($changes)),
            'changes' => $changes,
        ]);
        return response()->json(['message' => 'User updated', 'changed' => array_keys($changes)]);
    }

    /** platform_admin / agency_admin — profile extras + notes for a user. */
    public function userProfile(Request $request, int $userId): JsonResponse
    {
        // A user may always view their own full record (self-service account view).
        // A centre director: their own centre's people (manageGate, 2026-10-07).
        [, $isDirector, $refusal] = $this->manageGate($request, $userId);
        if ($refusal) return $refusal;
        $p = DB::table('user_profiles')->where('user_id', $userId)->first();
        // Admin notes are written by agency admins about staff; a director is not shown them.
        $notes = $isDirector ? collect() : DB::table('user_notes')->where('user_id', $userId)->orderByDesc('created_at')->limit(200)->get();
        $u = DB::table('users')->where('id', $userId)->first();

        // #11 — the COMPLETE record for the detail view: core account fields +
        // user_profiles + everything captured at onboarding (users.profile_extras
        // JSON, including address parts, emergency contacts and role-specific
        // extras). Returned as an ordered [label => value] map so the UI can show
        // every field without hard-coding which keys exist.
        $record = [];
        $put = function ($label, $value) use (&$record) {
            // A list answer (multi-select at onboarding) is worth showing, not
            // dropping - flatten it to a readable string. Nested structures are
            // the only thing skipped, and those have their own handling below.
            if (is_array($value)) {
                $flat = array_filter($value, static fn ($v) => is_scalar($v) && $v !== '');
                $value = count($flat) === count($value) ? implode(', ', $flat) : null;
            }
            $value = is_string($value) ? trim($value) : $value;
            if ($value !== null && $value !== '' && $value !== []) {
                $record[$label] = $value;
            }
        };
        // Onboarding keys are snake_case, so a plain ucwords() prints "Rece Number"
        // and "Cpr Expiry". Restore the acronyms the childcare sector actually uses.
        $labelise = function ($k) {
            $label = ucwords(str_replace('_', ' ', (string) $k));
            return preg_replace_callback('/\b(rece|cpr|dob|id|sin|ece)\b/i',
                static fn ($m) => strtoupper($m[1]), $label);
        };
        $extras = [];
        if ($u && $u->profile_extras) {
            $decoded = json_decode($u->profile_extras, true);
            if (is_array($decoded)) $extras = $decoded;
        }
        if ($u) {
            $put('First name', $u->first_name);
            $put('Last name', $u->last_name);
            $put('Preferred name', $u->preferred_name);
            $put('Email', $u->email);
            $put('Username', $u->username);
            $put('Phone', $u->phone);
            $put('Date of birth', ($p->date_of_birth ?? null) ?: ($u->date_of_birth ?? null));
            $put('Status', $u->status);
            $put('Language', $u->locale);
            $put('Timezone', $u->timezone);
            $put('Onboarded', $u->onboarded_at);
            $put('Last login', $u->last_login_at);
            $put('Sex', $u->sex ?? null);
            if (($u->pay_rate ?? null) !== null && $u->pay_rate !== '') {
                $put('Pay rate', '$' . number_format((float) $u->pay_rate, 2)
                    . ($u->pay_type ? ' / ' . $u->pay_type : ''));
            }
        }

        // BIO. A home-daycare provider writes this during onboarding and it is
        // stored against their CENTRE (centres.provider_bio), matched to them by
        // email - never on the user row. That is why it was missing from a record
        // otherwise assembled from users + user_profiles + profile_extras.
        // PATCH /auth/me/provider-bio edits the same column, so this stays current.
        $bio = null;
        if ($u && !empty($u->email)) {
            $bio = DB::table('centres')
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $u->email))])
                ->whereNull('deleted_at')
                ->value('provider_bio');
        }
        // Any other role that gains a bio later writes it into profile_extras;
        // read both so this does not need revisiting.
        if (!$bio) $bio = $extras['bio'] ?? ($extras['role_extras']['bio'] ?? null);
        $put('Bio', $bio);
        // Address — prefer the structured onboarding parts, fall back to the flat field.
        $addr = implode(', ', array_filter([
            $extras['address_line1'] ?? null,
            $extras['address_line2'] ?? null,
            $extras['city'] ?? null,
            $extras['province'] ?? null,
            $extras['postal_code'] ?? null,
        ]));
        $put('Address', $addr ?: ($p->address ?? null));
        // Emergency contact — from profile row or onboarding extras.
        $ecN = ($p->emergency_contact_name ?? null) ?: ($extras['emergency_contact_name'] ?? null);
        $ecP = ($p->emergency_contact_phone ?? null) ?: ($extras['emergency_contact_phone'] ?? null);
        $ecR = $p->emergency_contact_relation ?? null;
        if ($ecN) $put('Emergency contact', $ecN . ($ecR ? ' (' . $ecR . ')' : '') . ($ecP ? ' · ' . $ecP : ''));
        // Additional contacts captured at onboarding.
        foreach (($extras['extra_contacts'] ?? []) as $c) {
            if (!empty($c['name'])) $put('Contact: ' . $c['name'], ($c['relation'] ?? '') . (!empty($c['phone']) ? ' · ' . $c['phone'] : ''));
        }
        // Role-specific onboarding answers (dynamic keys).
        foreach (($extras['role_extras'] ?? []) as $k => $v) {
            if ($v === null || $v === '') continue;
            $put($labelise($k), is_bool($v) ? ($v ? 'Yes' : 'No') : $v);
        }
        // Any other top-level onboarding extras we didn't explicitly place.
        $known = ['address_line1', 'address_line2', 'city', 'province', 'postal_code', 'emergency_contact_name', 'emergency_contact_phone', 'extra_contacts', 'role_extras'];
        foreach ($extras as $k => $v) {
            if (in_array($k, $known, true) || $v === null || $v === '') continue;
            $put($labelise($k), is_bool($v) ? ($v ? 'Yes' : 'No') : $v);
        }

        return response()->json([
            'profile' => $p ? [
                'address' => $p->address,
                'date_of_birth' => $p->date_of_birth,
                'emergency_contact_name' => $p->emergency_contact_name,
                'emergency_contact_phone' => $p->emergency_contact_phone,
                'emergency_contact_relation' => $p->emergency_contact_relation,
            ] : null,
            'record' => $record,
            // Visible reference IDs at the active agency (App\Support\RefCode, 2026-10-14) — refA.
            'ref_codes' => (function () use ($request, $userId) {
                $a = (int) $this->getAgencyId($request);
                $c = [];
                if ($a) {
                    if (\App\Support\RefCode::isStaff($userId, $a)) $c['S'] = \App\Support\RefCode::ensureUser($userId, $a, 'S');
                    if (\App\Support\RefCode::isGuardian($userId, $a)) $c['P'] = \App\Support\RefCode::ensureUser($userId, $a, 'P');
                }
                return $c ?: (object) [];
            })(),
            // Raw structured fields for the editable form (so edits write back to
            // the SAME place the Full record reads from — profile_extras + users).
            'editable' => [
                'phone'          => $u->phone ?? null,
                'direct_phone'   => $extras['direct_phone'] ?? null,
                'home_phone'     => $extras['home_phone'] ?? null,
                'address_line1'  => $extras['address_line1'] ?? null,
                'address_line2'  => $extras['address_line2'] ?? null,
                'city'           => $extras['city'] ?? null,
                'province'       => $extras['province'] ?? null,
                'postal_code'    => $extras['postal_code'] ?? null,
                'date_of_birth'  => ($p->date_of_birth ?? null) ?: ($u->date_of_birth ?? null),
                'emergency_contact_name'     => ($p->emergency_contact_name ?? null) ?: ($extras['emergency_contact_name'] ?? null),
                'emergency_contact_phone'    => ($p->emergency_contact_phone ?? null) ?: ($extras['emergency_contact_phone'] ?? null),
                'emergency_contact_relation' => $p->emergency_contact_relation ?? null,
            ],
            'notes' => $notes,
        ]);
    }

    /** Upsert a user's profile extras. */
    public function updateUserProfile(Request $request, int $userId): JsonResponse
    {
        // Self-edit is always allowed (see updateUser). A centre director: their own
        // centre's people (manageGate, 2026-10-07).
        [, , $refusal] = $this->manageGate($request, $userId);
        if ($refusal) return $refusal;
        $data = $request->validate([
            // Core phone lives on the user row.
            'phone'         => ['sometimes', 'nullable', 'string', 'max:40'],
            'direct_phone'  => ['sometimes', 'nullable', 'string', 'max:40'],
            'home_phone'    => ['sometimes', 'nullable', 'string', 'max:40'],
            // Structured address (the Full-record source).
            'address'       => ['sometimes', 'nullable', 'string', 'max:300'],   // legacy single field
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:200'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:200'],
            'city'          => ['sometimes', 'nullable', 'string', 'max:80'],
            'province'      => ['sometimes', 'nullable', 'string', 'max:60'],
            'postal_code'   => ['sometimes', 'nullable', 'string', 'max:20'],
            'date_of_birth' => ['sometimes', 'nullable', 'date'],
            'emergency_contact_name'     => ['sometimes', 'nullable', 'string', 'max:160'],
            'emergency_contact_phone'    => ['sometimes', 'nullable', 'string', 'max:60'],
            'emergency_contact_relation' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        // What it was, for the audit trail (it used to log an empty payload).
        $snap = function () use ($userId) {
            $u0 = DB::table('users')->where('id', $userId)->first(['phone', 'profile_extras']);
            $x0 = json_decode((string) ($u0->profile_extras ?? ''), true) ?: [];
            $p0 = DB::table('user_profiles')->where('user_id', $userId)->first();
            $out = ['phone' => $u0->phone ?? null];
            foreach (['direct_phone', 'home_phone', 'address_line1', 'address_line2', 'city', 'province', 'postal_code', 'emergency_contact_name', 'emergency_contact_phone'] as $k) { $out[$k] = $x0[$k] ?? null; }
            foreach (['date_of_birth', 'emergency_contact_relation'] as $k) { $out[$k] = $p0->{$k} ?? null; }
            if ($out['date_of_birth']) { $out['date_of_birth'] = substr((string) $out['date_of_birth'], 0, 10); }
            return $out;
        };
        $profileBefore = $snap();

        // 1) Core phone on the user row.
        if (array_key_exists('phone', $data)) {
            DB::table('users')->where('id', $userId)->update(['phone' => $data['phone'], 'updated_at' => now()]);
        }

        // 2) profile_extras — the SAME place the Full record reads from, so edits
        //    actually show up there (this was the disconnect).
        $u = DB::table('users')->where('id', $userId)->first();
        $extras = [];
        if ($u && $u->profile_extras) {
            $decoded = json_decode((string) $u->profile_extras, true);
            if (is_array($decoded)) $extras = $decoded;
        }
        foreach (['direct_phone', 'home_phone', 'address_line1', 'address_line2', 'city', 'province', 'postal_code', 'emergency_contact_name', 'emergency_contact_phone'] as $k) {
            if (array_key_exists($k, $data)) {
                $extras[$k] = ($data[$k] === '' ? null : $data[$k]);
            }
        }
        DB::table('users')->where('id', $userId)->update(['profile_extras' => json_encode($extras), 'updated_at' => now()]);

        // 3) user_profiles — keep in sync for anything still reading it. Compose the
        //    flat address from the structured parts when those were supplied.
        $addr = $data['address'] ?? null;
        /* From ALL the stored parts, not only the ones in this request: emptying the city
           used to leave the old city in the flat address, because an empty request part
           was dropped and the flat value never recomposed (found 2026-10-06). */
        $partKeys = ['address_line1', 'address_line2', 'city', 'province', 'postal_code'];
        $touchedParts = (bool) array_intersect($partKeys, array_keys($data));
        $parts = array_filter(array_map(fn ($k) => $extras[$k] ?? null, $partKeys), fn ($v) => $v !== null && trim((string) $v) !== '');
        if ($touchedParts) $addr = $parts ? implode(', ', $parts) : null;
        $up = ['user_id' => $userId, 'updated_at' => now()];
        if ($addr !== null || $touchedParts) $up['address'] = $addr;
        foreach (['date_of_birth', 'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relation'] as $k) {
            if (array_key_exists($k, $data)) $up[$k] = $data[$k];
        }
        if (DB::table('user_profiles')->where('user_id', $userId)->exists()) {
            DB::table('user_profiles')->where('user_id', $userId)->update($up);
        } else {
            $up['created_at'] = now();
            DB::table('user_profiles')->insert($up);
        }

        $profileAfter = $snap();
        $pchanges = [];
        foreach ($profileAfter as $k => $v) {
            if ((string) ($profileBefore[$k] ?? '') !== (string) ($v ?? '')) { $pchanges[$k] = ['from' => $profileBefore[$k] ?? null, 'to' => $v]; }
        }
        $this->audit($request->user()->id, 'user.profile_updated', 'user', $userId,
            $pchanges ? ['summary' => 'Updated ' . implode(', ', array_keys($pchanges)), 'changes' => $pchanges] : ['summary' => 'Saved with no changes']);
        return response()->json(['message' => 'Profile saved', 'changed' => array_keys($pchanges)]);
    }

    /** Add a timestamped note to a user. */
    public function addUserNote(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (!$this->userBelongsToAgency($userId, $agencyId)) return response()->json(['message' => 'User not in your agency'], 403);
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $actor = $request->user();
        $name = trim((string) (($actor->first_name ?? '') . ' ' . ($actor->last_name ?? ''))) ?: ($actor->name ?? 'Admin');
        $id = DB::table('user_notes')->insertGetId([
            'user_id' => $userId,
            'note' => $data['note'],
            'created_by' => $actor->id,
            'created_by_name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit($actor->id, 'user.note_added', 'user', $userId, []);
        return response()->json(['message' => 'Note added', 'id' => $id]);
    }

    public function setUserRole(Request $request, int $userId): JsonResponse
    {
        // Editing your own roles doesn't require an active agency (a platform-level
        // superadmin has none). The "never strip the protected super-admin" guard
        // below still applies, so you can't accidentally lock yourself out.
        $agencyId = $this->getAgencyId($request);
        if ($userId !== (int) $request->user()->id && !$agencyId) {
            return response()->json(['message' => 'No agency access'], 403);
        }

        $data = $request->validate([
            'role' => ['required', 'in:agency_admin,centre_director,educator,auditor,platform_admin,home_visitor,sales_rep'],
            'centre_id' => ['nullable', 'integer'],
            'active' => ['nullable', 'boolean'],
            // A custom role (2026-11-28): one of THIS agency's, based on the role above. Omitted = the built-in role.
            'custom_role_id' => ['nullable', 'integer'],
        ]);
        $customRole = null;
        if (! empty($data['custom_role_id'])) {
            $customRole = $agencyId ? DB::table('roles')->where('id', (int) $data['custom_role_id'])->where('agency_id', $agencyId)
                ->where('is_system', false)->whereNull('deleted_at')->first() : null;
            if (! $customRole) {
                return response()->json(['message' => 'That custom role is not one of this agency\'s roles.'], 422);
            }
            if ($customRole->base_role !== $data['role'] || ! in_array($data['role'], \App\Support\CustomRoles::BASES, true)) {
                return response()->json(['message' => 'That custom role is based on ' . (\App\Support\CustomRoles::BASE_LABELS[$customRole->base_role] ?? $customRole->base_role) . ', so it can only be given with that role.'], 422);
            }
        }

        $callerIsPlatform = DB::table('role_assignments')
            ->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')
            ->where('active', true)
            ->exists();

        // v22p23: platform_admin role can only be granted by a platform_admin.
        // sales_rep too (2026-11-05 leak sweep): it is KiddieTrac's own sales team and opens the
        // platform CRM - every lead, prospect and bulk email - so an agency admin must not be able
        // to hand it to anyone, themselves included.
        if (in_array($data['role'], ['platform_admin', 'sales_rep'], true) && ! $callerIsPlatform) {
            return response()->json([
                'message' => 'Only platform admins can grant that role.',
                'errors' => ['role' => ['Insufficient privilege.']],
            ], 403);
        }

        /* The person must already be in this agency (2026-11-05 leak sweep). Any user id was
           accepted, so an admin could pull another agency's parent or staff member into theirs and
           then reach them with every "user in your agency" tool - reset password included. */
        if (! $callerIsPlatform && $userId !== (int) $request->user()->id
            && ! ($agencyId && $this->userBelongsToAgency($userId, (int) $agencyId))) {
            return response()->json(['message' => 'That person is not in your agency.'], 403);
        }

        if (!empty($data['centre_id'])) {
            $centre = DB::table('centres')->where('id', $data['centre_id'])->where('agency_id', $agencyId)->first();
            if (!$centre) return response()->json(['message' => 'Invalid centre'], 422);
        }

        // v22p23: scope handling mirrors createUser — platform_admin spans all
        // (both NULL); agency_admin scopes by agency only; others by centre too.
        $assignmentAgencyId = $data['role'] === 'platform_admin' ? null : $agencyId;
        $assignmentCentreId = (! in_array($data['role'], ['agency_admin', 'platform_admin', 'sales_rep'], true))
            ? ($data['centre_id'] ?? null)
            : null;

        DB::table('role_assignments')->updateOrInsert(
            [
                'user_id' => $userId,
                'role' => $data['role'],
                'agency_id' => $assignmentAgencyId,
                'centre_id' => $assignmentCentreId,
            ],
            ['active' => $data['active'] ?? true]
        );

        /* The custom role rides on EVERY row of that base role the person holds in this agency (2026-11-28), so they
           cannot be a full Educator at one centre and a narrowed one at the next; choosing the built-in role clears it.
           Only rows of a role a custom role can be based on, only this agency's. The role column never changes. */
        $customBefore = null;
        if ($assignmentAgencyId && in_array($data['role'], \App\Support\CustomRoles::BASES, true)) {
            $centreIdsHere = \App\Support\AgencyRole::centreIds((int) $assignmentAgencyId);
            $sameRole = DB::table('role_assignments')->where('user_id', $userId)->where('role', $data['role'])
                ->where(fn ($w) => $w->where('agency_id', $assignmentAgencyId)->orWhereIn('centre_id', $centreIdsHere ?: [0]));
            $customBefore = (clone $sameRole)->whereNotNull('custom_role_id')->value('custom_role_id');
            if ($customRole || $customBefore) {
                $sameRole->update(['custom_role_id' => $customRole ? (int) $customRole->id : null]);
            }
            \App\Support\UserRoles::forget($request);
        }

        \App\Support\HrTalent::coursesForUser((int) $userId);   // KiddieTrac HR: courses that go to everyone in this role
        $this->audit($request->user()->id, $customRole ? 'user.custom_role_set' : 'user.role_set', 'user', $userId,
            ($customRole || $customBefore) ? $data + ['custom_role_name' => $customRole->name ?? null, 'custom_role_before' => $customBefore ? (int) $customBefore : null] : $data);
        return response()->json(['message' => 'Role updated']);
    }

    // ════════════════════════════════════════════════════════════════
    //   FAMILIES
    // ════════════════════════════════════════════════════════════════

    public function listFamilies(Request $request)
    {
        [$agencyId, $centreIds, $wideScope] = $this->listScope($request);   // a director: own centres only
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);

        $centreFilter = $request->input('centre_id');
        // Families held on the agency waitlist (their centre closed) stay listed for agency admins (2026-11-24).
        $heldFamilies = $wideScope ? \App\Support\AgencyWaitlist::familyIds((int) $agencyId) : [];

        $query = DB::table('families')
            ->leftJoin('centres', 'centres.id', '=', 'families.centre_id')
            ->where(fn ($w) => $w->whereIn('families.centre_id', $centreIds ?: [0])->orWhereIn('families.id', $heldFamilies ?: [0]))
            ->whereNull('families.deleted_at')
            ->select('families.*', 'centres.name as centre_name');

        if ($centreFilter) {
            $query->where('families.centre_id', $centreFilter);
        }

        $families = $query->orderBy('families.family_name')->limit(200)->get();

        /* ── OUTSTANDING lives in TWO tables, with different vocabularies ──────────
           `invoices` are raised inside KiddieTrac and say sent / partial / overdue.
           `external_invoices` are pulled from the agency's own billing system (iLearn
           for agency 2) and say open / overdue. Reading only the first is why the
           Outstanding column was blank for a whole agency: agency 2 has 41 families
           and ONE native invoice against 400+ external ones, so every row showed a
           dash while real money was owed.

           Grouped queries rather than a lookup inside the map(): this list runs to
           200 families, and a per-family sum would be 200 round trips per table.
           (2026-08-25) */
        $famIds = $families->pluck('id')->map(fn ($v) => (int) $v)->all();
        $owedByFamily = [];

        foreach (DB::table('invoices')
            ->whereIn('family_id', $famIds ?: [0])
            ->whereIn('status', ['sent', 'partial', 'overdue'])
            ->groupBy('family_id')
            ->select('family_id', DB::raw('SUM(balance_due) as bal'))->get() as $r) {
            $owedByFamily[(int) $r->family_id] = (float) $r->bal;
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('external_invoices')) {
            foreach (DB::table('external_invoices')
                ->whereIn('family_id', $famIds ?: [0])
                // Everything that is not settled or cancelled. Listed explicitly so a
                // new status cannot silently start counting as paid.
                ->whereIn('status', ['open', 'overdue', 'partial', 'sent', 'unpaid'])
                ->groupBy('family_id')
                ->select('family_id', DB::raw('SUM(balance_due) as bal'))->get() as $r) {
                $owedByFamily[(int) $r->family_id] =
                    ($owedByFamily[(int) $r->family_id] ?? 0) + (float) $r->bal;
            }
        }

        /* ── Onboarding state, per family ──────────────────────────────────────
           Answers "did they get their invite, and did they act on it" without
           opening each family. Three signals, and they mean different things:

             users.status       not_invited | invited | active — was an invite sent
             users.onboarded_at set once they finish the onboarding flow
             email_logs         whether the welcome email actually left, or was
                                suppressed / failed on the way out

           The third matters because the first two can both look fine while the
           email never arrived — an agency on suppression, or a bounce. A family
           that has not onboarded reads very differently depending on whether we
           actually wrote to them.

           Grouped, like the balances above: this list runs to 200 families and a
           per-family lookup would be 200 round trips. */
        $guardianState = [];
        foreach (DB::table('guardians as g')
            ->join('users as u', 'u.id', '=', 'g.user_id')
            ->whereIn('g.family_id', $famIds ?: [0])
            ->get(['g.family_id', 'u.email', 'u.status', 'u.onboarded_at']) as $g) {
            $guardianState[(int) $g->family_id][] = $g;
        }

        $guardianEmails = [];
        foreach ($guardianState as $rows) {
            foreach ($rows as $r) {
                if ($r->email) {
                    $guardianEmails[strtolower($r->email)] = true;
                }
            }
        }
        /* BUG (fixed 2026-09-10): ONE welcome email now goes to BOTH parents, so its
           email_logs row records a comma-joined recipient list —
           "jessica@…, andrew@…". That broke this twice over: an exact
           `LOWER(to_email) IN (…)` never matched such a row so it was not even
           fetched, and the map was then keyed by the whole joined string, which no
           guardian lookup could ever hit. Both parents therefore came back
           'never_sent' and the family showed "No welcome sent" minutes after a
           successful send — the delivery was fine, the reading of it was not.

           The subject filter already narrows this to ~100 rows, so they are fetched
           and split here rather than matched in SQL: a LIKE per guardian address
           would be both slower and still wrong for a three-guardian family. */
        $welcomeSent = [];
        if ($guardianEmails) {
            foreach (DB::table('email_logs')
                ->where(function ($q) {
                    $q->where('subject', 'like', 'Welcome to%')
                      ->orWhere('subject', 'like', '%meet your child%');
                })
                ->orderBy('id')
                ->get(['to_email', 'status', 'created_at']) as $row) {
                foreach (explode(',', (string) $row->to_email) as $addr) {
                    $addr = strtolower(trim($addr));
                    if ($addr === '' || ! isset($guardianEmails[$addr])) {
                        continue;
                    }
                    // Last word wins: a later successful send supersedes an earlier
                    // suppression, which is exactly what a resend is for.
                    $welcomeSent[$addr] = [
                        'status' => $row->status,
                        'at' => $row->created_at,
                    ];
                }
            }
        }

        $result = $families->map(function ($f) use ($owedByFamily, $guardianState, $welcomeSent, $heldFamilies) {
            $childCount = DB::table('children')
                ->where('family_id', $f->id)
                ->whereNull('deleted_at')
                ->count();
            $guardianCount = DB::table('guardians')->where('family_id', $f->id)->count();
            // Suspended = at least one guardian account is blocked from logging in.
            $suspendedGuardians = DB::table('guardians')
                ->join('users', 'users.id', '=', 'guardians.user_id')
                ->where('guardians.family_id', $f->id)
                ->where('users.status', 'suspended')
                ->count();

            $gs = $guardianState[(int) $f->id] ?? [];
            $onboardedCount = 0;
            $invitedCount = 0;
            $mailTrouble = null;
            $lastMailAt = null;
            foreach ($gs as $g) {
                if ($g->onboarded_at) {
                    $onboardedCount++;
                } elseif (($g->status ?? '') === 'invited') {
                    $invitedCount++;
                }
                $log = $welcomeSent[strtolower((string) $g->email)] ?? null;
                if ($log) {
                    if (! $lastMailAt || $log['at'] > $lastMailAt) {
                        $lastMailAt = $log['at'];
                    }
                    if ($log['status'] !== 'sent' && ! $mailTrouble) {
                        $mailTrouble = $log['status'];       // suppressed / failed
                    }
                } elseif ($mailTrouble === null) {
                    $mailTrouble = 'never_sent';
                }
            }

            return [
                'id' => $f->id,
                'family_name' => $f->family_name,
                'centre_id' => $f->centre_id,
                // A family held on the agency waitlist has no provider: their old (closed) one is history (2026-11-24).
                'centre_name' => in_array((int) $f->id, $heldFamilies, true) ? \App\Support\AgencyWaitlist::NO_PROVIDER : $f->centre_name,
                'previous_centre_name' => in_array((int) $f->id, $heldFamilies, true) ? $f->centre_name : null,
                'primary_phone' => $f->primary_phone,
                'onboarding' => [
                    'guardians' => count($gs),
                    'onboarded' => $onboardedCount,
                    'invited' => $invitedCount,
                    'welcome_at' => $lastMailAt,
                    // null when every guardian got a clean send
                    'welcome_issue' => count($gs) ? $mailTrouble : null,
                ],
                'primary_email' => $f->primary_email,
                'city' => $f->city,
                'child_count' => $childCount,
                'guardian_count' => $guardianCount,
                'suspended' => $suspendedGuardians > 0,
                'waitlisted' => in_array((int) $f->id, $heldFamilies, true),
                'outstanding_balance' => round((float) ($owedByFamily[(int) $f->id] ?? 0), 2),
                'created_at' => $f->created_at,
            ];
        });

        $rows = $result->all();
        // Visible reference IDs (App\Support\RefCode, 2026-10-14) — refA.
        $refCodes = \App\Support\RefCode::families(array_column($rows, 'id'));
        foreach ($rows as &$refRow) { $refRow['ref_code'] = $refCodes[(int) $refRow['id']] ?? null; }
        unset($refRow);

        // v22p45: CSV export — ?format=csv
        if (strtolower((string) $request->query('format', '')) === 'csv') {
            $__fref = \App\Support\RefCode::families(array_map(fn ($f) => (int) ($f['id'] ?? 0), $rows));   // 2026-10-14
            return $this->streamCsv('families', [
                'ID', 'Family name', 'Centre', 'Primary email', 'Primary phone',
                'Address', 'City', 'Children', 'Guardians', 'Outstanding balance',
            ], array_map(fn ($f) => [
                $__fref[(int) ($f['id'] ?? 0)] ?? '',
                $f['family_name'] ?? '',
                $f['centre_name'] ?? '',
                $f['primary_email'] ?? '',
                $f['primary_phone'] ?? '',
                $f['address_line1'] ?? '',
                $f['city'] ?? '',
                $f['child_count'] ?? 0,
                $f['guardian_count'] ?? 0,
                $f['outstanding_balance'] ?? 0,
            ], $rows));
        }

        return response()->json(['families' => $rows]);
    }

    public function showFamily(Request $request, int $familyId): JsonResponse
    {
        /* listScope (2026-11-13): an agency admin exactly as before; a centre director - who now has the same
           Families screen - only the families of their own centres. Fails closed. Reading only: every change
           to a family stays an agency_admin route. */
        [$agencyId, $centreIds, $wideScope] = $this->listScope($request);
        if (! $agencyId) return response()->json(['message' => 'Not found'], 404);
        $heldFamilies = $wideScope ? \App\Support\AgencyWaitlist::familyIds((int) $agencyId) : [];   // waitlisted (2026-11-24)

        /* A de-enrolled family is RETAINED, not deleted — the records outlive the
           enrolment by years, and an admin has to be able to read them or the
           retention promise is meaningless. Opt-in per request rather than always,
           so ordinary screens keep excluding departed families by default and no
           existing list silently starts including them. (2026-08-25) */
        $wantArchived = $request->boolean('archived');

        $family = DB::table('families')
            ->where(fn ($w) => $w->whereIn('centre_id', $centreIds ?: [0])->orWhereIn('id', $heldFamilies ?: [0]))
            ->where('id', $familyId)
            ->when(! $wantArchived, fn ($q) => $q->whereNull('deleted_at'))
            ->first();

        if (!$family) return response()->json(['message' => 'Not found'], 404);

        $children = DB::table('children')
            ->where('family_id', $familyId)
            ->when(! $wantArchived, fn ($q) => $q->whereNull('deleted_at'))
            ->get();

        $guardians = DB::table('guardians')
            ->join('users', 'users.id', '=', 'guardians.user_id')
            ->where('guardians.family_id', $familyId)
            ->select('guardians.*', 'users.email', 'users.first_name', 'users.last_name', 'users.phone', 'users.phone2', 'users.phone2_type', 'users.phone2_ext', 'users.sex', 'users.status', 'users.photo_url')
            ->get();

        $emergency = DB::table('emergency_contacts')
            ->where('family_id', $familyId)
            ->get();

        /* Who closed this record, when, and why. Resolved here rather than handing the
           screen a bare user id it would have to chase — and the actor may since have been
           off-boarded, so a missing user degrades to "no longer with the agency" instead of
           a blank. Times are the agency's, never UTC. */
        $departure = null;
        if (($family->deleted_at ?? null) || ($family->departure_date ?? null)) {
            $tz = \App\Support\AgencyTime::tz((int) $agencyId);
            $byName = null;
            if ($family->departure_by_id ?? null) {
                $by = DB::table('users')->where('id', $family->departure_by_id)
                    ->first(['first_name', 'last_name', 'email', 'deleted_at']);
                if ($by) {
                    $byName = trim(($by->first_name ?? '') . ' ' . ($by->last_name ?? ''))
                        ?: ($by->email ?? null);
                    if ($by->deleted_at && $byName) { $byName .= ' (no longer with the agency)'; }
                }
            }
            $appliedAt = $family->departure_applied_at ?? $family->deleted_at ?? null;
            $departure = [
                'last_day' => $family->departure_date ?? null,
                'reason' => $family->departure_reason ?? null,
                'reason_code' => $family->departure_reason_code ?? null,
                'by_id' => $family->departure_by_id ?? null,
                'by_name' => $byName,
                'recorded_at' => $appliedAt
                    ? \Illuminate\Support\Carbon::parse($appliedAt)->setTimezone($tz)->toIso8601String()
                    : null,
                'scheduled' => ! ($family->departure_applied_at ?? null)
                    && (bool) ($family->departure_date ?? null)
                    && ! ($family->deleted_at ?? null),
            ];
        }

        // Visible reference IDs (App\Support\RefCode, 2026-10-14) — refA.
        $family->ref_code = \App\Support\RefCode::ensureFamily((int) $familyId);
        $refAgency = (int) DB::table('families')->where('id', $familyId)->value('ref_agency_id');
        $children = $children->map(function ($c) { $c->ref_code = \App\Support\RefCode::ensureChild((int) $c->id); return $c; });
        if ($refAgency) {
            $guardians = $guardians->map(function ($g) use ($refAgency) {
                $g->ref_code = \App\Support\RefCode::ensureUser((int) $g->user_id, $refAgency, 'P');
                $g->ref_codes = \App\Support\RefCode::userCodes((int) $g->user_id, $refAgency);
                return $g;
            });
        }

        return response()->json([
            'ref_code' => $family->ref_code,
            // The edit form locks its Provider field when this is true (see updateFamily).
            'provider_locked' => self::familyHasEnrolment((int) $familyId),
            'family' => $family,
            // So the screen can say plainly that this record has left.
            'is_archived' => (bool) ($family->deleted_at ?? null),
            'departed_at' => $family->deleted_at ?? null,
            'departure' => $departure,
            'children' => $children,
            'guardians' => $guardians,
            'emergency_contacts' => $emergency,
        ]);
    }

    /** Family (via centre) belongs to the caller's agency? Returns the family row or null. */
    private function familyInAgency(Request $request, int $familyId)
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return null;
        $centreIds = $this->getCentreIds($agencyId);
        return DB::table('families')->where('id', $familyId)
            ->where(fn ($w) => $w->whereIn('centre_id', $centreIds ?: [0])->orWhereIn('id', $this->heldFamilyIds($agencyId)))   // or held on the agency waitlist (provider closed, 2026-11-24)
            ->whereNull('deleted_at')->first();
    }

    /** Families held on THIS agency's waitlist after their provider closed (never [] => whereIn fails closed with [0]). */
    private function heldFamilyIds($agencyId): array
    {
        return $agencyId ? (\App\Support\AgencyWaitlist::familyIds((int) $agencyId) ?: [0]) : [0];
    }

    /** Edit a guardian's user (name/phone) + guardian row (relationship/pickup). */
    public function updateGuardian(Request $request, int $guardian): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        $centreIds = $this->getCentreIds($agencyId);
        $g = DB::table('guardians as gu')->join('families as f', 'f.id', '=', 'gu.family_id')
            ->where('gu.id', $guardian)->where(fn ($w) => $w->whereIn('f.centre_id', $centreIds ?: [0])->orWhereIn('f.id', $this->heldFamilyIds($agencyId)))->whereNull('f.deleted_at')   // or held on the agency waitlist (provider closed, 2026-11-24)
            ->select('gu.id', 'gu.user_id')->first();
        if (! $g) return response()->json(['message' => 'Guardian not in your agency'], 403);

        $data = $request->validate([
            'first_name'   => ['sometimes', 'string', 'max:80'],
            'last_name'    => ['sometimes', 'nullable', 'string', 'max:80'],
            'phone'        => ['sometimes', 'nullable', 'string', 'max:40'],
            // A second number and what it is — work numbers may carry an extension (2026-10-13).
            'phone2'       => ['sometimes', 'nullable', 'string', 'max:40'],
            'phone2_type'  => ['sometimes', 'nullable', 'in:mobile,home,work,other'],
            'phone2_ext'   => ['sometimes', 'nullable', 'string', 'max:10'],
            'sex'          => ['sometimes', 'nullable', 'in:Female,Male,Non-binary,Prefer not to say'],   // gender (2026-10-13)
            'relationship' => ['sometimes', 'string', 'max:40'],
            'can_pickup'   => ['sometimes', 'boolean'],
            'is_primary'   => ['sometimes', 'boolean'],
        ]);
        $userUpd = [];
        foreach (['first_name', 'last_name', 'phone', 'phone2', 'phone2_type', 'phone2_ext', 'sex'] as $k) { if (array_key_exists($k, $data)) $userUpd[$k] = $data[$k]; }
        if ($userUpd) { $userUpd['updated_at'] = now(); DB::table('users')->where('id', $g->user_id)->update($userUpd); }
        $gUpd = [];
        foreach (['relationship', 'can_pickup', 'is_primary'] as $k) { if (array_key_exists($k, $data)) $gUpd[$k] = $data[$k]; }
        if ($gUpd) DB::table('guardians')->where('id', $guardian)->update($gUpd);
        return response()->json(['ok' => true]);
    }

    private function emergencyRules(): array
    {
        return [
            'name'         => ['required', 'string', 'max:120'],
            'relationship' => ['nullable', 'string', 'max:60'],
            'phone'        => ['nullable', 'string', 'max:40'],
            'alt_phone'    => ['nullable', 'string', 'max:40'],
            // The second number's type, and an extension for a work number (2026-10-13).
            'alt_phone_type' => ['nullable', 'in:mobile,home,work,other'],
            'alt_phone_ext'  => ['nullable', 'string', 'max:10'],
            'email'        => ['nullable', 'email', 'max:180'],
            // A pick-up login: parent view minus billing (App\Support\PickupLogin).
            'give_login'   => ['nullable', 'boolean'],
            'can_pickup'   => ['nullable', 'boolean'],
        ];
    }

    /** Typed second number: keep the type only with a number, the ext only for work. */
    private function ecPhoneCols(array $d): array
    {
        $alt = trim((string) ($d['alt_phone'] ?? ''));
        $type = $alt !== '' ? ($d['alt_phone_type'] ?? 'mobile') : null;
        return ['alt_phone_type' => $type, 'alt_phone_ext' => ($type === 'work') ? (trim((string) ($d['alt_phone_ext'] ?? '')) ?: null) : null];
    }

    /** Grant / revoke the pick-up login for an emergency contact, and invite a new account. */
    private function syncPickupLogin(Request $request, int $agencyId, int $familyId, int $ecId, array $d, bool $invite = true): ?string
    {
        $want = ! empty($d['give_login']);
        $ec = DB::table('emergency_contacts')->where('id', $ecId)->first();
        if (! $want) {
            if ($ec && $ec->user_id) \App\Support\PickupLogin::revoke($agencyId, $familyId, $ecId, (int) $request->user()->id);
            return null;
        }
        $email = trim((string) ($d['email'] ?? ($ec->email ?? '')));
        if ($email === '') return 'An email address is needed to give a pick-up login.';
        $r = \App\Support\PickupLogin::grant($agencyId, $familyId, $ecId, $email, (string) ($d['name'] ?? $ec->name ?? ''), $d['relationship'] ?? ($ec->relationship ?? null), (int) $request->user()->id);
        if (! $r) return 'That email address does not look right.';
        if ($invite && ! empty($r['new'])) {
            $this->sendPickupWelcome($request, (int) $r['user_id'], $email, (string) ($d['name'] ?? 'there'), (int) $agencyId);
        }
        return null;
    }

    public function addEmergencyContact(Request $request, int $family): JsonResponse
    {
        if (! $this->familyInAgency($request, $family)) return response()->json(['message' => 'Family not in your agency'], 403);
        $data = $request->validate($this->emergencyRules());
        $id = DB::table('emergency_contacts')->insertGetId([
            'family_id' => $family, 'name' => $data['name'], 'relationship' => $data['relationship'] ?? null,
            'phone' => $data['phone'] ?? null, 'alt_phone' => $data['alt_phone'] ?? null,
            'email' => $data['email'] ?? null,
            'can_pickup' => ! empty($data['can_pickup']) || ! empty($data['give_login']), 'created_at' => now(), 'updated_at' => now(),
        ] + $this->ecPhoneCols($data));
        $warn = $this->syncPickupLogin($request, (int) $this->getAgencyId($request), $family, (int) $id, $data);
        return response()->json(['ok' => true, 'id' => $id, 'warning' => $warn], 201);
    }

    public function updateEmergencyContact(Request $request, int $id): JsonResponse
    {
        $ec = DB::table('emergency_contacts')->where('id', $id)->first();
        if (! $ec || ! $this->familyInAgency($request, (int) $ec->family_id)) return response()->json(['message' => 'Not in your agency'], 403);
        $data = $request->validate($this->emergencyRules());
        DB::table('emergency_contacts')->where('id', $id)->update([
            'name' => $data['name'], 'relationship' => $data['relationship'] ?? null,
            'phone' => $data['phone'] ?? null, 'alt_phone' => $data['alt_phone'] ?? null,
            'email' => $data['email'] ?? $ec->email,
            'can_pickup' => ! empty($data['can_pickup']) || ! empty($data['give_login']), 'updated_at' => now(),
        ] + $this->ecPhoneCols($data));
        // Only when the screen says so: an older client that never sends give_login leaves the login alone.
        $warn = array_key_exists('give_login', $data)
            ? $this->syncPickupLogin($request, (int) $this->getAgencyId($request), (int) $ec->family_id, $id, $data + ['email' => $ec->email])
            : null;
        return response()->json(['ok' => true, 'warning' => $warn]);
    }

    public function deleteEmergencyContact(Request $request, int $id): JsonResponse
    {
        $ec = DB::table('emergency_contacts')->where('id', $id)->first();
        if (! $ec || ! $this->familyInAgency($request, (int) $ec->family_id)) return response()->json(['message' => 'Not in your agency'], 403);
        DB::table('emergency_contacts')->where('id', $id)->delete();
        return response()->json(['ok' => true]);
    }

    /**
     * v22p11 — agency_admin can create a family at any centre in their agency.
     */
    /**
     * Which room does a newly-added child go into?
     *
     * Answered in this order:
     *   1. What the admin explicitly chose - provided it really is a room at this
     *      centre. A room id from anywhere else is ignored, never trusted.
     *   2. If the centre has exactly ONE active room, that room. There is no decision
     *      to make, and making somebody confirm it only adds a step they can skip -
     *      which is how a child ended up enrolled into nothing. Every centre in a
     *      home-childcare agency is one provider with one room, so this is the normal
     *      path here, not an edge case.
     *   3. Otherwise null, and the caller reports the child as unplaced. Choosing among
     *      several rooms on the admin's behalf would be a guess, and a child in the wrong
     *      room is worse than a child the system openly says still needs placing.
     */
    /**
     * GET /admin/centres/{centre}/rooms
     *
     * The rooms of ONE centre, each with the educators who hold it and how many
     * children are already enrolled. The family wizard needs this: it lets the admin
     * pick the centre, so it cannot use /director/rooms (which only ever answers for
     * the caller's own resolved centre).
     *
     * Scoped to the ACTIVE AGENCY and failing closed — a centre id from another
     * tenant returns 403, never that tenant's room names.
     */
    public function centreRooms(Request $request, int $centre): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) {
            return response()->json(['message' => 'No agency context'], 403);
        }

        $owns = \Illuminate\Support\Facades\DB::table('centres')
            ->where('id', $centre)->where('agency_id', $agencyId)->exists();
        if (! $owns) {
            return response()->json(['message' => 'Unknown centre for this agency'], 403);
        }

        $rooms = \Illuminate\Support\Facades\DB::table('rooms')
            ->where('centre_id', $centre)
            ->orderBy('age_min_months')
            ->get(['id', 'name', 'age_group', 'age_min_months', 'age_max_months', 'capacity']);

        $roomIds = $rooms->pluck('id')->all();
        if (! $roomIds) {
            return response()->json(['rooms' => []]);
        }

        $educators = \Illuminate\Support\Facades\DB::table('educator_rooms as er')
            ->join('users as u', 'u.id', '=', 'er.user_id')
            ->whereIn('er.room_id', $roomIds)
            ->get(['er.room_id', 'u.id', 'u.first_name', 'u.last_name', 'u.preferred_name'])
            ->groupBy('room_id');

        /* Headcount from enrollments, which is what the rosters and ratios read.
           Counting children.primary_room_id instead would report a room as fuller
           than every roster shows it. Open enrolments only. */
        $counts = \Illuminate\Support\Facades\DB::table('enrollments')
            ->whereIn('room_id', $roomIds)
            ->where(function ($q) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', \App\Support\AgencyTime::today());
            })
            ->groupBy('room_id')
            ->pluck(\Illuminate\Support\Facades\DB::raw('COUNT(*)'), 'room_id');

        return response()->json([
            'rooms' => $rooms->map(function ($r) use ($educators, $counts) {
                $eds = $educators[$r->id] ?? collect();

                return [
                    'id'         => (int) $r->id,
                    'name'       => $r->name,
                    'age_group'  => $r->age_group,
                    'age_min_months' => (int) $r->age_min_months,
                    'age_max_months' => (int) $r->age_max_months,
                    'capacity'   => (int) $r->capacity,
                    'enrolled'   => (int) ($counts[$r->id] ?? 0),
                    'educators'  => $eds->map(fn ($e) => trim(($e->preferred_name ?: $e->first_name) . ' ' . $e->last_name))->values()->all(),
                ];
            })->values(),
        ]);
    }

    private function resolveRoomForNewChild($centreRooms, $explicitRoomId): ?int
    {
        if ($explicitRoomId) {
            foreach ($centreRooms as $r) {
                if ((int) $r->id === (int) $explicitRoomId) {
                    return (int) $r->id;
                }
            }

            return null;   // not this centre's room - never silently accept it
        }

        return count($centreRooms) === 1 ? (int) $centreRooms[0]->id : null;
    }

    public function createFamily(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency context'], 403);

        /* THE ADD-FAMILY WIZARD (it sends `guardians`) requires the family's email and
           address (2026-10-13, Anthony: "primary email when entering a family needs to be
           mandatory … also make the address fields mandatory"). Other callers of this
           endpoint keep the old optional rules. */
        $wiz = $request->has('guardians');
        $need = $wiz ? 'required' : 'nullable';
        $data = $request->validate([
            'family_name' => ['required', 'string', 'max:120'],
            'centre_id' => ['required', 'integer'],
            'primary_email' => [$need, 'email', 'max:180'],
            'primary_phone' => ['nullable', 'string', 'max:40'],
            'address_line1' => [$need, 'string', 'max:200'],
            'address_line2' => ['nullable', 'string', 'max:200'],
            'city' => [$need, 'string', 'max:80'],
            'province' => [$need, 'string', 'max:40'],
            'postal_code' => [$need, 'string', 'max:12'],
            'country' => [$need, 'in:CA,US'],   // Canada / United States (2026-10-13)
            'preferred_lang' => ['nullable', 'string', 'max:10'],
            'billing_split' => ['nullable', 'in:single,split_50_50,custom'],
            'notes' => ['nullable', 'string'],
            /* Whether to email the family at all. The wizard now ASKS on its last step
               rather than deciding for the person filling it in: a family entered from a
               paper form weeks before they start should not be emailed a password today.
               Defaults TRUE so every other caller — and the old single-step form — keeps
               behaving exactly as before. (Anthony, 2026-09-09) */
            'send_welcome' => ['sometimes', 'boolean'],
            // v22p36: optional nested guardians + children for the multi-step wizard.
            // Omitting them keeps the legacy single-step behaviour (family only).
            'guardians' => ['nullable', 'array'],
            // The FIRST guardian needs an email (their login); any other guardian may
            // have none — they are then on the family without a login (2026-10-13).
            'guardians.*.email' => ['nullable', 'email', 'max:180'],
            'guardians.0.email' => ['required_with:guardians', 'email', 'max:180'],
            'guardians.*.first_name' => ['required_with:guardians', 'string', 'max:80'],
            'guardians.*.last_name' => ['nullable', 'string', 'max:80'],
            'guardians.*.phone' => ['nullable', 'string', 'max:40'],
            'guardians.*.phone2' => ['nullable', 'string', 'max:40'],
            'guardians.*.phone2_type' => ['nullable', 'in:mobile,home,work,other'],
            'guardians.*.phone2_ext' => ['nullable', 'string', 'max:10'],
            'guardians.*.sex' => ['nullable', 'in:Female,Male,Non-binary,Prefer not to say'],   // gender (2026-10-13)
            'guardians.*.relationship' => ['nullable', 'in:mother,father,guardian,grandparent,foster,other'],
            'guardians.*.is_primary' => ['nullable', 'boolean'],
            'guardians.*.can_pickup' => ['nullable', 'boolean'],
            'children' => ['nullable', 'array'],
            'children.*.first_name' => ['required_with:children', 'string', 'max:80'],
            'children.*.last_name' => ['required_with:children', 'string', 'max:80'],
            'children.*.preferred_name' => ['nullable', 'string', 'max:80'],
            'children.*.date_of_birth' => ['required_with:children', 'date'],
            'children.*.gender' => ['nullable', 'in:female,male,non_binary,prefer_not_to_say,other'],
            'children.*.enrollment_status' => ['nullable', 'in:waitlist,enrolled,withdrawn,graduated'],
            /* Where the child actually goes. This did not exist, which is the whole bug:
               the wizard could not send a room even if the admin had picked one, so every
               child created through this endpoint came out enrolled into nothing. */
            'children.*.room_id' => ['nullable', 'integer'],
            /* The usual hours, asked for while the child is being added rather than left
               to a later edit that never happens. Wall-clock and stored as typed —
               see the note on the child record's own fields. */
            'children.*.expected_dropoff_time' => ['nullable', 'date_format:H:i'],
            'children.*.expected_pickup_time' => ['nullable', 'date_format:H:i'],
            /* WHICH DAYS THE CHILD ACTUALLY ATTENDS.

               Was hardcoded Mon-Fri below, so a three-day child was counted in every
               roster, ratio and headcount for five and only a later visit to the
               care-schedule editor could correct it -- which nobody makes for a record
               that already looks right. The wizard now asks. Omitted keeps the old
               Mon-Fri, so every other caller behaves exactly as before. */
            'children.*.schedule' => ['nullable', 'array'],
            'children.*.schedule.*' => ['string', 'in:mon,tue,wed,thu,fri,sat,sun'],
            // v22p… onboarding wizard — rich child + emergency-contact data.
            'children.*.allergies' => ['nullable', 'string', 'max:1000'],
            'children.*.dietary_restrictions' => ['nullable', 'string', 'max:1000'],
            'children.*.medical_notes' => ['nullable', 'string', 'max:2000'],
            'children.*.doctor_name' => ['nullable', 'string', 'max:120'],
            'children.*.doctor_phone' => ['nullable', 'string', 'max:40'],
            'children.*.school' => ['nullable', 'string', 'max:160'],
            'emergency_contacts' => ['nullable', 'array'],
            'emergency_contacts.*.name' => ['required_with:emergency_contacts', 'string', 'max:120'],
            'emergency_contacts.*.relationship' => ['nullable', 'string', 'max:60'],
            'emergency_contacts.*.phone' => ['nullable', 'string', 'max:40'],
            'emergency_contacts.*.alt_phone' => ['nullable', 'string', 'max:40'],
            'emergency_contacts.*.can_pickup' => ['nullable', 'boolean'],
            'emergency_contacts.*.alt_phone_type' => ['nullable', 'in:mobile,home,work,other'],
            'emergency_contacts.*.alt_phone_ext' => ['nullable', 'string', 'max:10'],
            'emergency_contacts.*.email' => ['nullable', 'email', 'max:180'],
            'emergency_contacts.*.give_login' => ['nullable', 'boolean'],
        ]);

        // Centre must belong to this agency.
        $centreOwned = DB::table('centres')
            ->where('id', $data['centre_id'])
            ->where('agency_id', $agencyId)
            ->whereNull('deleted_at')
            ->exists();
        if (! $centreOwned) {
            return response()->json([
                'message' => 'Centre not in your agency.',
                'errors' => ['centre_id' => ['You do not have access to that centre.']],
            ], 422);
        }

        /* READD-GUARD: this household is already on file, de-enrolled — restore it
           rather than building a second record.

           Two iLearn families were re-created from scratch after being de-enrolled
           (one of them the same day), because until now there was no way to bring a
           de-enrolled family back. The duplicate check warns about this, but a warning on
           a screen can be scrolled past; this cannot. (2026-08-30)

           EMAIL only, on purpose. It is the field that identifies a household. Matching on
           family_name would refuse unrelated families who happen to share a surname —
           Test Agency has seven such pairs — and a guard that fires wrongly is a guard
           people learn to route around.

           Overridable: two genuinely different households can share one address. */
        $newEmail = trim((string) ($data['primary_email'] ?? ''));
        if ($newEmail !== '' && ! $request->boolean('allow_duplicate')) {
            $priorId = DB::table('families')
                ->whereIn('centre_id', $this->getCentreIds($agencyId) ?: [0])
                ->whereNotNull('deleted_at')
                ->whereRaw('LOWER(primary_email) = ?', [mb_strtolower($newEmail)])
                ->orderByDesc('id')
                ->first(['id', 'family_name', 'departure_date']);

            if ($priorId) {
                return response()->json([
                    'message' => trim($priorId->family_name ?: 'This family')
                        . ' is already on file as de-enrolled'
                        . ($priorId->departure_date
                            ? ' (last day ' . substr((string) $priorId->departure_date, 0, 10) . ')'
                            : '')
                        . '. Restore that record instead of creating a new one, so the '
                        . 'children keep their attendance, logs, invoices and documents.',
                    'code' => 'family_deenrolled_exists',
                    'family_id' => (int) $priorId->id,
                    // What the screen should offer, and how to proceed anyway.
                    'restore_url' => '/admin/families/' . (int) $priorId->id . '/restore',
                    'override_with' => 'allow_duplicate',
                ], 409);
            }
        }

        /* The rooms this centre actually has. Used to validate an explicit choice and,
           when there is only one, to make the choice nobody should have to make. */
        $centreRooms = DB::table('rooms')
            ->where('centre_id', $data['centre_id'])
            ->where('active', 1)
            ->orderBy('id')
            ->get(['id', 'name', 'age_min_months', 'age_max_months']);

        $guardians = $data['guardians'] ?? [];
        $children = $data['children'] ?? [];
        $emergency = $data['emergency_contacts'] ?? [];
        unset($data['guardians'], $data['children'], $data['emergency_contacts']);

        // Reject duplicate guardian emails within the same submission so we do
        // not create two guardian rows that collapse onto one user.
        $seenEmails = [];
        foreach ($guardians as $g) {
            $em = strtolower(trim((string) ($g['email'] ?? '')));
            if ($em === '') { continue; }   // a guardian with no email is not a duplicate of anybody
            if (isset($seenEmails[$em])) {
                return response()->json([
                    'message' => 'Duplicate guardian email in submission: '.$g['email'],
                    'errors' => ['guardians' => ['Each guardian must have a unique email address.']],
                ], 422);
            }
            $seenEmails[$em] = true;
        }

        $newGuardians = [];   // freshly-created guardians to invite by email
        try {
            $unplaced = [];
            $linkedTemp = [];   // temporary (forms-only) accounts this family took in — App\Support\TempGuardians
            $pickupInvites = []; // emergency contacts given a pick-up login (App\Support\PickupLogin)
            $result = DB::transaction(function () use ($data, $guardians, $children, $emergency, $agencyId, $centreRooms, &$newGuardians, &$unplaced, &$linkedTemp, &$pickupInvites) {
                /* BUG (fixed 2026-09-09): this merged the WHOLE validated payload into the
                   insert, so every validated key had to also be a `families` column. It
                   stopped being true the moment `send_welcome` was added to the rules —
                   a flag about what to do AFTER creating the family, not a field of it —
                   and from then on the New-family wizard could not create anything at
                   all: "Unknown column 'send_welcome' in 'INSERT INTO'", on every
                   attempt. Nothing else posts that flag, which is why the sync and
                   onboarding paths kept working and this went unnoticed.

                   Keeping only real columns makes the whole class of bug impossible:
                   the next flag added to the rules is ignored here instead of breaking
                   the endpoint. $data itself is left alone — $sendWelcome is read from
                   it further down. */
                $famColumns = \Illuminate\Support\Facades\Schema::getColumnListing('families');
                $famRow = array_intersect_key($data, array_flip($famColumns));

                $famId = DB::table('families')->insertGetId(array_merge($famRow, [
                    'preferred_lang' => $data['preferred_lang'] ?? 'en-CA',
                    'billing_split' => $data['billing_split'] ?? 'single',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));

                $guardianIds = [];
                foreach (array_values($guardians) as $i => $g) {
                    $email = strtolower(trim((string) ($g['email'] ?? '')));
                    /* Reuse an existing (non-deleted) account with this email — but only
                       one that ALREADY BELONGS TO THIS AGENCY, and never by rewriting who
                       they are.

                       BUG (found 2026-09-10): this matched on email alone and then wrote
                       the wizard's guardian name and phone onto whatever account held that
                       address. An email is not an identity here — the portal deliberately
                       allows several accounts per address ("multiple accounts per email"),
                       and one address can legitimately exist in two different agencies.
                       So a New-family submitted in agency A, naming a guardian whose email
                       happens to belong to an account in agency B, renamed that account.
                       That is exactly what happened to the platform admin: creating a test
                       family whose guardian used his address turned "Anthony Hosein" into
                       "Test Guardian" portal-wide, and attached him to that agency, which
                       then pulled him into the demo seeder's avatar sweep and replaced his
                       photo too. One wizard submit, and the super admin's identity was
                       gone from every screen in the product.

                       Two rules now, both needed:
                       - SCOPE: only an account already active in THIS agency is reused. An
                         account belonging elsewhere is not ours to touch, so a NEW account
                         is created for this household instead (the shared-address case the
                         platform already supports).
                       - NEVER RENAME: an existing account's name and phone are left exactly
                         as they are. The wizard is describing a new household, not
                         correcting the record of someone who already has a login. Filling
                         in a BLANK field is safe and still helpful; overwriting a set one
                         never is. */
                    // No email: nobody to match — always a new, login-less guardian.
                    $existing = $email === '' ? null : DB::table('users as u')
                        ->whereRaw('LOWER(u.email) = ?', [$email])
                        ->whereNull('u.deleted_at')
                        ->where(function ($q) use ($agencyId) {
                            $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('role_assignments as ra')
                                ->whereColumn('ra.user_id', 'u.id')->where('ra.active', 1)
                                ->where('ra.agency_id', $agencyId))
                              ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('guardians as g')
                                ->join('families as f', 'f.id', '=', 'g.family_id')
                                ->join('centres as c', 'c.id', '=', 'f.centre_id')
                                ->whereColumn('g.user_id', 'u.id')->whereNull('f.deleted_at')
                                ->where('c.agency_id', $agencyId));
                        })
                        ->first();
                    if ($existing) {
                        $uid = (int) $existing->id;
                        /* A TEMPORARY PARENT joins this family (2026-10-13). The account the
                           forms feature made for this address is the same person, so it is
                           linked here — its signed forms come with it — rather than a second
                           login being created. One that was never invited (no usable
                           password) is invited now exactly like a brand-new guardian. */
                        if (\App\Support\TempGuardians::isTemporary((int) $agencyId, $uid)) {
                            $linkedTemp[] = ['id' => $uid, 'email' => $existing->email, 'name' => trim(($existing->first_name ?? '') . ' ' . ($existing->last_name ?? ''))];
                            if (($existing->status ?? '') === 'not_invited') {
                                // Invited with a set-password link below; the password itself is left alone (2026-11-27).
                                DB::table('users')->where('id', $uid)->update(['status' => 'invited', 'updated_at' => now()]);
                                $newGuardians[] = ['uid' => $uid, 'email' => $existing->email, 'first_name' => $existing->first_name ?: ($g['first_name'] ?? '')];
                            }
                        }
                        // Blanks only. A value that is already set is never overwritten.
                        $fill = [];
                        foreach (['first_name', 'last_name', 'phone', 'phone2', 'phone2_type', 'phone2_ext', 'sex'] as $col) {
                            if (trim((string) ($existing->$col ?? '')) === '' && trim((string) ($g[$col] ?? '')) !== '') {
                                $fill[$col] = $g[$col];
                            }
                        }
                        if ($fill) {
                            DB::table('users')->where('id', $uid)->update($fill + ['updated_at' => now()]);
                        }
                    } else {
                        $uid = (int) DB::table('users')->insertGetId([
                            // users.email is NOT NULL: a guardian without one is stored blank.
                            'email' => $email === '' ? '' : $g['email'],
                            // Nobody knows it: the welcome carries a set-password link (2026-11-27).
                            'password' => \App\Support\SetPasswordLink::unusablePassword(),
                            'first_name' => $g['first_name'],
                            'last_name' => $g['last_name'] ?? '',
                            'phone' => $g['phone'] ?? null,
                            'phone2' => $g['phone2'] ?? null,
                            'phone2_type' => ! empty($g['phone2']) ? ($g['phone2_type'] ?? 'mobile') : null,
                            'phone2_ext' => (! empty($g['phone2']) && ($g['phone2_type'] ?? '') === 'work') ? ($g['phone2_ext'] ?? null) : null,
                            'sex' => $g['sex'] ?? null,
                            'locale' => 'en-CA',
                            'timezone' => 'America/Toronto',
                            // No email = no login to invite them to.
                            'status' => $email === '' ? 'not_invited' : 'invited',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        if ($email !== '') {
                            $newGuardians[] = ['uid' => $uid, 'email' => $g['email'], 'first_name' => $g['first_name']];
                        }
                    }

                    DB::table('role_assignments')->updateOrInsert(
                        ['user_id' => $uid, 'role' => 'guardian', 'agency_id' => $agencyId, 'centre_id' => null],
                        ['active' => true, 'created_at' => now()]
                    );

                    $isPrimary = ! empty($g['is_primary']) || $i === 0;
                    DB::table('guardians')->updateOrInsert(
                        ['family_id' => $famId, 'user_id' => $uid],
                        [
                            'relationship' => $g['relationship'] ?? 'guardian',
                            'is_primary' => $isPrimary,
                            'can_pickup' => array_key_exists('can_pickup', $g) ? (bool) $g['can_pickup'] : true,
                            'can_receive_billing' => true,
                            'billing_share_pct' => $isPrimary ? 100.00 : 0.00,
                            'created_at' => now(),
                        ]
                    );
                    $guardianIds[] = $uid;
                }

                $childIds = [];
                foreach ($children as $c) {
                    $status = $c['enrollment_status'] ?? 'enrolled';
                    $roomId = $this->resolveRoomForNewChild($centreRooms, $c['room_id'] ?? null);
                    $cid = (int) DB::table('children')->insertGetId([
                        /* Set HERE, not in a follow-up update. Half the portal reads
                           children.primary_room_id (the educator's room list, ratios, the
                           day brief) and half INNER JOINs enrollments (centre roster, room
                           roster, QR check-in). A child missing either one is invisible to
                           that half — which is how a child could be marked "enrolled" and
                           still not appear in her own educator's list. */
                        'primary_room_id' => $roomId,
                        'family_id' => $famId,
                        'first_name' => $c['first_name'],
                        'last_name' => $c['last_name'],
                        'preferred_name' => $c['preferred_name'] ?? $c['first_name'],
                        'date_of_birth' => $c['date_of_birth'],
                        'gender' => $c['gender'] ?? 'prefer_not_to_say',
                        'photo_url' => $c['photo_url'] ?? null,
                        // allergies + dietary_restrictions are JSON (json_valid CHECK) — store as arrays.
                        'allergies' => ! empty($c['allergies']) ? json_encode(array_values(array_filter(array_map('trim', explode(',', (string) $c['allergies']))))) : null,
                        'dietary_restrictions' => ! empty($c['dietary_restrictions']) ? json_encode(array_values(array_filter(array_map('trim', explode(',', (string) $c['dietary_restrictions']))))) : null,
                        'medical_notes' => $c['medical_notes'] ?? null,
                        'doctor_name' => $c['doctor_name'] ?? null,
                        'doctor_phone' => $c['doctor_phone'] ?? null,
                        'school' => $c['school'] ?? null,
                        'expected_dropoff_time' => $c['expected_dropoff_time'] ?? null,
                        'expected_pickup_time' => $c['expected_pickup_time'] ?? null,
                        'preferred_lang' => 'en-CA',
                        'enrollment_status' => $status,
                        'enrolled_at' => $status === 'enrolled' ? \App\Support\AgencyTime::today() : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $childIds[] = $cid;

                    /* The enrolment row is the OTHER half of being in a room.
                       A waitlisted child correctly has neither — they have not started. */
                    if ($roomId && $status === 'enrolled') {
                        /* The days as chosen, in WEEK ORDER and de-duplicated -- the value
                           is read back by CareSchedule and shown to people, and a client
                           is free to post ["fri","mon","mon"].

                           An absent or EMPTY list falls back to Mon-Fri rather than being
                           written as []. That is not politeness: CareSchedule treats an
                           empty schedule as "every day" (so the rows that predate this
                           feature still render), which means storing [] would say the
                           exact opposite of "attends no days". The wizard blocks empty at
                           the last step; this is the belt for every other caller. */
                        $days = array_values(array_intersect(
                            \App\Support\CareSchedule::DAYS,
                            array_map('strval', (array) ($c['schedule'] ?? []))
                        ));
                        if (! $days) {
                            $days = ['mon', 'tue', 'wed', 'thu', 'fri'];
                        }

                        DB::table('enrollments')->insert([
                            'child_id' => $cid,
                            'room_id' => $roomId,
                            /* The CENTRE'S day, not the server's. app.timezone is UTC,
                               so after ~8pm Toronto now()->toDateString() returns
                               tomorrow — and a roster filtering start_date <= today
                               then skips the child for their whole first day, with
                               nothing anywhere to say why. Verified: a child added at
                               23:56 Toronto was given a start_date of the 10th. */
                            'start_date' => \App\Support\AgencyTime::todayForCentre((int) $data['centre_id']),
                            'schedule' => json_encode($days),
                            'monthly_fee' => 0.00,
                            'cwelcc_eligible' => 1,
                            'created_at' => now(),
                        ]);
                    } elseif ($status === 'enrolled') {
                        /* Enrolled but unplaced. Reported rather than swallowed: this is
                           the state that looks correct on the family record and is missing
                           everywhere the child is supposed to appear. */
                        $unplaced[] = trim($c['first_name'].' '.$c['last_name']);
                    }
                }

                $emergencyIds = [];
                if (\Illuminate\Support\Facades\Schema::hasTable('emergency_contacts')) {
                    foreach ($emergency as $ec) {
                        $ecId = (int) DB::table('emergency_contacts')->insertGetId([
                            'family_id' => $famId,
                            'name' => $ec['name'],
                            'relationship' => $ec['relationship'] ?? null,
                            'phone' => $ec['phone'] ?? null,
                            'alt_phone' => $ec['alt_phone'] ?? null,
                            'email' => $ec['email'] ?? null,
                            'can_pickup' => ! empty($ec['can_pickup']) || ! empty($ec['give_login']),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ] + $this->ecPhoneCols($ec));
                        $emergencyIds[] = $ecId;
                        // A pick-up login (parent view minus billing); the invite goes with the others below.
                        if (! empty($ec['give_login']) && ! empty($ec['email'])) {
                            $pl = \App\Support\PickupLogin::grant((int) $agencyId, (int) $famId, $ecId, (string) $ec['email'], (string) $ec['name'], $ec['relationship'] ?? null, null);
                            if ($pl && ! empty($pl['new'])) {
                                $pickupInvites[] = ['uid' => (int) $pl['user_id'], 'email' => $ec['email'], 'name' => $ec['name']];
                            }
                        }
                    }
                }

                return ['family_id' => $famId, 'guardian_ids' => $guardianIds, 'child_ids' => $childIds];
            });
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Could not create family: '.$e->getMessage(),
            ], 500);
        }

        $this->audit($request->user()->id, 'create_family', 'family', $result['family_id'], [
            'centre_id' => $data['centre_id'],
            'guardians' => count($result['guardian_ids']),
            'children' => count($result['child_ids']),
            'unplaced_children' => $unplaced,
        ]);

        /* Tell the office. The audit log recorded this already, but an audit log is a
           forensic tool — nobody watches it, and until now a family arriving was learned
           about by noticing a count had gone up. (2026-08-27) */
        \App\Services\FamilyJoinedNotice::fire(
            (int) $result['family_id'],
            $request->user()->id ?? null
        );

        // Invite each NEW guardian by email — login + a nudge to complete their
        // family profile (onboarding). Uses AccountNotice (carries X-KT-Invite so
        // it reaches a not-yet-onboarded user); agency suppression still applies.
        /* Absent means yes — see the note on the validation rule above. */
        $sendWelcome = ! array_key_exists('send_welcome', $data) || (bool) $data['send_welcome'];

        $invited = 0;
        foreach (($sendWelcome ? $newGuardians : []) as $g) {
            // A one-time "Set your password" link, never a password (2026-11-27).
            $ok = $this->sendAccountEmail(
                $g['email'],
                $g['first_name'] ?: 'there',
                'Welcome to Kiddietrac — set up your family account',
                "You've been added to Kiddietrac by your childcare provider.\n\n"
                . "Your sign-in email: {$g['email']}\n\n"
                . "Use the button below to choose your own password, then sign in with your email and that password. "
                . "The link works once and expires in " . \App\Support\SetPasswordLink::DAYS . " days; after that, use \"Forgot password\" on the sign-in page.\n\n"
                . "On your first sign-in you'll be guided through a short setup to review your family "
                . "details, add anything missing, and upload a profile photo.",
                null,
                'Set your password',
                \App\Support\SetPasswordLink::issue((int) $g['uid'], (string) $g['email'], $request->ip())
            );
            if ($ok) $invited++;
        }
        foreach (($sendWelcome ? $pickupInvites : []) as $pi) {
            $ok = $this->sendPickupWelcome($request, (int) $pi['uid'], (string) $pi['email'], (string) ($pi['name'] ?: 'there'), (int) $agencyId);
            if ($ok) $invited++;
        }

        // Provider welcome email — a warm intro to the child's provider (bio,
        // photo, contacts + escalation, what-to-expect). Best-effort; normal
        // agency suppression applies (so a suppressed agency stays quiet until
        // it goes live). Sent to ALL guardians on the family, new or existing.
        try {
            /* Held back by the same choice as the invite above: "do not welcome them yet"
               has to mean BOTH emails, or the family gets a warm introduction to a login
               they were never sent. An empty recipient list rather than an early return,
               so the audit/logging below behaves identically either way. */
            $allGuardianEmails = ! $sendWelcome ? [] : DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')
                ->where('g.family_id', $result['family_id'])->whereNotNull('u.email')->where('u.email', '!=', '')
                ->get(['u.email', 'u.first_name'])
                ->map(fn ($r) => ['email' => $r->email, 'first_name' => $r->first_name])->all();
            $this->sendProviderWelcomeToFamily(
                (int) $data['centre_id'], $agencyId, $allGuardianEmails,
                DB::table('children')->whereIn('id', $result['child_ids'])->pluck('first_name')->all()
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Provider welcome email failed: ' . $e->getMessage());
        }

        foreach ($linkedTemp as $lt) {
            try {
                \App\Support\Audit::write([
                    'user_id' => $request->user()->id ?? null, 'agency_id' => $agencyId,
                    'action' => 'user.temp_linked', 'entity_type' => 'family', 'entity_id' => (int) $result['family_id'],
                    'payload' => json_encode(['user_id' => $lt['id'], 'email' => $lt['email'],
                        'summary' => 'Linked the temporary (forms-only) parent account ' . $lt['email'] . ' to this new family; their forms stay with them.']),
                    'created_at' => now(),
                ]);
            } catch (\Throwable $e) {
            }
        }

        return response()->json([
            'linked_temp_guardians' => $linkedTemp,
            'family' => DB::table('families')->where('id', $result['family_id'])->first(),
            'guardians' => count($result['guardian_ids']),
            'children' => count($result['child_ids']),
            // The new children's ids, in the order they were sent - the wizard files each one's immunization record (2026-10-28).
            'child_ids' => array_values($result['child_ids']),
            'invited' => $invited,
            // So the confirmation can say "no email sent" instead of "0 invites sent",
            // which reads like a failure rather than the choice it was.
            'welcome_suppressed' => ! $sendWelcome,
            /* The caller needs to know if anybody landed nowhere, so it can say so rather
               than report a clean success over a child no educator can see. */
            'unplaced' => $unplaced,
            'message' => $unplaced
                ? 'Family created, but '.implode(' and ', $unplaced).' still needs a room.'
                : 'Family created',
        ], 201);
    }

    /**
     * v22p11 — agency_admin can edit any family in their agency.
     */
    /** Has any child in this family ever been enrolled (a placement, current or past)? */
    public static function familyHasEnrolment(int $familyId): bool
    {
        return DB::table('enrollments as e')->join('children as c', 'c.id', '=', 'e.child_id')
            ->where('c.family_id', $familyId)->exists();
    }

    public function updateFamily(Request $request, int $familyId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        $centreIds = $this->getCentreIds($agencyId);

        $family = DB::table('families')
            ->where(fn ($w) => $w->whereIn('centre_id', $centreIds ?: [0])->orWhereIn('id', $this->heldFamilyIds($agencyId)))   // or held on the agency waitlist (provider closed, 2026-11-24)
            ->where('id', $familyId)
            ->whereNull('deleted_at')
            ->first();
        if (! $family) return response()->json(['message' => 'Not found'], 404);

        $data = $request->validate([
            'family_name' => ['sometimes', 'string', 'max:120'],
            'centre_id' => ['sometimes', 'integer'],
            'primary_email' => ['sometimes', 'nullable', 'email', 'max:180'],
            'primary_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:200'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:200'],
            'city' => ['sometimes', 'nullable', 'string', 'max:80'],
            'province' => ['sometimes', 'nullable', 'string', 'max:40'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:12'],
            'country' => ['sometimes', 'nullable', 'in:CA,US'],
            'preferred_lang' => ['sometimes', 'nullable', 'string', 'max:10'],
            'billing_split' => ['sometimes', 'string', 'max:20'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);
        /* The split is set on its own endpoint now (Families -> Billing split, App\Support\BillingSplit, 2026-10-30): a
           family form never overwrites it, and an older screen still sending the v1 field cannot undo a v2 setting. */
        if (array_key_exists('billing_split', $data)
            && (! in_array($data['billing_split'], ['single', 'split_50_50', 'custom'], true) || DB::table('family_billing_splits')->where('family_id', $familyId)->exists())) {
            unset($data['billing_split']);
        }

        /* A PROVIDER CHANGE IS A MOVE, NOT AN EDIT (2026-10-09: "when a child was enrolled
           to a provider initially and needs to move to a new provider dont allow the family
           record to edit and change the provider and force this to use the new provider
           function"). Changing families.centre_id here moved the family's label and nothing
           else: the children stayed enrolled in the old provider's rooms (on the old roster,
           in a room of a provider they no longer belong to — enr#66 all over again), no
           parent letter, no notice to either educator, no placement history. Once any child
           in the family has an enrolment, the only way to another provider is Families →
           ⋮ → Move to another provider (ChildController::familyTransfer), which does all of
           that in one transaction. Before the first enrolment it is still a plain setting. */
        if (array_key_exists('centre_id', $data) && (int) $data['centre_id'] !== (int) $family->centre_id
            && self::familyHasEnrolment((int) $familyId)) {
            return response()->json([
                'message' => 'This family already has a child enrolled with their provider. To change provider, use Families → ⋮ → Move to another provider, so the children move rooms, parents are told and the history is kept.',
                'errors' => ['centre_id' => ['Use "Move to another provider" to change this family\'s provider.']],
                'use' => 'move_to_another_provider',
            ], 422);
        }

        // If centre is being moved, verify the new centre is in this agency too.
        if (isset($data['centre_id']) && ! in_array((int) $data['centre_id'], $centreIds, true)) {
            return response()->json([
                'message' => 'Cannot move family to a centre outside your agency.',
                'errors' => ['centre_id' => ['Centre not in your agency.']],
            ], 422);
        }

        $data['updated_at'] = now();
        DB::table('families')->where('id', $familyId)->update($data);

        $this->audit($request->user()->id, 'update_family', 'family', $familyId, array_keys($data));

        return response()->json([
            'family' => DB::table('families')->where('id', $familyId)->first(),
            'message' => 'Family updated',
        ]);
    }

    /**
     * v22p46 — DELETE /api/v1/admin/families/{family}
     * Soft-deletes the family row. Children + guardian links stay intact so
     * historical reports and audit logs keep working. Caller must own the
     * family's centre via the existing agency_admin / platform_admin gates.
     */
    public function destroyFamily(Request $request, int $familyId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);

        $callerIsPlatformAdmin = DB::table('role_assignments')
            ->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();

        $family = DB::table('families')->where('id', $familyId)->whereNull('deleted_at')->first();
        if (!$family) return response()->json(['message' => 'Not found'], 404);

        if (!$callerIsPlatformAdmin) {
            $centreIds = $this->getCentreIds($agencyId);
            if (!in_array($family->centre_id, $centreIds, true)
                && !in_array((int) $family->id, \App\Support\AgencyWaitlist::familyIds((int) $agencyId), true)) {   // waitlisted (2026-11-24)
                return response()->json(['message' => 'Family not in your agency'], 403);
            }
        }

        /* A departing family with money owed is the one case where de-enrolling
           quietly costs the agency something: closing the accounts removes the very
           portal the invoices were visible in. Anthony's call (2026-08-25) was to
           WARN rather than hard-block — a disputed invoice or a five-cent rounding
           error must never trap a record with no way out — but the admin has to have
           seen the figure, and it is written into the audit trail either way. */
        /* The agreed last day. Defaults to today, so anything that called this before
           behaves exactly as it did. */
        /* Compared against the AGENCY's date, not UTC. now()->toDateString() rolls over
           at 8pm Toronto, and until this was fixed a departure booked for tomorrow read
           as "not future" all evening - so the family was closed and emailed that night
           instead of being scheduled. (2026-08-27) */
        $agencyToday = \App\Support\AgencyTime::today($agencyId);
        $lastDay = $request->input('last_day')
            ? \Illuminate\Support\Carbon::parse($request->input('last_day'))->toDateString()
            : $agencyToday;
        $isFuture = $lastDay > $agencyToday;

        /* Why they are leaving. Not required by the server: this endpoint is called from
           more than one screen and an older client must not start failing. The dialog
           insists on it, which is where insisting belongs. */
        $reasonCode = $request->input('reason_code');
        $reasonCode = is_string($reasonCode) && isset(self::DEPARTURE_REASONS[$reasonCode])
            ? $reasonCode : null;
        $reasonText = $this->departureReasonText($reasonCode, $request->input('reason'));

        /* The rooms these children are in, resolved BEFORE anything is withdrawn — a few
           lines further down their enrolments end and this becomes unanswerable. A child
           on a split week has two providers and both need telling. */
        $affectedRooms = DB::table('children as ch')
            ->leftJoin('enrollments as e', function ($j) {
                $j->on('e.child_id', '=', 'ch.id')->whereNull('e.end_date');
            })
            ->where('ch.family_id', $familyId)->whereNull('ch.deleted_at')
            ->selectRaw('ch.primary_room_id as a, e.room_id as b')
            ->get()
            ->flatMap(fn ($r) => [$r->a, $r->b])
            ->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();

        $owing = $this->familyOutstanding($familyId);
        if ($owing['total'] > 0 && ! $request->boolean('acknowledged_balance')) {
            return response()->json([
                'message' => 'This family still owes ' . number_format($owing['total'], 2)
                    . ' across ' . $owing['count'] . ' invoice(s). Confirm you have seen this to continue.',
                'requires_balance_acknowledgement' => true,
                'outstanding' => $owing,
            ], 422);
        }

        /* A last day in the FUTURE is a booking, not a departure.
           Closing the logins now would take the portal away from a family who are still
           attending and still being invoiced — so the date is recorded, the family is
           told, and `families:apply-departures` finishes the job on the morning after
           their last day. Nothing else changes until then. */
        if ($isFuture) {
            DB::table('families')->where('id', $familyId)->update([
                'departure_date' => $lastDay,
                'departure_by_id' => $request->user()->id ?? null,
                'departure_reason_code' => $reasonCode,
                'departure_reason' => $reasonText,
                'departure_applied_at' => null,
                'updated_at' => now(),
            ]);

            $guardianIdsSched = DB::table('guardians')->where('family_id', $familyId)
                ->whereNotNull('user_id')->pluck('user_id')->all();
            $notifiedSched = $this->notifyFamilyDeparture($family, $guardianIdsSched, $request, $owing, null, $lastDay);

            $this->audit($request->user()->id, 'family.departure_scheduled', 'family', $familyId, [
                'last_day' => $lastDay,
                'reason_code' => $reasonCode,
                'reason' => $reasonText,
                'outstanding' => $owing['total'],
                'acknowledged_balance' => $request->boolean('acknowledged_balance'),
                'notified' => $notifiedSched,
            ]);

            /* The people who need to know, told at the moment the decision was made rather
               than on the morning the cron finishes the job. */
            $provSched = $this->notifyProviderOfDeparture($family, $affectedRooms, $request, $lastDay);
            $adminSched = $this->notifyAdminsOfDeparture($family, $request, $lastDay, $reasonText, [
                'children_withdrawn' => 0,
                'accounts_closed' => 0,
            ], $owing);

            return response()->json([
                'scheduled' => true,
                'last_day' => $lastDay,
                'notified' => $notifiedSched,
                'provider_notified' => $provSched,
                'admins_notified' => $adminSched,
                'message' => 'De-enrolment scheduled for '.\Illuminate\Support\Carbon::parse($lastDay)->format('j M Y')
                    .'. They keep their access until then, and the family is being told now.',
            ]);
        }

        // Withdraw the children. Without this their enrolment still read 'enrolled'
        // after the family had gone, so they stayed in every roster count and capacity
        // figure the agency reports on. 'withdrawn' + withdrawn_at is what the
        // withdrawals feature already means by a departure; this uses the same words.
        $childIds = DB::table('children')->where('family_id', $familyId)->whereNull('deleted_at')
            ->pluck('id')->all();
        $withdrawn = 0;
        if ($childIds) {
            $withdrawn = DB::table('children')->whereIn('id', $childIds)
                ->where('enrollment_status', 'enrolled')
                ->update([
                    'enrollment_status' => 'withdrawn',
                    // Their LAST DAY, not the day the button was pressed — those differ
                    // whenever a family gives notice, and the roster history should say
                    // when the child actually stopped attending.
                    'withdrawn_at' => $lastDay,
                    'updated_at' => now(),
                ]);

            /* ...and close their enrolments too.
               Being in a room is stored TWICE — children.primary_room_id and
               enrollments.room_id — and this path was only writing the first. It left 8
               iLearn children marked withdrawn with an open enrolment row (found
               2026-08-30). The room roster filters on both so it looked fine, but
               fourteen controllers join enrollments without a status filter, including
               DailyEventController::storeBulk, which WRITES — so a room-wide care log
               could attach an entry to a child who had left.

               Dated to the last day, matching children.withdrawn_at, so the enrolment
               record agrees with the final invoice and the CWELCC submission.
               WithdrawalController has always done this; this path had not. */
            DB::table('enrollments')
                ->whereIn('child_id', $childIds)
                ->whereNull('end_date')
                ->update(['end_date' => $lastDay]);
        }

        // End the guardians' access. Removing the family left their logins working —
        // nothing is exposed today only because no removed family currently has an
        // active guardian, which is luck rather than design.
        $guardianIds = DB::table('guardians')->where('family_id', $familyId)
            ->whereNotNull('user_id')->pluck('user_id')->all();

        // Send BEFORE the accounts are closed, so the notice is composed from a family
        // that still exists — and the send itself is exempt from the suspension gate.
        $notified = $this->notifyFamilyDeparture($family, $guardianIds, $request, $owing, null, $lastDay);

        if ($guardianIds) {
            // Only a parent-only account is closed; a guardian who also works somewhere, or
            // has another family, loses just this agency's guardian access (2026-11-05 leak sweep).
            $closeIds = \App\Support\AccountStatus::closeFamilyGuardians($guardianIds, (int) $familyId,
                (int) DB::table('centres')->where('id', $family->centre_id)->value('agency_id'));
            if ($closeIds) DB::table('users')->whereIn('id', $closeIds)->update(['status' => 'deactivated']);
            // ...and the guardian roles those accounts hold. Closing the account without
            // this left them listed as active guardians of an agency they had left.
            \App\Support\AccountStatus::closeRoles($closeIds);
        }

        DB::table('families')->where('id', $familyId)->update([
            'deleted_at' => now(),
            'departure_date' => $lastDay,
            'departure_by_id' => $request->user()->id ?? null,
            'departure_reason_code' => $reasonCode,
            'departure_reason' => $reasonText,
            'departure_applied_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit($request->user()->id, 'family.deleted', 'family', $familyId, [
            'family_name' => $family->family_name,
            'last_day' => $lastDay,
            'reason_code' => $reasonCode,
            'reason' => $reasonText,
            'children_withdrawn' => $withdrawn,
            'accounts_closed' => count($guardianIds),
            'outstanding_at_departure' => $owing['total'],
            'balance_acknowledged' => $owing['total'] > 0,
            'notice_attempted' => $notified,   // handed to the mail layer; it may still suppress a recipient
        ]);

        /* The educator loses children off their roster today; the office has a final
           invoice and possibly a balance to chase. Both after the record is written, so
           neither can leave the de-enrolment half-applied. */
        $provNotified = $this->notifyProviderOfDeparture($family, $affectedRooms, $request, $lastDay);
        $adminNotified = $this->notifyAdminsOfDeparture($family, $request, $lastDay, $reasonText, [
            'children_withdrawn' => $withdrawn,
            'accounts_closed' => count($guardianIds),
        ], $owing);

        /* A leaving report for each child, DRAFTED as part of the exit.
         *
         * Asked for as part of the de-enrolment wizard (Anthony, 2026-08-30): the family
         * is going, and the last thing the centre can offer them is a record of the
         * child's time there. Drafted, never sent — exactly like one a director generates
         * by hand, because an unreviewed narrative is not something to post to a family
         * on their way out. It waits in Report cards for somebody to read and release.
         *
         * AI is deliberately skipped ($useAi = false): the Anthropic calls fail on this
         * host rather than refuse, and four of them per domain per child is a wait the
         * person pressing De-enrol should not sit through — the data-grounded templates
         * are what those calls fall back to here anyway.
         *
         * Best-effort at every level: a family must still be able to leave if this
         * stumbles, and one child failing must not cost the others their report.
         */
        $reportCards = 0;
        try {
            /* The template writes "Over {term}, Liam took part in...", so the term has to
               read as a PERIOD. "Leaving report - Aug 2026" made that sentence nonsense;
               "Final term (Aug 2026)" reads properly and is still unmistakable in the
               Report cards list. */
            $term = 'Final term (' . now()->format('M Y') . ')';
            $rc = app(\App\Http\Controllers\Api\ReportCardController::class);
            foreach ($childIds as $cid) {
                try {
                    if ($rc->draftFor((int) $cid, $term, (int) $request->user()->id, false)) {
                        $reportCards++;
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Leaving report card failed',
                        ['child' => (int) $cid, 'error' => $e->getMessage()]);
                }
            }
        } catch (\Throwable $e) { /* never block the de-enrolment */ }

        return response()->json([
            'message' => 'Family removed', 'id' => $familyId,
            'children_withdrawn' => $withdrawn,
            'report_cards_drafted' => $reportCards,
            'accounts_closed' => count($guardianIds),
            'provider_notified' => $provNotified,
            'admins_notified' => $adminNotified,
            'notice_attempted' => $notified,   // handed to the mail layer; it may still suppress a recipient
        ]);
    }

    /**
     * Temporarily SUSPEND a family: block its guardians from logging in by setting
     * their user.status to 'suspended' (the login flow already rejects that). The
     * family + enrollment stay intact. Reversible via reactivateFamily.
     */
    public function suspendFamily(Request $request, int $familyId): JsonResponse
    {
        $family = $this->familyForWrite($request, $familyId);
        if ($family instanceof JsonResponse) return $family;

        $userIds = DB::table('guardians')->where('family_id', $familyId)->whereNotNull('user_id')->pluck('user_id')->all();
        if ($userIds) {
            // Parent-only accounts are suspended; anyone else loses only this agency's guardian
            // access, never their job or another tenant's (2026-11-05 leak sweep).
            $closeIds = \App\Support\AccountStatus::closeFamilyGuardians($userIds, (int) $familyId,
                (int) DB::table('centres')->where('id', $family->centre_id)->value('agency_id'));
            if ($closeIds) DB::table('users')->whereIn('id', $closeIds)->update(['status' => 'suspended']);
            \App\Support\AccountStatus::closeRoles($closeIds);
        }
        // Stamp the family itself, so the suspension is visible to the rosters the
        // educators work from and not only to the guardians' own logins. It also
        // dates the pause, which is what a retention question needs to answer.
        DB::table('families')->where('id', $familyId)->update(['suspended_at' => now(), 'updated_at' => now()]);
        $notified = $this->notifyFamilyAccess($family, $userIds, $request, false);
        $this->audit($request->user()->id, 'family.suspended', 'family', $familyId, [
            'family_name' => $family->family_name, 'accounts' => count($userIds),
            'notice_attempted' => $notified,   // handed to the mail layer; it may still suppress a recipient
        ]);
        return response()->json(['ok' => true, 'suspended_accounts' => count($userIds), 'notice_attempted' => $notified]);
    }

    /** Undo a suspension: flip suspended guardians back to active. */
    /**
     * POST /admin/families/{family}/restore — undo a de-enrolment.
     *
     * Until this existed there was no way back: reactivateFamily() clears `suspended_at`
     * only, and nothing anywhere cleared `deleted_at`. A returning family therefore had to
     * be re-created from scratch, which split the child's attendance, care logs, invoices
     * and documents across two records. Two iLearn families are in exactly that state.
     *
     * Reverses destroyFamily() and nothing more. Deliberately NOT a general un-delete: it
     * restores the departure, so anything a human changed afterwards is left alone.
     */
    /** The Restore popup's reasons (wbk1201). */
    public const RESTORE_REASONS = [
        'returning' => 'The family is returning',
        'error' => 'De-enrolled by mistake',
        'account_settled' => 'Account settled / hold lifted',
        'transfer_back' => 'Moving back from another provider or centre',
        'other' => 'Other',
    ];

    public function restoreFamily(Request $request, int $familyId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) { return response()->json(['message' => 'No agency access'], 403); }

        // familyForWrite() filters deleted_at, which is exactly what we need to see here,
        // so the tenant check is done explicitly instead — same rule, archived included.
        $family = DB::table('families')->where('id', $familyId)->first();
        if (! $family) { return response()->json(['message' => 'Not found'], 404); }

        $isPlatformAdmin = \App\Support\UserRoles::has($request, 'platform_admin');
        if (! $isPlatformAdmin) {
            $centreIds = $this->getCentreIds($agencyId);
            if (! in_array($family->centre_id, $centreIds, true)) {
                return response()->json(['message' => 'Family not in your agency'], 403);
            }
        }
        if (! $family->deleted_at) {
            return response()->json(['message' => 'This family is not de-enrolled.'], 422);
        }
        /* WHY, WRITTEN DOWN (wbk1201, 2026-12-01, Anthony: "when restoring use a popup window to collect info for tracking
           purposes"). The Restore popup sends a reason, a note (required for Other), the first day back and whether to
           email the family; all of it goes on the family's audit entry with who did it. A connected system's restore
           (IntegrationController::restoreFamilyExternal) sends none of it and is recorded as such. */
        $why = $request->validate([
            'reason' => ['nullable', 'string', 'in:' . implode(',', array_keys(self::RESTORE_REASONS))],
            'note' => ['nullable', 'string', 'max:500'],
            'first_day_back' => ['nullable', 'date'],
            'send_welcome' => ['nullable', 'boolean'],
        ]);
        $viaSystem = \App\Support\UserRoles::has($request, 'integration');
        if (! $viaSystem && empty($why['reason'])) {
            return response()->json(['message' => 'Please choose why this family is being restored.'], 422);
        }
        if (($why['reason'] ?? null) === 'other' && trim((string) ($why['note'] ?? '')) === '') {
            return response()->json(['message' => 'Please add a note saying why this family is being restored.'], 422);
        }
        // Restoring re-opens enrolments and logins AT this centre — not at one that has closed (2026-10-09).
        if (! \App\Support\Live::centreOpen((int) $family->centre_id)) {
            return response()->json(['message' => 'This family\'s centre is closed. Move the family to an open centre before restoring them.'], 422);
        }

        $restored = ['children' => 0, 'enrolments' => 0, 'accounts' => 0];
        $departure = $family->departure_date ? substr((string) $family->departure_date, 0, 10) : null;
        $childIds = DB::table('children')->where('family_id', $familyId)->pluck('id')->all();

        DB::transaction(function () use ($familyId, $childIds, $departure, &$restored) {
            DB::table('families')->where('id', $familyId)->update([
                'deleted_at' => null,
                'departure_date' => null,
                'departure_applied_at' => null,
                'departure_reason' => null,
                'departure_reason_code' => null,
                'departure_by_id' => null,
                'updated_at' => now(),
            ]);

            if ($childIds) {
                $restored['children'] = DB::table('children')->whereIn('id', $childIds)
                    ->where('enrollment_status', 'withdrawn')
                    ->update(['enrollment_status' => 'enrolled', 'withdrawn_at' => null, 'updated_at' => now()]);

                /* Only the enrolments this departure closed. A child who left earlier on
                   their own keeps their own end date — restoring the FAMILY must not
                   silently re-enrol a child who had already gone. */
                if ($departure) {
                    $restored['enrolments'] = DB::table('enrollments')
                        ->whereIn('child_id', $childIds)
                        ->whereDate('end_date', $departure)
                        ->update(['end_date' => null]);
                }
            }
        });

        // Their logins, which destroyFamily deactivated.
        $userIds = DB::table('guardians')->where('family_id', $familyId)
            ->whereNotNull('user_id')->pluck('user_id')->all();
        if ($userIds) {
            $restored['accounts'] = DB::table('users')->whereIn('id', $userIds)
                ->where('status', 'deactivated')->update(['status' => 'active', 'updated_at' => now()]);
            /* SUSPENDED FOR NOT AGREEING (rrc1201, 2026-12-01, Anthony: "yes restore guardian that was suspended that didn't
               agree"). Declining the Privacy Policy & NDA suspends the login (AgreementController::decline). A restore
               reopens those guardians too - only them: their latest agreement row is a decline. RestoreReconfirm below then
               asks them to sign again (a decline before the restore no longer counts), with everything else. Any other
               suspension (Suspend on the family) is left to the person who set it. */
            $declinedIds = [];
            foreach (DB::table('users')->whereIn('id', $userIds)->where('status', 'suspended')->pluck('id') as $sid) {
                $last = DB::table('signed_documents')->where('signer_user_id', (int) $sid)
                    ->whereIn('document_type', [\App\Http\Controllers\Api\AgreementController::TYPE, \App\Http\Controllers\Api\AgreementController::TYPE . '_declined'])
                    ->orderByDesc('id')->value('document_type');
                if ($last === \App\Http\Controllers\Api\AgreementController::TYPE . '_declined') $declinedIds[] = (int) $sid;
            }
            $restored['declined_reopened'] = $declinedIds
                ? DB::table('users')->whereIn('id', $declinedIds)->update(['status' => 'active', 'updated_at' => now()]) : 0;
            // Only the assignments the de-boarding closed come back. One an administrator
            // had revoked before that has no stamp, and stays revoked.
            $restored['roles'] = \App\Support\AccountStatus::reopenRoles($userIds, $this->familyAgencyId($familyId));
        }

        /* WELCOME BACK (wbk1201, 2026-12-01, Anthony): the family's welcome-back email (hidden copy to the agency admins and
           the centre's directors) and the bell for both - App\Support\FamilyRestoredNotice. Never stops the restore. */
        /* RE-CONFIRM EVERYTHING (rrc1201, 2026-12-01, Anthony: "restoring an account should force user to reset their password
           and update their account details including adding parent and child photo (no exceptions)"). Before the email, so
           the set-password link it carries is what clears the forced change. */
        $reconfirm = ['users' => 0, 'children_photos' => 0, 'skipped' => 0];
        try {
            $reconfirm = \App\Support\RestoreReconfirm::require(array_map('intval', $userIds), $familyId, (int) $this->familyAgencyId($familyId));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('restore reconfirm failed', ['family' => $familyId, 'error' => $e->getMessage()]);
        }

        $welcome = ['emails' => 0, 'copies' => 0, 'bells' => 0];
        $sendWelcome = ! array_key_exists('send_welcome', $why) || $why['send_welcome'] === null || (bool) $why['send_welcome'];
        try {
            $welcome = \App\Support\FamilyRestoredNotice::send($familyId, (int) $this->familyAgencyId($familyId), null, $sendWelcome,
                $why['first_day_back'] ?? null);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('family welcome-back failed', ['family' => $familyId, 'error' => $e->getMessage()]);
        }

        $actor = $request->user();
        $this->audit($actor->id, 'family.restored', 'family', $familyId, [
            'family_name' => $family->family_name,
            'restored_by' => trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? '')) ?: ($actor->email ?? ''),
            'restored_from' => $viaSystem ? 'Connected system (sync)' : 'Restore button',
            'reason' => $viaSystem && empty($why['reason']) ? 'Restored by the connected system' : (self::RESTORE_REASONS[$why['reason']] ?? null),
            'note' => trim((string) ($why['note'] ?? '')) ?: null,
            'first_day_back' => $why['first_day_back'] ?? null,
            'welcome_email' => $sendWelcome ? ($welcome['emails'] . ' sent to the family, ' . $welcome['copies'] . ' hidden cop' . ($welcome['copies'] === 1 ? 'y' : 'ies') . ' to admins/directors') : 'Not sent (chosen in the popup)',
            'bell_notices' => $welcome['bells'],
            'declined_agreement_reopened' => $restored['declined_reopened'] ?? 0,
            'must_reconfirm' => $reconfirm['users'] . ' guardian(s): new password, details, current photos of themselves and ' . $reconfirm['children_photos'] . ' child(ren)',
            'was_departed_on' => $departure,
            'departure_reason_was' => $family->departure_reason ?? null,
            'children_restored' => $restored['children'] ?? 0,
            'enrolments_reopened' => $restored['enrolments'] ?? 0,
            'accounts_reactivated' => $restored['accounts'] ?? 0,
        ]);

        return response()->json([
            'ok' => true,
            'family_id' => $familyId,
            'children_restored' => $restored['children'] ?? 0,
            'enrolments_reopened' => $restored['enrolments'] ?? 0,
            'accounts_reactivated' => $restored['accounts'] ?? 0,
            'welcome_back' => $welcome,
            'message' => 'Family restored. Check their room placement and billing before the next run.',
        ]);
    }

    public function reactivateFamily(Request $request, int $familyId): JsonResponse
    {
        $family = $this->familyForWrite($request, $familyId);
        if ($family instanceof JsonResponse) return $family;

        $userIds = DB::table('guardians')->where('family_id', $familyId)->whereNotNull('user_id')->pluck('user_id')->all();
        if ($userIds) {
            DB::table('users')->whereIn('id', $userIds)->where('status', 'suspended')->update(['status' => 'active']);
            \App\Support\AccountStatus::reopenRoles($userIds, $this->familyAgencyId($familyId));
        }
        DB::table('families')->where('id', $familyId)->update(['suspended_at' => null, 'updated_at' => now()]);
        $notified = $this->notifyFamilyAccess($family, $userIds, $request, true);
        $this->audit($request->user()->id, 'family.reactivated', 'family', $familyId, [
            'family_name' => $family->family_name, 'accounts' => count($userIds),
            'notice_attempted' => $notified,   // handed to the mail layer; it may still suppress a recipient
        ]);
        return response()->json(['ok' => true, 'restored_accounts' => count($userIds), 'notice_attempted' => $notified]);
    }

    /**
     * What a family still owes, from BOTH billing tables.
     *
     * `invoices` are raised inside KiddieTrac (sent / partial / overdue).
     * `external_invoices` come from the agency's own billing system — iLearn for
     * agency 2 — and use a different vocabulary (open / overdue). An agency can be
     * on either, so a balance check that reads one table declares a family paid up
     * when they are not, which at de-enrolment is the moment it matters most.
     */
    private function familyOutstanding(int $familyId): array
    {
        $lines = [];
        $total = 0.0;

        try {
            foreach (DB::table('invoices')->where('family_id', $familyId)
                ->whereIn('status', ['sent', 'partial', 'overdue'])
                ->orderBy('due_at')
                ->get(['id', 'invoice_number', 'status', 'issued_at', 'due_at',
                       'total', 'amount_paid', 'balance_due', 'pdf_url']) as $r) {
                $bal = (float) $r->balance_due;
                if ($bal <= 0) { continue; }
                $total += $bal;
                $lines[] = [
                    'source' => 'kiddietrac',
                    'number' => $r->invoice_number ?: ('#' . $r->id),
                    'status' => $r->status,
                    'issued_at' => $r->issued_at,
                    'due_at' => $r->due_at,
                    'total' => (float) $r->total,
                    'amount_paid' => (float) $r->amount_paid,
                    'balance_due' => $bal,
                    'pdf_url' => $r->pdf_url,
                ];
            }
        } catch (\Throwable $e) { /* a missing column must not block a de-enrolment */ }

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('external_invoices')) {
                foreach (DB::table('external_invoices')->where('family_id', $familyId)
                    ->whereIn('status', ['open', 'overdue', 'partial', 'sent', 'unpaid'])
                    ->orderBy('due_at')
                    ->get(['id', 'number', 'status', 'issued_at', 'due_at', 'total',
                           'amount_paid', 'balance_due', 'pdf_url', 'source_label']) as $r) {
                    $bal = (float) $r->balance_due;
                    if ($bal <= 0) { continue; }
                    $total += $bal;
                    $lines[] = [
                        'source' => $r->source_label ?: 'billing',
                        'number' => $r->number ?: ('#' . $r->id),
                        'status' => $r->status,
                        'issued_at' => $r->issued_at,
                        'due_at' => $r->due_at,
                        'total' => (float) $r->total,
                        'amount_paid' => (float) $r->amount_paid,
                        'balance_due' => $bal,
                        'pdf_url' => $r->pdf_url,
                    ];
                }
            }
        } catch (\Throwable $e) { /* as above */ }

        usort($lines, fn ($a, $b) => strcmp((string) ($a['due_at'] ?? ''), (string) ($b['due_at'] ?? '')));

        return ['total' => round($total, 2), 'count' => count($lines), 'invoices' => $lines];
    }

    /**
     * Everyone and everything that has LEFT this agency, and how long the records
     * must be kept.
     *
     * De-enrolling is deliberately not a delete — licensed child care records have to
     * survive the family that generated them, and until now there was no screen in the
     * portal that could see one. "It's gone" and "it's retained but invisible" look
     * identical from the outside, which is the worst possible answer to a parent asking
     * whether their child's file still exists.
     *
     * Retention comes from the agency's OWN compliance settings, never a number chosen
     * here, so the date shown is the date the agency is actually committed to.
     */
    public function archivedIndex(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        $centreIds = $this->getCentreIds($agencyId);
        if (empty($centreIds)) $centreIds = [0];

        $agency = DB::table('agencies')->where('id', $agencyId)->first(['settings']);
        $comp = [];
        try { $comp = (json_decode((string) ($agency->settings ?? ''), true) ?: [])['compliance'] ?? []; }
        catch (\Throwable $e) { $comp = []; }
        $childYears = (int) ($comp['child_record_years'] ?? 7);
        $docYears   = (int) ($comp['document_years'] ?? $childYears);

        $until = function ($when, int $years) {
            if (! $when) return null;
            try { return \Illuminate\Support\Carbon::parse($when)->addYears($years)->toDateString(); }
            catch (\Throwable $e) { return null; }
        };

        // ── FAMILIES that were de-enrolled ────────────────────────────────────
        $families = DB::table('families as f')
            ->leftJoin('centres as ce', 'ce.id', '=', 'f.centre_id')
            ->whereIn('f.centre_id', $centreIds)
            ->whereNotNull('f.deleted_at')
            ->orderByDesc('f.deleted_at')->limit(500)
            ->get(['f.id', 'f.family_name', 'f.deleted_at', 'ce.name as centre_name'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->family_name,
                'centre_name' => $r->centre_name,
                'departed_at' => $r->deleted_at,
                'retained_until' => $until($r->deleted_at, $childYears),
                'children' => DB::table('children')->where('family_id', $r->id)->count(),
            ])->values();

        // ── CHILDREN: withdrawn (still on file) or removed ────────────────────
        $children = DB::table('children as c')
            ->join('families as f', 'f.id', '=', 'c.family_id')
            ->leftJoin('centres as ce', 'ce.id', '=', 'f.centre_id')
            ->whereIn('f.centre_id', $centreIds)
            ->where(function ($q) {
                $q->whereNotNull('c.deleted_at')->orWhere('c.enrollment_status', 'withdrawn');
            })
            ->orderByDesc(DB::raw('COALESCE(c.deleted_at, c.withdrawn_at)'))
            ->limit(1000)
            ->get(['c.id', 'c.first_name', 'c.last_name', 'c.deleted_at', 'c.withdrawn_at',
                   'c.enrollment_status', 'f.family_name', 'ce.name as centre_name'])
            ->map(function ($r) use ($until, $childYears) {
                $when = $r->deleted_at ?: $r->withdrawn_at;
                return [
                    'id' => (int) $r->id,
                    'name' => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')),
                    'family_name' => $r->family_name,
                    'centre_name' => $r->centre_name,
                    // "removed" and "withdrawn" are different states and are not merged:
                    // a withdrawn child is still a readable record, a removed one is not.
                    'state' => $r->deleted_at ? 'removed' : 'withdrawn',
                    'departed_at' => $when,
                    'retained_until' => $until($when, $childYears),
                ];
            })->values();

        // ── STAFF / EDUCATORS whose accounts were closed ──────────────────────
        $staff = DB::table('users as u')
            ->join('role_assignments as ra', 'ra.user_id', '=', 'u.id')
            ->where('ra.agency_id', $agencyId)
            ->whereIn('ra.role', ['educator', 'centre_director', 'agency_admin', 'home_visitor', 'auditor', 'sales_rep'])
            ->where(function ($q) { $q->whereNotNull('u.deleted_at')->orWhere('u.status', 'deactivated'); })
            ->orderByDesc(DB::raw('COALESCE(u.deleted_at, u.updated_at)'))
            ->limit(500)
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.email', 'u.status',
                   'u.deleted_at', 'u.updated_at', 'ra.role'])
            ->unique('id')
            ->map(function ($r) use ($until, $docYears) {
                /* There is no deactivated_at column, so a closed-but-not-deleted account
                   falls back to updated_at. It is labelled `departed_at_is_estimate` rather
                   than presented as fact — a retention date quoted to a former employee
                   should not quietly be a guess. */
                $exact = (bool) $r->deleted_at;
                $when = $r->deleted_at ?: $r->updated_at;
                return [
                    'id' => (int) $r->id,
                    'name' => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')),
                    'email' => $r->email,
                    'role' => $r->role,
                    'state' => $r->deleted_at ? 'removed' : 'closed',
                    'departed_at' => $when,
                    'departed_at_is_estimate' => ! $exact,
                    'retained_until' => $until($when, $docYears),
                ];
            })->values();

        // ── PROVIDERS / CENTRES that were archived ────────────────────────────
        $centres = DB::table('centres')
            ->where('agency_id', $agencyId)->whereNotNull('deleted_at')
            ->orderByDesc('deleted_at')->limit(200)
            ->get(['id', 'name', 'deleted_at'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'name' => $r->name,
                'departed_at' => $r->deleted_at,
                'retained_until' => $until($r->deleted_at, $childYears),
            ])->values();

        return response()->json([
            'retention' => [
                'child_record_years' => $childYears,
                'document_years' => $docYears,
                'auto_enforce' => (bool) ($comp['auto_enforce'] ?? false),
                'enforce_mode' => $comp['enforce_mode'] ?? null,
            ],
            'families' => $families,
            'children' => $children,
            'staff' => $staff,
            'centres' => $centres,
            'counts' => [
                'families' => $families->count(),
                'children' => $children->count(),
                'staff' => $staff->count(),
                'centres' => $centres->count(),
            ],
        ]);
    }

    /** What this family owes — read by the de-enrolment dialog before it will proceed. */
    public function familyBalance(Request $request, int $familyId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);

        $family = DB::table('families')->where('id', $familyId)->whereNull('deleted_at')->first();
        if (! $family) return response()->json(['message' => 'Not found'], 404);

        $callerIsPlatformAdmin = DB::table('role_assignments')
            ->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();
        if (! $callerIsPlatformAdmin) {
            if (! in_array($family->centre_id, $this->getCentreIds($agencyId), true)) {
                return response()->json(['message' => 'Family not in your agency'], 403);
            }
        }

        return response()->json($this->familyOutstanding($familyId) + [
            'family_name' => $family->family_name,
        ]);
    }

    /**
     * Tell a family that they have been de-enrolled.
     *
     * Distinct from the suspension notice: this one is final, so it has to answer the
     * question a departing family actually has — what happens to my child's records? —
     * rather than explain a pause. It quotes the agency's own retention period instead
     * of a number invented here, and it thanks them, because the last message a family
     * receives from a service they trusted with their child should not read like a
     * database operation.
     *
     * Returns how many people were emailed.
     */
    /**
     * Why families leave. The codes are stable — reporting counts them — and the labels
     * are what the person picked, kept verbatim so an email never has to un-translate a
     * code. Mirrored in screen-admin.js; change both together.
     */
    private const DEPARTURE_REASONS = [
        'moved_away'       => 'Moved out of the area',
        'started_school'   => 'Child started school',
        'schedule_change'  => 'Change in care needs or schedule',
        'work_change'      => "Change in the parent's work or income",
        'other_provider'   => 'Moved to another provider',
        'cost'             => 'Cost of care',
        'non_payment'      => 'Unpaid fees',
        'family_request'   => 'Family request — no reason given',
        'agency_initiated' => 'Agency decision',
        'other'            => 'Other',
    ];

    /**
     * The reason as a human sentence. A free-text note always wins over the label — it is
     * the more specific thing the admin actually wrote — and an unknown code degrades to
     * whatever text came with it rather than throwing the reason away.
     */
    private function departureReasonText(?string $code, ?string $free): ?string
    {
        $free = trim((string) $free);
        if ($free !== '') {
            return mb_substr($free, 0, 300);
        }
        $label = self::DEPARTURE_REASONS[(string) $code] ?? null;
        return $label ?: null;
    }

    /**
     * Tell the educator(s) who actually had these children that the family has gone.
     *
     * Rooms are passed in because by the time this runs the enrolments have ended and the
     * question "whose room were they in?" no longer has an answer. A child on a split week
     * has two providers and both are told.
     *
     * The reason is deliberately absent. The educator needs to know the family has left
     * and when; why they left is the family's business, and "unpaid fees" or "agency
     * decision" is not something to circulate.
     */
    private function notifyProviderOfDeparture($family, array $roomIds, Request $request, string $lastDay, ?string $previewTo = null): int
    {
        $sent = 0;
        try {
            $agencyId = (int) $this->getAgencyId($request);
            $agency = DB::table('agencies')->where('id', $agencyId)->first();
            $agencyName = $agency->name ?? 'KiddieTrac';
            $tz = \App\Support\AgencyTime::tz($agencyId);

            $kids = DB::table('children')->where('family_id', $family->id)
                ->get(['first_name', 'preferred_name'])
                ->map(fn ($c) => trim((string) ($c->preferred_name ?: $c->first_name)))
                ->filter()->values()->all();
            $kidList = count($kids) ? $this->joinNames($kids) : 'a child';
            $plural = count($kids) > 1;

            if ($previewTo) {
                $recips = [(object) ['email' => $previewTo, 'first_name' => 'Anthony']];
            } elseif (! empty($roomIds)) {
                $recips = DB::table('educator_rooms as er')
                    ->join('users as u', 'u.id', '=', 'er.user_id')
                    ->whereIn('er.room_id', $roomIds)
                    ->whereNull('u.deleted_at')->where('u.status', 'active')
                    ->whereNotNull('u.email')
                    ->distinct()->get(['u.email', 'u.first_name']);
            } else {
                $recips = collect();
            }
            if (! count($recips)) {
                return 0;
            }

            $last = \Illuminate\Support\Carbon::parse($lastDay)->format('l, j F Y');
            $isPast = $lastDay < \App\Support\AgencyTime::today($agencyId);

            foreach ($recips as $u) {
                $who = trim((string) ($u->first_name ?? ''));
                $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#334155;">'
                    . ($who !== '' ? 'Hi ' . e($who) . ',' : 'Hello,') . '</p>'
                    . '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#334155;">'
                    . 'We wanted you to hear this from us rather than from an empty space on your '
                    . 'roster. <strong>' . e($family->family_name) . '</strong> '
                    . ($isPast ? 'has left' : 'is leaving') . ' ' . e($agencyName) . ', and '
                    . e($kidList) . ' ' . ($plural ? 'are' : 'is')
                    . ' no longer in your care.</p>'

                    . '<div style="background:#F8FAFC;--kt-edge:#1F6080;border-radius:6px;'
                    . 'padding:12px 15px;margin:0 0 16px;">'
                    . '<div style="font-size:12px;font-weight:800;letter-spacing:.04em;'
                    . 'text-transform:uppercase;color:#64748B;margin-bottom:4px;">Last day</div>'
                    . '<div style="font-size:15px;font-weight:700;color:#0F172A;">' . e($last) . '</div>'
                    . '</div>'

                    . '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#334155;">'
                    . 'Thank you for the care you gave ' . e($kidList) . '. The small, daily things '
                    . 'you did &mdash; the greeting at the door, knowing what settles them, noticing '
                    . 'what changed &mdash; are what made this a good place for '
                    . ($plural ? 'them' : 'them') . ', and they carry that on with them.</p>'

                    . '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#334155;">'
                    . 'There is nothing you need to do. ' . ($plural ? 'They have' : 'They have')
                    . ' been taken off your roster and your ratios, and their daily logs, photos and '
                    . 'records stay exactly where they are &mdash; nothing you wrote has been lost. '
                    . 'If anything of theirs is still with you, or you have a question about the '
                    . 'handover, your director will be glad to help.</p>'

                    . '<p style="margin:0;font-size:15px;line-height:1.65;color:#334155;">'
                    . 'With thanks,<br><strong>' . e($agencyName) . '</strong></p>';

                $html = \App\Services\EmailTemplate::wrap($agencyId, $body, [
                    'eyebrow' => 'A FAMILY HAS LEFT',
                    'title' => 'Goodbye to ' . $kidList,
                    'subtitle' => $agencyName,
                    'preheader' => $family->family_name . ' has left ' . $agencyName
                        . '. Last day ' . $last . '.',
                ]);

                try {
                    /* QUEUED — this loop is the bulk of the cost. Family 107 had one
                       guardian and one child and still sent four of these, one per
                       educator holding the child's rooms, at ~540ms each. */
                    $notice = new \App\Mail\AgencyHtmlNotice(
                        bodyHtml: $html,
                        subjectLine: $previewTo
                            ? ('[Preview — educator] Goodbye to ' . $kidList)
                            : ('Goodbye to ' . $kidList),
                        agencyId: $agencyId,
                        bypassSuppression: (bool) $previewTo,
                    );
                    $notice->onQueue('mail');
                    \Illuminate\Support\Facades\Mail::to($u->email)->queue($notice);
                    $sent++;
                } catch (\Throwable $e) {
                    \Log::warning('provider departure notice failed', ['e' => $e->getMessage()]);
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('provider departure notice failed', ['e' => $e->getMessage()]);
        }

        return $sent;
    }

    /**
     * Tell the agency's admins and directors that a de-enrolment happened.
     *
     * This is the record, not a courtesy: who did it, when, from when, and why. The
     * checklist at the foot is the point of the whole message — closing a family removes
     * the portal the invoices lived in, so anything owed has to be chased NOW, and the
     * subsidy and food-programme claims stop counting a child who has gone.
     */
    private function notifyAdminsOfDeparture($family, Request $request, string $lastDay, ?string $reasonText, array $stats, ?array $owing = null, ?string $previewTo = null): int
    {
        $sent = 0;
        try {
            $agencyId = (int) $this->getAgencyId($request);
            $agency = DB::table('agencies')->where('id', $agencyId)->first();
            $agencyName = $agency->name ?? 'KiddieTrac';
            $tz = \App\Support\AgencyTime::tz($agencyId);
            $when = now()->setTimezone($tz);

            $actor = $request->user();
            $actorName = $actor
                ? trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? '')) : '';
            if ($actorName === '') { $actorName = $actor->email ?? 'someone'; }

            if ($previewTo) {
                $to = [$previewTo];
            } else {
                $to = \App\Support\CentreScope::managers((int) $agencyId, (int) ($family->centre_id ?? 0))->whereNotNull('u.email')->distinct()->pluck('u.email')->all();
                if (! empty($agency->contact_email)) { $to[] = $agency->contact_email; }
                $to = array_values(array_unique(array_filter($to)));
            }
            if (empty($to)) {
                return 0;
            }

            $centre = DB::table('centres')->where('id', $family->centre_id)->first();
            $kids = DB::table('children')->where('family_id', $family->id)
                ->get(['first_name', 'preferred_name'])
                ->map(fn ($c) => trim((string) ($c->preferred_name ?: $c->first_name)))
                ->filter()->values()->all();

            $scheduled = $lastDay > \App\Support\AgencyTime::today($agencyId);
            $last = \Illuminate\Support\Carbon::parse($lastDay)->format('l, j F Y');

            $row = function ($k, $v) {
                return '<tr>'
                    . '<td style="padding:6px 12px 6px 0;font-size:13.5px;color:#64748B;'
                    . 'white-space:nowrap;vertical-align:top;">' . e($k) . '</td>'
                    . '<td style="padding:6px 0;font-size:13.5px;color:#0F172A;font-weight:600;">'
                    . $v . '</td></tr>';
            };

            $facts = '<table style="width:100%;border-collapse:collapse;margin:0 0 18px;">'
                . $row('Family', e($family->family_name))
                . ($centre ? $row('Provider', e($centre->name)) : '')
                . ($kids ? $row(count($kids) > 1 ? 'Children' : 'Child', e($this->joinNames($kids))) : '')
                . $row('Last day', e($last) . ($scheduled
                    ? ' <span style="color:#166534;font-weight:700;">(scheduled)</span>'
                    : ($lastDay < \App\Support\AgencyTime::today($agencyId)
                        ? ' <span style="color:#B45309;font-weight:700;">(backdated)</span>' : '')))
                . $row('Reason', $reasonText ? e($reasonText)
                    : '<span style="color:#B45309;">Not recorded</span>')
                . $row('De-enrolled by', e($actorName))
                . $row('Recorded', e($when->format('l, j F Y')) . ' at '
                    . e($when->format('g:i A')) . ' ' . e($when->format('T')))
                . '</table>';

            /* What the system already did, so nobody repeats it — and, by omission, what it
               did not do, which is the entire reason for the checklist below. */
            $did = [];
            if ($scheduled) {
                $did[] = 'Nothing has changed yet. Their access, daily updates and invoices '
                    . 'continue until the last day, and the de-enrolment completes by itself '
                    . 'the following morning.';
            } else {
                $did[] = ((int) ($stats['children_withdrawn'] ?? 0)) . ' child record(s) marked withdrawn';
                $did[] = ((int) ($stats['accounts_closed'] ?? 0)) . ' guardian login(s) closed';
                $did[] = 'The family has been emailed their departure notice';
            }
            $didHtml = '<ul style="margin:0 0 18px;padding-left:20px;font-size:14px;line-height:1.7;'
                . 'color:#334155;"><li>' . implode('</li><li>', array_map('e', $did)) . '</li></ul>';

            $owed = (float) ($owing['total'] ?? 0);
            $balanceHtml = '';
            if ($owed > 0) {
                $balanceHtml = '<div style="background:#FEF2F2;border:1px solid #FECACA;'
                    . 'border-radius:8px;padding:14px 16px;margin:0 0 18px;">'
                    . '<div style="font-size:13px;font-weight:800;color:#B91C1C;'
                    . 'text-transform:uppercase;letter-spacing:.04em;margin-bottom:5px;">'
                    . 'Outstanding at departure</div>'
                    . '<div style="font-size:22px;font-weight:800;color:#B91C1C;">$'
                    . e(number_format($owed, 2)) . '</div>'
                    . '<div style="font-size:13px;color:#7F1D1D;margin-top:5px;line-height:1.6;">'
                    . 'Across ' . (int) ($owing['count'] ?? 0) . ' invoice(s). The family has been '
                    . 'sent an itemised request for payment, but their portal access '
                    . ($scheduled ? 'will end' : 'has ended') . ' &mdash; so the invoices they '
                    . 'could look up are no longer reachable to them. Chase this now.</div></div>';
            }

            $body = '<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:#334155;">'
                . '<strong>' . e($family->family_name) . '</strong> '
                . ($scheduled ? 'is scheduled to leave' : 'has been de-enrolled from') . ' '
                . e($agencyName) . '. Here is the record, and what still needs a person.</p>'
                . $facts
                . $balanceHtml
                . '<div style="font-size:12px;font-weight:800;letter-spacing:.04em;'
                . 'text-transform:uppercase;color:#64748B;margin:0 0 6px;">'
                . ($scheduled ? 'What happens automatically' : 'What the system has already done')
                . '</div>'
                . $didHtml

                . '<div style="font-size:12px;font-weight:800;letter-spacing:.04em;'
                . 'text-transform:uppercase;color:#64748B;margin:0 0 6px;">'
                . 'Please check</div>'
                . '<ul style="margin:0 0 18px;padding-left:20px;font-size:14px;line-height:1.7;color:#334155;">'
                . '<li><strong>Final invoice</strong> &mdash; raise or adjust it to the last day '
                . 'above, not to today, and refund any credit on the account.</li>'
                . '<li><strong>Outstanding balance</strong> &mdash; anything unpaid needs chasing '
                . 'while you still have current contact details.</li>'
                . '<li><strong>Subsidy and CACFP claims</strong> &mdash; stop counting '
                . (count($kids) > 1 ? 'these children' : 'this child') . ' from the last day, '
                . 'and correct any claim already submitted past it.</li>'
                . '<li><strong>Deposits, cheques and direct debits</strong> &mdash; cancel any '
                . 'standing payment so the family is not charged again.</li>'
                . '<li><strong>The child\'s file</strong> &mdash; medication, immunization records '
                . 'and anything of theirs still on site should be returned or filed.</li>'
                . '<li><strong>Ratios and capacity</strong> &mdash; the space is now free; check '
                . 'your waiting list.</li>'
                . '</ul>'

                . '<p style="margin:0 0 6px;font-size:14px;line-height:1.65;color:#334155;">'
                . 'The full record, including notes and history, is kept and stays readable under '
                . '<strong>Archived</strong> in the portal for your retention period.</p>'
                . '<p style="margin:14px 0 0;font-size:12.5px;line-height:1.6;color:#94A3B8;">'
                . 'Sent automatically by KiddieTrac when a family is de-enrolled.</p>';

            $html = \App\Services\EmailTemplate::wrap($agencyId, $body, [
                'eyebrow' => $scheduled ? 'DE-ENROLMENT SCHEDULED' : 'DE-ENROLMENT RECORDED',
                'title' => $family->family_name . ($scheduled ? ' is leaving' : ' has left'),
                'subtitle' => $agencyName,
                // Plain text: EmailTemplate::wrap() escapes the preheader itself, so an
                // entity here went out as '&amp;middot;' (kt:text-check, 2026-10-23).
                'preheader' => $family->family_name . ' · last day ' . $last
                    . ' · by ' . $actorName
                    . ($owed > 0 ? ' · $' . number_format($owed, 2) . ' outstanding' : ''),
            ]);

            $subject = ($scheduled ? 'De-enrolment scheduled: ' : 'De-enrolment recorded: ')
                . $family->family_name
                . ($owed > 0 ? ' — $' . number_format($owed, 2) . ' outstanding' : '');

            try {
                // QUEUED. One message with the rest of the admins bcc'd, as before.
                $notice = new \App\Mail\AgencyHtmlNotice(
                    bodyHtml: $html,
                    subjectLine: $previewTo ? ('[Preview — oversight] ' . $subject) : $subject,
                    agencyId: $agencyId,
                    bccList: count($to) > 1 ? implode(',', array_slice($to, 1, 20)) : null,
                    bypassSuppression: (bool) $previewTo,
                );
                $notice->onQueue('mail');
                \Illuminate\Support\Facades\Mail::to($to[0])->queue($notice);
                $sent = count($to);
            } catch (\Throwable $e) {
                \Log::warning('oversight departure notice failed', ['e' => $e->getMessage()]);
            }
        } catch (\Throwable $e) {
            \Log::warning('oversight departure notice failed', ['e' => $e->getMessage()]);
        }

        return $sent;
    }

    /** "Aydan", "Aydan and Mylah", "Aydan, Mylah and Sara" — never a bare comma list. */
    private function joinNames(array $names): string
    {
        $n = array_values(array_filter($names));
        if (count($n) <= 1) { return (string) ($n[0] ?? ''); }
        $last = array_pop($n);
        return implode(', ', $n) . ' and ' . $last;
    }

    /**
     * GET /admin/email-catalogue — every email the system can send.
     *
     * Grouped for display, and each entry says honestly whether it can be shown
     * ('render'), sent as a real sample ('sample'), or only described ('none'). The
     * counts let the screen say "49 emails across 4 audiences" without the client
     * recounting a shape it does not own.
     */
    public function emailCatalogue(Request $request): JsonResponse
    {
        $grouped = \App\Support\EmailCatalogue::grouped();

        $out = [];
        foreach (\App\Support\EmailCatalogue::AUDIENCES as $key => $label) {
            $rows = $grouped[$key] ?? [];
            if (! $rows) {
                continue;
            }
            $out[] = [
                'key' => $key,
                'label' => $label,
                'count' => count($rows),
                'emails' => array_values($rows),
            ];
        }

        $all = \App\Support\EmailCatalogue::all();

        return response()->json([
            'audiences' => $out,
            'total' => count($all),
            'editable' => count(array_filter($all, fn ($e) => ($e['preview'] ?? '') === 'render')),
            'sampleable' => count(array_filter($all, fn ($e) => ($e['preview'] ?? '') === 'sample')),
        ]);
    }

    private function notifyFamilyDeparture($family, array $userIds, Request $request, ?array $owing = null, ?string $previewTo = null, ?string $lastDay = null): int
    {
        if (empty($userIds)) return 0;
        $sent = 0;

        try {
            $agencyId = (int) $this->getAgencyId($request);
            $agency = DB::table('agencies')->where('id', $agencyId)->first();
            $agencyName = $agency->name ?? 'KiddieTrac';
            $contact = $agency->contact_email ?? null;
            $phone = $agency->contact_phone ?? null;
            $tz = \App\Support\AgencyTime::tz($agencyId);
            $when = now()->setTimezone($tz);

            // The agency's own retention period, not a number chosen here.
            $years = null;
            try {
                $st = json_decode((string) ($agency->settings ?? ''), true);
                $y = $st['compliance']['child_record_years'] ?? null;
                if ($y) $years = (int) $y;
            } catch (\Throwable $e) {}

            $kids = DB::table('children')->where('family_id', $family->id)->whereNull('deleted_at')
                ->get(['first_name', 'preferred_name'])
                ->map(fn ($c) => trim((string) ($c->preferred_name ?: $c->first_name)))
                ->filter()->values()->all();
            $kidList = count($kids) ? implode(', ', $kids) : 'your child';

            $oversight = \App\Support\CentreScope::managers((int) $agencyId, (int) ($family->centre_id ?? 0))->whereNotNull('u.email')->distinct()->pluck('u.email')->all();
            if (!empty($agency->contact_email)) $oversight[] = $agency->contact_email;

            /* ── OUTSTANDING BALANCE ──────────────────────────────────────────
               Anthony, 2026-08-25: a family must not leave without being told, in
               writing, exactly what is owed and what happens if it is not paid.

               This is the last message that reaches them — their portal access ends
               moments later, so the invoices they could previously look up are about
               to become unreachable. That is precisely why the ledger is itemised
               here rather than merely summarised: it has to stand on its own as the
               record they keep. The tone is deliberately warm before it is firm. */
            $balanceBlock = '';
            if ($owing && ($owing['total'] ?? 0) > 0) {
                $money = fn ($v) => '$' . number_format((float) $v, 2);
                $rows = '';
                foreach (($owing['invoices'] ?? []) as $i => $inv) {
                    $due = $inv['due_at'] ? \Illuminate\Support\Carbon::parse($inv['due_at'])->format('j M Y') : '—';
                    $overdue = $inv['due_at'] && \Illuminate\Support\Carbon::parse($inv['due_at'])->isPast();
                    $rows .= '<tr>'
                        . '<td style="padding:9px 10px;border-top:1px solid #F1F5F9;font-size:13px;color:#0F172A;">'
                        .   e((string) $inv['number'])
                        . '</td>'
                        . '<td style="padding:9px 10px;border-top:1px solid #F1F5F9;font-size:13px;'
                        .   ($overdue ? 'color:#B91C1C;font-weight:700;' : 'color:#475569;') . '">'
                        .   e($due) . ($overdue ? ' (overdue)' : '')
                        . '</td>'
                        . '<td style="padding:9px 10px;border-top:1px solid #F1F5F9;font-size:13px;color:#475569;text-align:right;">'
                        .   e($money($inv['total']))
                        . '</td>'
                        . '<td style="padding:9px 10px;border-top:1px solid #F1F5F9;font-size:13px;color:#0F172A;font-weight:700;text-align:right;">'
                        .   e($money($inv['balance_due']))
                        . '</td></tr>';
                }

                $balanceBlock =
                      '<div style="margin:18px 0 0;padding:16px 18px;background:#FFF8EC;border:1px solid #FCD9A5;border-radius:12px;">'
                    . '<div style="font-size:15px;font-weight:800;color:#7A4E10;margin:0 0 8px;">'
                    .   'Before we close your file: ' . e($money($owing['total'])) . ' is still outstanding'
                    . '</div>'
                    . '<p style="margin:0 0 12px;font-size:14px;line-height:1.6;color:#7A4E10;">'
                    .   'Our records show ' . (int) $owing['count'] . ' unpaid invoice'
                    .   ((int) $owing['count'] === 1 ? '' : 's') . ', itemised below. Because your portal '
                    .   'access ends with this message, please keep this email — it is your copy of the ledger.'
                    . '</p>'
                    . '<table cellpadding="0" cellspacing="0" border="0" width="100%" role="presentation" '
                    .   'style="border-collapse:collapse;background:#fff;border-radius:9px;overflow:hidden;">'
                    . '<tr>'
                    .   '<th align="left" style="padding:8px 10px;font-size:10.5px;letter-spacing:.5px;text-transform:uppercase;color:#94A3B8;">Invoice</th>'
                    .   '<th align="left" style="padding:8px 10px;font-size:10.5px;letter-spacing:.5px;text-transform:uppercase;color:#94A3B8;">Due</th>'
                    .   '<th align="right" style="padding:8px 10px;font-size:10.5px;letter-spacing:.5px;text-transform:uppercase;color:#94A3B8;">Invoiced</th>'
                    .   '<th align="right" style="padding:8px 10px;font-size:10.5px;letter-spacing:.5px;text-transform:uppercase;color:#94A3B8;">Still owed</th>'
                    . '</tr>'
                    . $rows
                    . '<tr><td colspan="3" style="padding:10px;border-top:2px solid #EEF2F6;background:#FFFBF3;font-size:13px;font-weight:800;color:#0F172A;">Total outstanding</td>'
                    .   '<td style="padding:10px;border-top:2px solid #EEF2F6;background:#FFFBF3;font-size:15px;font-weight:800;color:#B45309;text-align:right;">'
                    .   e($money($owing['total'])) . '</td></tr>'
                    . '</table>'
                    . '<p style="margin:14px 0 0;font-size:14px;line-height:1.65;color:#7A4E10;">'
                    .   'We would much rather settle this with you directly than through anyone else, so please '
                    .   'arrange payment in full at your earliest opportunity. If an invoice looks wrong, or you '
                    .   'need a little time, tell us — we will work something out with you, and we would far '
                    .   'sooner hear from you than not.'
                    . '</p>'
                    . '<p style="margin:10px 0 0;font-size:14px;line-height:1.65;color:#7A4E10;">'
                    .   'We do have to be straightforward with you about the alternative: where an account '
                    .   'remains unpaid and we have not been able to reach an arrangement, ' . e($agencyName)
                    .   ' reserves the right to recover the amount owed, including by referring the account to '
                    .   'a collections agency. That is genuinely a last resort, and one a single reply from you '
                    .   'will almost always avoid.'
                    . '</p>'
                    . '</div>';
            }

            $users = DB::table('users')->whereIn('id', $userIds)->whereNull('deleted_at')
                ->whereNotNull('email')->get(['id', 'first_name', 'email']);

            /* PREVIEW: render and send exactly this notice to one address, with no
               oversight copies and no real family touched. The wording here makes a
               demand for money, so it has to be reviewable before anyone receives it
               for real — and the only trustworthy preview is the live code path, not
               a second copy of the markup that drifts. */
            if ($previewTo) {
                $users = collect([(object) ['id' => 0, 'first_name' => 'there', 'email' => $previewTo]]);
            }

            foreach ($users as $u) {
                $first = trim((string) ($u->first_name ?? '')) ?: 'Hello';

                $records = '<strong>What happens to the records.</strong> '
                    . e($kidList) . '\'s enrolment, attendance, daily care notes, and any medication, '
                    . 'allergy or incident information form part of ' . e($agencyName) . '\'s licensed '
                    . 'child care records. The agency is required to keep these'
                    . ($years ? ' for ' . (int) $years . ' years after a child leaves' : ' for a period set by law')
                    . ', and cannot delete them on request while that requirement applies. '
                    . 'Invoices, payments and receipts are kept for as long as tax rules require. '
                    . 'Photos and videos shared with you through the app are no longer reachable from '
                    . 'your account; copies you have already saved remain yours.';

                $reach = 'If you would like a copy of your records, or you think this has been done in '
                    . 'error, please contact ' . e($agencyName);
                if ($contact || $phone) {
                    $reach .= ' — ' . implode(' or ', array_filter([
                        $contact ? '<a href="mailto:' . e($contact) . '" style="color:#1F6FB2;">' . e($contact) . '</a>' : null,
                        $phone ? e($phone) : null,
                    ]));
                }
                $reach .= '.';

                /* A family that gave notice has not left yet, and telling them their
                   access "has now ended" while they are still attending would be both
                   wrong and alarming. The letter says which of the two it is. */
                $leaveDate = $lastDay ? \Illuminate\Support\Carbon::parse($lastDay) : null;
                $isFutureLeave = $leaveDate && $leaveDate->toDateString() > \App\Support\AgencyTime::today();

                $opening = $isFutureLeave
                    ? e($kidList) . ' will be leaving ' . e($agencyName) . ' on <strong>'
                        . e($leaveDate->format('l, j F Y')) . '</strong>. Everything carries on as '
                        . 'normal until then — you keep your parent portal access, and the daily '
                        . 'updates continue right up to their last day.'
                    : e($kidList) . ' has been de-enrolled from ' . e($agencyName)
                        . ($leaveDate ? ', with a last day of <strong>' . e($leaveDate->format('l, j F Y')) . '</strong>' : '')
                        . ', and your access to the parent portal has now ended. You will not be able to sign in.';

                $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . e($first) . ',</p>'
                    . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . $opening . '</p>'
                    . $balanceBlock
                    . \App\Services\EmailTemplate::calloutBox($records, 'info')
                    . '<p style="margin:14px 0 0;font-size:14px;line-height:1.6;color:#475569;">' . $reach . '</p>'
                    . '<p style="margin:16px 0 0;font-size:15px;line-height:1.6;color:#0F172A;">'
                    . 'Thank you for the time ' . e($kidList) . ' spent with ' . e($agencyName) . '. '
                    . 'It was a privilege to be part of their days, and we wish your family every '
                    . 'happiness in what comes next.</p>'
                    . '<p style="margin:14px 0 0;font-size:12.5px;line-height:1.6;color:#94A3B8;">'
                    . 'Recorded ' . e($when->format('l, j F Y')) . ' at ' . e($when->format('g:i A'))
                    . ' (' . e($when->format('T')) . ').</p>';

                $html = \App\Services\EmailTemplate::wrap($agencyId, $body, [
                    'eyebrow' => 'DE-ENROLMENT',
                    'title' => 'Thank you, and goodbye for now',
                    'subtitle' => $agencyName,
                    'preheader' => e($kidList) . ' has been de-enrolled from ' . e($agencyName) . '.',
                ]);

                $owed = $balanceBlock !== '';
                $bcc = $previewTo ? [] : array_values(array_unique(array_filter($oversight, function ($e) use ($u) {
                    return $e && strcasecmp(trim($e), trim((string) $u->email)) !== 0;
                }))); // (ternary above: preview => [])
                $bcc = array_slice($bcc, 0, 15);

                try {
                    /* QUEUED (2026-09-14). This sent synchronously, and so did the two
                       notices beside it, so deleting a family cost the admin one mail
                       round-trip per recipient while they watched a spinner. Measured on
                       this host: ~540ms a send through sendmail, which forks a process
                       per message; family 107 sent six and took 3,140ms, family 92 four
                       days earlier took 3,144ms on completely different data.

                       The closure is why it was synchronous — a queued mailable is
                       serialized and a Closure cannot be — so everything it set travels
                       on AgencyHtmlNotice as a scalar instead.

                       X-KT-Account-Notice matters MORE now, not less: the family's logins
                       are closed moments after this returns, so the send now certainly
                       happens after the close rather than probably before it, and a closed
                       account is exactly what the mail gate blocks. The header is the
                       existing exemption and SuppressAgencyMail strips it before the
                       message leaves. */
                    $notice = new \App\Mail\AgencyHtmlNotice(
                        bodyHtml: $html,
                        subjectLine: $previewTo
                            ? ('[Preview] ' . $agencyName . ' de-enrolment notice')
                            : ($owed
                                ? ('Leaving ' . $agencyName . ' — your records, access and outstanding balance')
                                : ('Leaving ' . $agencyName . ' — your records and access')),
                        agencyId: $agencyId,
                        bccList: $bcc ?: null,
                        accountNotice: true,
                        bypassSuppression: (bool) $previewTo,
                    );
                    $notice->onQueue('mail');
                    \Illuminate\Support\Facades\Mail::to($u->email)->queue($notice);
                    $sent++;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('De-enrolment notice could not be sent', [
                        'user_id' => $u->id, 'family_id' => $family->id, 'error' => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('De-enrolment notice failed', [
                'family_id' => $family->id ?? null, 'error' => $e->getMessage(),
            ]);
        }

        return $sent;
    }

    /**
     * Tell a family that their portal access has been paused, or restored.
     *
     * Suspending a family locks out exactly the same people that deactivating a user
     * does, and that path has sent a notice for some time. This one sent nothing, so
     * a parent met a refused login with no reason given and nobody named to ask.
     *
     * The wording is not the deactivation notice reworded. A suspension is temporary,
     * and the thing a parent most needs to hear is the thing a lockout most strongly
     * implies is false: the child's place and records are untouched. That goes first.
     *
     * Returns how many people were actually emailed.
     */
    private function notifyFamilyAccess($family, array $userIds, Request $request, bool $restored): int
    {
        if (empty($userIds)) return 0;
        $sent = 0;

        try {
            $agencyId = (int) $this->getAgencyId($request);
            $agency = DB::table('agencies')->where('id', $agencyId)->first();
            $agencyName = $agency->name ?? 'KiddieTrac';
            $contact = $agency->contact_email ?? null;
            $phone = $agency->contact_phone ?? null;
            $tz = \App\Support\AgencyTime::tz($agencyId);
            $when = now()->setTimezone($tz);

            // Children on this family, named — a parent reads their child's name
            // before they read anything else on the page.
            $kids = DB::table('children')->where('family_id', $family->id)->whereNull('deleted_at')
                ->get(['first_name', 'preferred_name'])
                ->map(fn ($c) => trim((string) ($c->preferred_name ?: $c->first_name)))
                ->filter()->values()->all();
            $kidList = count($kids) ? implode(', ', $kids) : 'your child';

            // The same oversight copy the deactivation notice takes: BCC, never CC,
            // so the family is not handed a list of who was told.
            $oversight = \App\Support\CentreScope::managers((int) $agencyId, (int) ($family->centre_id ?? 0))->whereNotNull('u.email')->distinct()->pluck('u.email')->all();
            if (!empty($agency->contact_email)) $oversight[] = $agency->contact_email;

            $users = DB::table('users')->whereIn('id', $userIds)->whereNull('deleted_at')
                ->whereNotNull('email')->get(['id', 'first_name', 'email']);

            foreach ($users as $u) {
                $first = trim((string) ($u->first_name ?? '')) ?: 'Hello';

                if ($restored) {
                    $lead = 'Your access to the ' . e($agencyName) . ' parent portal has been restored. '
                          . 'You can sign in again as normal.';
                    $box = '<strong>Nothing was lost.</strong> Your messages, photos, daily updates and '
                         . 'records for ' . e($kidList) . ' are exactly as you left them.';
                    $tone = 'success';
                    $subject = 'Your ' . $agencyName . ' portal access has been restored';
                    $eyebrow = 'ACCESS RESTORED';
                } else {
                    $lead = 'Your access to the ' . e($agencyName) . ' parent portal has been paused. '
                          . 'You will not be able to sign in until it is lifted.';
                    // Said first and said plainly, because the lockout itself implies
                    // the opposite and that is the fear worth answering immediately.
                    $box = '<strong>This does not affect ' . e($kidList) . '.</strong> '
                         . 'Their enrolment, attendance and care records are unchanged, and nothing has been '
                         . 'deleted. This is a pause on portal sign-in only, and it can be lifted.';
                    $tone = 'warning';
                    $subject = 'Your ' . $agencyName . ' portal access has been paused';
                    $eyebrow = 'ACCESS PAUSED';
                }

                $reach = 'Please speak to ' . e($agencyName);
                if ($contact || $phone) {
                    $reach .= ' — ' . implode(' or ', array_filter([
                        $contact ? '<a href="mailto:' . e($contact) . '" style="color:#1F6FB2;">' . e($contact) . '</a>' : null,
                        $phone ? e($phone) : null,
                    ]));
                }
                $reach .= $restored ? '.' : ' if you are not sure why, or to have it lifted.';

                // A suspension is an administrative state, not a verdict on the family.
                // The people reading this have been trusting the agency with their
                // child; the note costs nothing and the absence of it reads as coldness
                // at the exact moment it lands hardest.
                $thanks = $restored
                    ? 'Thank you for your patience, and for continuing to trust '
                      . e($agencyName) . ' with ' . e($kidList) . '.'
                    : 'Thank you for the time ' . e($kidList) . ' has spent with '
                      . e($agencyName) . '. We appreciate your family choosing us, and '
                      . 'this note is not a reflection on you or your child.';

                $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . e($first) . ',</p>'
                    . '<p style="margin:0 0 14px;font-size:15px;line-height:1.6;">' . $lead . '</p>'
                    . \App\Services\EmailTemplate::calloutBox($box, $tone)
                    . '<p style="margin:14px 0 0;font-size:14px;line-height:1.6;color:#475569;">' . $reach . '</p>'
                    . '<p style="margin:14px 0 0;font-size:14px;line-height:1.6;color:#334155;">' . $thanks . '</p>'
                    . '<p style="margin:14px 0 0;font-size:12.5px;line-height:1.6;color:#94A3B8;">'
                    . 'Recorded ' . e($when->format('l, j F Y')) . ' at ' . e($when->format('g:i A'))
                    . ' (' . e($when->format('T')) . ').</p>';

                $html = \App\Services\EmailTemplate::wrap($agencyId, $body, [
                    'eyebrow' => $eyebrow,
                    'title' => $restored ? 'Your portal access is back' : 'Your portal access has been paused',
                    'subtitle' => $agencyName,
                    'preheader' => strip_tags($lead),
                ]);

                $bcc = array_values(array_unique(array_filter($oversight, function ($e) use ($u) {
                    return $e && strcasecmp(trim($e), trim((string) $u->email)) !== 0;
                })));
                $bcc = array_slice($bcc, 0, 15);

                try {
                    \App\Services\AgencyMailer::forAgency($agencyId)->html($html, function ($m) use ($u, $subject, $bcc) {
                            $m->to($u->email)->subject($subject);
                            if ($bcc) $m->bcc($bcc);
                            // This notice is ABOUT the suspension, so it has to reach
                            // a suspended address. Without the header the gate that
                            // pauses their notifications would swallow the very email
                            // that explains why they are paused.
                            $m->getHeaders()->addTextHeader('X-KT-Account-Notice', '1');
                        });
                    $sent++;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Family access notice could not be sent', [
                        'user_id' => $u->id, 'family_id' => $family->id, 'error' => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // Suspending must succeed even when telling people fails - but the failure
            // is logged, because "was the family told?" is what gets asked later.
            \Illuminate\Support\Facades\Log::error('Family access notice failed', [
                'family_id' => $family->id ?? null, 'error' => $e->getMessage(),
            ]);
        }

        return $sent;
    }

    /** Shared scope guard for family write actions (mirrors destroyFamily). */
    private function familyForWrite(Request $request, int $familyId)
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        $callerIsPlatformAdmin = DB::table('role_assignments')
            ->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();
        $family = DB::table('families')->where('id', $familyId)->whereNull('deleted_at')->first();
        if (!$family) return response()->json(['message' => 'Not found'], 404);
        if (!$callerIsPlatformAdmin) {
            $centreIds = $this->getCentreIds($agencyId);
            if (!in_array($family->centre_id, $centreIds, true)
                && !in_array((int) $family->id, \App\Support\AgencyWaitlist::familyIds((int) $agencyId), true)) {   // waitlisted (2026-11-24)
                return response()->json(['message' => 'Family not in your agency'], 403);
            }
        }
        return $family;
    }

    // ════════════════════════════════════════════════════════════════
    //   AGENCY ANALYTICS (richer than dashboard)
    // ════════════════════════════════════════════════════════════════

    public function analytics(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);

        $centreIds = $this->getCentreIds($agencyId);

        // 30 days of new enrollments
        $thirtyDaysAgo = Carbon::now()->subDays(30);
        $newEnrollments = DB::table('children')
            ->join('families', 'families.id', '=', 'children.family_id')
            ->whereIn('families.centre_id', $centreIds ?: [0])
            ->where('children.enrolled_at', '>=', $thirtyDaysAgo)
            ->whereNull('children.deleted_at')
            ->count();

        // 30 days of withdrawals
        $withdrawals = DB::table('children')
            ->join('families', 'families.id', '=', 'children.family_id')
            ->whereIn('families.centre_id', $centreIds ?: [0])
            ->where('children.withdrawn_at', '>=', $thirtyDaysAgo)
            ->count();

        // Revenue this month
        $monthStart = \App\Support\AgencyTime::boundaryUtc(null, 'month');
        $revenueThisMonth = DB::table('payments')
            ->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->whereIn('invoices.centre_id', $centreIds ?: [0])
            ->where('payments.status', 'succeeded')
            ->where('payments.paid_at', '>=', $monthStart)
            ->sum('payments.amount');

        // Outstanding receivables
        $outstanding = DB::table('invoices')
            ->whereIn('centre_id', $centreIds ?: [0])
            ->whereIn('status', ['sent', 'partial', 'overdue'])
            ->sum('balance_due');

        /* USERS BY ROLE - EVERY ROLE, AS IT IS CREATED (2026-11-09, Anthony: "user by roles card on agency overview =
           make sure it captures all new roles as they are created"). The card drew a fixed five (admins, directors,
           educators, parents, auditors): home visitors, sales and every custom role were counted in the total but left
           out of the circle and the legend. The list is now the agency's own role catalogue (the roles table: the
           built-in roles and any it has created, named as the agency named them) plus anything actually assigned, so a
           new role shows - at 0 - the moment it exists. Only open accounts count (a closed or suspended login is not a
           user), and the total is people, not role rows: someone who is both a director and a parent is one user. */
        $live = DB::table('role_assignments as ra')
            ->join('users as u', 'u.id', '=', 'ra.user_id')
            ->whereNull('u.deleted_at')
            ->whereNotIn('u.status', \App\Support\Audience::OFF_STATUSES)
            ->where('ra.active', true)
            ->where('ra.role', '!=', 'platform_admin')
            ->where(function ($q) use ($agencyId, $centreIds) {
                $q->where('ra.agency_id', $agencyId);
                if (!empty($centreIds)) $q->orWhereIn('ra.centre_id', $centreIds);
            });
        $byRole = (clone $live)->select('ra.role', DB::raw('count(distinct ra.user_id) as cnt'))->groupBy('ra.role')
            ->pluck('cnt', 'role')->map(fn ($v) => (int) $v)->all();
        $usersTotal = (int) (clone $live)->distinct()->count('ra.user_id');
        $catalogue = DB::table('roles')->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('agency_id', $agencyId)->orWhereNull('agency_id'))
            ->orderByRaw('agency_id is null')   // the agency's own name for a role first
            ->get(['key', 'name']);
        $names = [];
        foreach ($catalogue as $r) { if ($r->key !== 'platform_admin' && ! isset($names[$r->key])) $names[$r->key] = (string) $r->name; }
        $plain = ['guardian' => 'Parents', 'agency_admin' => 'Admins', 'centre_director' => 'Directors', 'educator' => 'Educators',
            'home_visitor' => 'Home visitors', 'auditor' => 'Auditors', 'sales_rep' => 'Sales'];
        $order = array_keys($plain);
        $keys = array_values(array_unique(array_merge(array_keys($names), array_keys($byRole))));
        usort($keys, function ($a, $b) use ($order, $byRole) {
            $ia = array_search($a, $order, true); $ib = array_search($b, $order, true);
            if ($ia !== false || $ib !== false) return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
            return ($byRole[$b] ?? 0) <=> ($byRole[$a] ?? 0) ?: strcmp($a, $b);
        });
        $roleList = array_map(fn ($k) => [
            'key' => $k,
            'label' => $plain[$k] ?? ($names[$k] ?? ucwords(str_replace('_', ' ', $k))),
            'count' => $byRole[$k] ?? 0,
            'custom' => ! isset($plain[$k]),
        ], $keys);

        return response()->json([
            'last_30_days' => [
                'new_enrollments' => $newEnrollments,
                'withdrawals' => $withdrawals,
                'net' => $newEnrollments - $withdrawals,
            ],
            'this_month' => [
                'revenue' => (float) $revenueThisMonth,
                'outstanding' => (float) $outstanding,
            ],
            'users_by_role' => $byRole,
            'roles' => $roleList,
            'users_total' => $usersTotal,
        ]);
    }

    // ════════════════════════════════════════════════════════════════
    //   v22p1.2 — user lifecycle: delete, reset password, resend welcome
    // ════════════════════════════════════════════════════════════════

    /**
     * Verify a target user is within the admin's agency (staff via role_assignments,
     * or guardian via families.centre_id).
     *
     * SECURITY (v22p96): membership is checked against the ACTIVE agency for
     * everyone, platform_admins included. The prior v22p30 short-circuit
     * (`if platform_admin return true`) let a super-admin read (userProfile) and
     * mutate (delete/reset-password/resend/reopen/avatar) any user in any tenant
     * regardless of which agency they were viewing — a cross-tenant leak. Because
     * $agencyId comes from getAgencyId() (which resolves the X-Active-Agency-Id a
     * platform_admin has switched into), a super-admin still manages any agency —
     * one at a time, by selecting it. To act on another agency's user, switch to
     * that agency first.
     */
    private function userBelongsToAgency(int $userId, int $agencyId): bool
    {
        $centreIds = $this->getCentreIds($agencyId);

        $here = DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where(function ($q) use ($agencyId, $centreIds) {
                $q->where('agency_id', $agencyId);
                if (!empty($centreIds)) $q->orWhereIn('centre_id', $centreIds);
            })
            ->pluck('active');
        $guardianHere = ! empty($centreIds) && DB::table('guardians')
            ->join('families', 'families.id', '=', 'guardians.family_id')
            ->where('guardians.user_id', $userId)
            ->whereIn('families.centre_id', $centreIds)
            ->exists();
        if ($guardianHere || $here->contains(fn ($a) => (bool) $a)) return true;
        if ($here->isEmpty()) return false;

        /* ONLY A FORMER MEMBER HERE (2026-11-05 leak sweep). Inactive rows kept a person "in" an
           agency for ever, so the old agency's admin could still reset the password of, edit or
           delete an account the person now uses at ANOTHER agency - taking over their access there.
           A former member stays manageable here only while they are active nowhere else. */
        return ! $this->activeInAnotherAgency($userId, $agencyId);
    }

    /** The agency a family (deleted or not) belongs to, through its centre. */
    private function familyAgencyId(int $familyId): ?int
    {
        $a = DB::table('families as f')->join('centres as c', 'c.id', '=', 'f.centre_id')->where('f.id', $familyId)->value('c.agency_id');
        return $a ? (int) $a : null;
    }

    /* DELETING OR CLOSING AN ACCOUNT IS NOT ONE AGENCY'S CALL WHEN THE PERSON IS ALSO ELSEWHERE
       (2026-11-05 leak sweep). Both close the whole account (users.status, every role, every
       session), so an agency admin could lock a platform admin, or someone who also works or
       parents at another agency, out of all of it. Such a person loses their role HERE instead
       (User management -> role), which only this agency's access depends on. Null = allowed. */
    private function closureCrossesTenants(Request $request, int $userId): ?string
    {
        if (in_array('platform_admin', \App\Support\AgencyRole::names($request), true)) return null;
        $agencyId = (int) $this->getAgencyId($request);
        $isPlatform = DB::table('role_assignments')->where('user_id', $userId)->where('active', true)
            ->whereIn('role', ['platform_admin', 'reseller_admin'])->exists();
        if ($isPlatform || $this->activeInAnotherAgency($userId, $agencyId)) {
            return 'This person also has access outside your agency, so their account cannot be closed from here. '
                . 'Remove their role in your agency instead.';
        }
        return null;
    }

    private function activeInAnotherAgency(int $userId, int $agencyId): bool
    {
        $roleElsewhere = DB::table('role_assignments as ra')
            ->leftJoin('centres as c', 'c.id', '=', 'ra.centre_id')
            ->where('ra.user_id', $userId)->where('ra.active', true)->where('ra.role', '!=', 'platform_admin')
            ->whereRaw('COALESCE(ra.agency_id, c.agency_id) IS NOT NULL')
            ->whereRaw('COALESCE(ra.agency_id, c.agency_id) <> ?', [$agencyId])
            ->exists();
        if ($roleElsewhere) return true;

        return DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
            ->join('centres as c', 'c.id', '=', 'f.centre_id')
            ->where('g.user_id', $userId)->whereNull('f.deleted_at')->where('c.agency_id', '!=', $agencyId)
            ->exists();
    }

    /**
     * DELETE /admin/users/{user}
     * Soft-delete the user, deactivate role assignments, revoke tokens.
     * Does not cascade to families or children — those keep their guardian link
     * intact for audit (but the user can no longer log in).
     */
    /**
     * Emails that are permanently protected: always super-admin, never deletable.
     * Guarded across every delete path so the platform always retains an owner.
     */
    private const PROTECTED_SUPER_ADMINS = ['mr.anthonyhosein@gmail.com'];

    private function isProtectedEmail(?string $email): bool
    {
        return $email !== null && in_array(strtolower(trim($email)), self::PROTECTED_SUPER_ADMINS, true);
    }

    public function destroyUser(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if ($userId === $request->user()->id) {
            return response()->json(['message' => 'You cannot delete your own account.'], 422);
        }
        if (!$this->userBelongsToAgency($userId, $agencyId)) {
            return response()->json(['message' => 'User not in your agency'], 403);
        }

        $user = DB::table('users')->where('id', $userId)->first();
        if (!$user) return response()->json(['message' => 'User not found'], 404);

        // Protected super-admin account — can never be deleted or deactivated.
        if ($this->isProtectedEmail($user->email ?? null)) {
            return response()->json(['message' => 'This is the protected super-admin account and cannot be deleted.'], 422);
        }
        if ($why = $this->closureCrossesTenants($request, $userId)) {
            return response()->json(['message' => $why], 422);
        }

        /* Which rooms were theirs. Captured BEFORE the delete so it can go in the audit
           payload — a room assignment is an operational fact, and losing the record of
           who covered what makes a departure impossible to reconstruct. */
        $hadRooms = DB::table('educator_rooms as er')
            ->leftJoin('rooms as r', 'r.id', '=', 'er.room_id')
            ->where('er.user_id', $userId)
            ->get(['er.room_id', 'r.name'])
            ->map(fn ($r) => ['room_id' => (int) $r->room_id, 'name' => $r->name])
            ->values()->all();

        DB::transaction(function () use ($userId) {
            DB::table('role_assignments')->where('user_id', $userId)->update([
                'active' => false,
            ]);
            /* End their sessions. The API refuses the old role from the next request
               either way, but the browser keeps the roles it cached at sign-in, so
               without this a deactivated admin goes on being shown a staff menu whose
               every call 403s. */
            \App\Support\RoleChange::endSessions($userId);
            /* Take them off their rooms (2026-08-25). Deactivating used to leave
               educator_rooms untouched, and SIX readers pluck educators by room without
               checking the person is still active — WithdrawalController, SmsController,
               FamilyController, the transfer and walk notifiers, RoomController. So a
               departed educator kept receiving "a child has been withdrawn" emails and
               still showed to families as the person covering that room. */
            DB::table('educator_rooms')->where('user_id', $userId)->delete();
            // Revoke any sanctum tokens so the user is logged out instantly.
            DB::table('personal_access_tokens')->where('tokenable_id', $userId)->delete();
            DB::table('users')->where('id', $userId)->update([
                'status' => 'deactivated',
                'deleted_at' => now(),
                'updated_at' => now(),
            ]);
            \App\Support\AccountStatus::closeRoles([$userId]);
        });

        /* Of the rooms they covered, which now have NOBODY active on them. This is the
           thing an admin actually needs to know at the moment somebody leaves, and it was
           never surfaced — a departure could silently leave a room unstaffed. */
        $roomsLeftUnstaffed = [];
        foreach ($hadRooms as $room) {
            $stillCovered = DB::table('educator_rooms as er')
                ->join('users as u', 'u.id', '=', 'er.user_id')
                ->where('er.room_id', $room['room_id'])
                ->whereNull('u.deleted_at')
                ->whereNotIn('u.status', \App\Support\Audience::OFF_STATUSES)
                ->exists();
            if (! $stillCovered) {
                $roomsLeftUnstaffed[] = $room;
            }
        }

        // Tell the person. Their access has just been withdrawn; finding out by
        // failing to sign in is both discourteous and, for a privacy request, no
        // record at all. States what was withdrawn, when (in the agency's own
        // timezone), what happens to their information, and who to ask about it.
        $emailSent = false;
        if (!empty($user->email)) {
            try {
                $agency = DB::table('agencies')->where('id', $agencyId)->first();
                $agencyName = $agency->name ?? 'KiddieTrac';
                $contact = $agency->contact_email ?? null;
                $phone = $agency->contact_phone ?? null;
                $tz = \App\Support\AgencyTime::tz($agencyId);
                $when = now()->setTimezone($tz);
                $first = trim((string) ($user->first_name ?? '')) ?: 'Hello';

                // Retention is a per-agency policy setting; quote theirs when it is
                // set rather than inventing a number in an email about their rights.
                $retention = null;
                try {
                    $settings = json_decode((string) ($agency->settings ?? ''), true);
                    $months = $settings['retention']['staff_records_months']
                        ?? ($settings['retention_months'] ?? null);
                    if ($months) $retention = (int) $months;
                } catch (\Throwable $e) {}

                // Who is this? A parent's question is about their CHILD's records; an
                // educator's is about employment. Answering with the other one is
                // the same as not answering.
                $roles = DB::table('role_assignments')->where('user_id', $userId)
                    ->pluck('role')->map(fn ($r) => (string) $r)->all();
                $isGuardian = in_array('guardian', $roles, true);
                $isStaff = (bool) array_intersect($roles,
                    ['educator', 'centre_director', 'agency_admin', 'home_visitor', 'auditor', 'sales_rep', 'platform_admin']);

                $records = [];
                if ($isGuardian) {
                    $records[] = '<strong>Your child\'s records</strong> — enrolment, attendance, daily care notes, '
                        . 'medication and allergy information, and any incident reports — are part of the agency\'s '
                        . 'licensed child care records. The agency is required to keep these, and cannot delete them '
                        . 'on request while that requirement applies.';
                    $records[] = '<strong>Your own contact and billing records</strong> — invoices, payments and receipts — '
                        . 'are kept for as long as tax and financial record-keeping rules require.';
                    $records[] = '<strong>Photos and videos of your child</strong> shared with you through the app are '
                        . 'removed from your access immediately. Copies you have already downloaded remain yours.';
                }
                if ($isStaff) {
                    $records[] = '<strong>Employment and payroll records</strong> — hours worked, pay, and related '
                        . 'documents — are kept for the period employment and tax rules require.';
                    $records[] = '<strong>Qualification and screening records</strong> — certifications, first aid and CPR, '
                        . 'and police record checks — form part of the agency\'s licensing records and are kept for as '
                        . 'long as those obligations apply.';
                    $records[] = '<strong>Work you recorded</strong> — attendance you took, care you logged, reports you '
                        . 'filed — stays on the children\'s records, because it is part of those children\'s history and '
                        . 'not personal information about you that can be withdrawn.';
                }
                if (!$records) {
                    $records[] = 'Records the agency is required by law to keep are retained for as long as that '
                        . 'requirement applies; everything else is removed.';
                }
                $recordsHtml = '<ul style="margin:8px 0 0;padding-left:18px;font-size:13.5px;color:#334155;">'
                    . implode('', array_map(fn ($r) => '<li style="margin-bottom:7px;line-height:1.55;">' . $r . '</li>', $records))
                    . '</ul>';

                /* On the standard shell (2026-10-27): the hand-built version had a CSS gradient
                   header and light panels with no dark-mode rules, so it broke in dark mode. */
                $p = 'margin:0 0 12px;font-size:14.5px;color:#1E293B;line-height:1.6;';
                $inner = '<p style="' . $p . '">' . e($first) . ',</p>'
                    . '<p style="' . $p . '">Your KiddieTrac account with <strong>' . e($agencyName) . '</strong> was deactivated on '
                    .   e($when->format('D, M j, Y')) . ' at ' . e($when->format('g:i A')) . ' (' . e($when->format('T')) . ').</p>'
                    . '<p style="' . $p . '">You can no longer sign in, and you have been signed out of any device where you were still signed in. '
                    .   'No further emails or notifications will be sent to you from this agency.</p>'
                    . '<table role="presentation" class="kt-panel" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:16px 0;border-collapse:separate;">'
                    .   '<tr><td class="kt-panel" bgcolor="#F8FAFC" style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:14px 16px;">'
                    .     '<div class="kt-muted" style="font-size:11px;font-weight:800;letter-spacing:1px;color:#64748B;text-transform:uppercase;margin-bottom:6px;">What happens to your information</div>'
                    .     '<p style="margin:0;font-size:13.5px;color:#334155;line-height:1.6;">Some records must be kept by law even after access ends. Those are retained for as long as the law requires'
                    .       ($retention ? ', in line with this agency\'s retention policy of ' . (int) $retention . ' months' : '')
                    .       ', held securely, used for no other purpose, and then destroyed. Anything not covered by such an obligation is removed.</p>'
                    .     $recordsHtml
                    .     '<p style="margin:10px 0 0;font-size:13.5px;color:#334155;line-height:1.6;">You may ask for a copy of the personal information held about you, ask for a correction, or ask what is kept and for how long. Write to the contact below and the agency will respond.</p>'
                    .   '</td></tr></table>'
                    . '<p style="margin:0 0 6px;font-size:14.5px;color:#1E293B;line-height:1.6;">If this was not expected, please contact '
                    .   ($contact ? '<a href="mailto:' . e($contact) . '" style="color:#1F6FB2;">' . e($contact) . '</a>' : 'your agency administrator')
                    .   ($phone ? ' or call ' . e($phone) : '')
                    .   ' — it can be reversed.</p>'
                    . '<p class="kt-muted" style="margin:16px 0 0;font-size:12px;color:#64748B;line-height:1.6;">This is an automated message about your account. '
                    .   'It was sent because your access was removed, and it is not marketing — there is nothing to unsubscribe from. '
                    .   'For questions about your information, or to request a copy, reply to this email or contact the agency directly. '
                    .   'Sent ' . e($when->format('D, M j, Y g:i A T')) . '.</p>';
                $body = \App\Services\EmailTemplate::wrap($agencyId, $inner, [
                    'eyebrow' => 'ACCOUNT',
                    'title' => 'Your access has been removed',
                    'subtitle' => $agencyName,
                    'preheader' => 'Your ' . $agencyName . ' account was deactivated. Here is what happens to your information.',
                ]);

                // BCC the people accountable for the decision: the agency's own contact
                // address (the owner) and its admins and directors. BCC rather than CC
                // deliberately — the person being deactivated should not be handed a
                // list of who was told, and the recipients do not need to see each
                // other. It doubles as the agency's own copy of the notice, which is
                // the record that matters if the removal is ever questioned.
                $oversight = \App\Support\CentreScope::managers((int) $agencyId, \App\Support\CentreScope::centresOfUser((int) $userId, (int) $agencyId))->whereNotNull('u.email')->distinct()->pluck('u.email')->all();
                if (!empty($agency->contact_email)) $oversight[] = $agency->contact_email;

                // Never copy the person being removed on the notice about their own
                // removal, and keep the list sane if an agency has many directors.
                $bcc = array_values(array_unique(array_filter($oversight, function ($e) use ($user) {
                    return $e && strcasecmp(trim($e), trim((string) $user->email)) !== 0;
                })));
                $bcc = array_slice($bcc, 0, 15);

                \App\Services\AgencyMailer::forAgency($agencyId)->html($body, function ($m) use ($user, $agencyName, $bcc) {
                    $m->to($user->email)->subject('Your ' . $agencyName . ' account has been deactivated');
                    if ($bcc) $m->bcc($bcc);
                    // Same reason as the suspension notice: it is addressed to someone
                    // whose account has just been closed, which is precisely the state
                    // the new gate blocks.
                    $m->getHeaders()->addTextHeader('X-KT-Account-Notice', '1');
                });
                $emailSent = true;
            } catch (\Throwable $e) {
                // Never block the deactivation itself — but do not lose the failure,
                // because "was the person told?" is exactly what gets asked later.
                \Illuminate\Support\Facades\Log::error('Deactivation notice could not be sent', [
                    'user_id' => $userId, 'error' => $e->getMessage(),
                ]);
            }
        }

        $this->audit($request->user()->id, 'user.deleted', 'user', $userId, [
            'email' => $user->email,
            'notice_emailed' => $emailSent,
            // What they covered, and what is now uncovered. Without this a departure
            // leaves no record of which rooms changed hands.
            'rooms_removed' => $hadRooms,
            'rooms_left_unstaffed' => $roomsLeftUnstaffed,
        ]);

        /* Say plainly if a room now has nobody on it. This is the one thing an admin needs
           at the moment somebody leaves, and it used to be silent. */
        $msg = 'User deactivated.';
        if ($roomsLeftUnstaffed) {
            $names = array_values(array_filter(array_map(fn ($r) => $r['name'] ?? null, $roomsLeftUnstaffed)));
            $msg .= ' '.count($roomsLeftUnstaffed).' '
                .(count($roomsLeftUnstaffed) === 1 ? 'room now has no educator' : 'rooms now have no educator')
                .($names ? ': '.implode(', ', $names) : '').'.';
        }

        return response()->json([
            'message' => $msg,
            'id' => $userId,
            'notice_emailed' => $emailSent,
            'rooms_removed' => $hadRooms,
            'rooms_left_unstaffed' => $roomsLeftUnstaffed,
        ]);
    }

    /**
     * POST /admin/users/{user}/reset-password
     * Generate a fresh temporary password, set it on the user, and email them
     * a notice with the temp password and a "use Forgot password" link.
     * Body: { send_email?: bool, set_status_invited?: bool }
     */
    /**
     * The sign-in line for a temp-password email: names the username when, and only
     * when, the address carries more than one account that can actually sign in.
     *
     * One person can hold several Kiddietrac accounts under one email address - an
     * educator and a home visitor, or a live account and a demo one. Login refuses to
     * guess between them and asks for a username instead, which is correct. What was
     * missing is that nothing ever TOLD anyone their username, so a perfectly valid
     * temporary password hit a prompt the recipient could not answer.
     *
     * Lloydene King, 2026-09-14: two accounts on lloy_king@ilearnhcc.com, a temp
     * password emailed twice, and seven sign-in attempts that never got as far as the
     * password because the username prompt came first.
     *
     * Scoped the way the front door is - not deleted, not switched off - so an
     * off-boarded account does not drag a username line into an email that does not
     * need one. A single-account address gets exactly the email it got before.
     */
    /**
     * Mail a password-reset link for ONE account.
     *
     * Built the way AuthController::forgotPassword builds it — `password_resets`, a
     * sha256 of the token, an expiry, and reset-password.html on the PORTAL host — and
     * stamped with user_id so the consume side never has to guess which account an
     * address meant. Invalidates only THIS account's outstanding tokens, so a colleague
     * sharing the address keeps their live invite.
     */
    private function sendResetLink(Request $request, object $user, int $userId, int $ttl = 60): bool
    {
        try {
            DB::table('password_resets')
                ->where('email', $user->email)
                ->where(function ($q) use ($userId) {
                    $q->where('user_id', $userId)->orWhereNull('user_id');
                })
                ->whereNull('used_at')->update(['used_at' => now()]);

            $token = Str::random(64);
            DB::table('password_resets')->insert([
                'email' => $user->email,
                'user_id' => $userId,
                'token' => hash('sha256', $token),
                'expires_at' => now()->addMinutes($ttl),
                'requester_ip' => $request->ip(),
                'created_at' => now(),
            ]);

            $shared = DB::table('users')
                ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $user->email))])
                ->whereNull('deleted_at')
                ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES)
                ->count() > 1;

            \Illuminate\Support\Facades\Mail::to($user->email)->send(
                (new \App\Mail\PasswordResetEmail(
                    recipientName: $user->first_name ?: 'there',
                    resetUrl: 'https://app.kiddietrac.com/reset-password.html?token=' . $token
                        . '&email=' . urlencode($user->email),
                    expiresInMinutes: (string) $ttl,
                    accountLabel: $shared ? (($user->username ?: null) ?: ('account #' . $userId)) : null,
                ))->withSymfonyMessage(function ($msg) {
                    // Account recovery belongs to the person, not to a tenant.
                    \App\Support\MailScope::platform($msg);
                })
            );

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Admin reset link failed', [
                'user' => $userId, 'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function signInHint(object $user): string
    {
        $rivals = DB::table('users')
            ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $user->email))])
            ->whereNull('deleted_at')
            ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES)
            ->count();

        if ($rivals < 2) {
            return '';
        }

        $uname = trim((string) ($user->username ?? ''));

        return $uname !== ''
            ? "\n\nYou have more than one Kiddietrac account on this email address, "
                . "so sign in with your USERNAME rather than your email:\n\n"
                . "    Username: {$uname}\n"
            : "\n\nYou have more than one Kiddietrac account on this email address. "
                . "Ask your administrator which one to use - signing in by email alone "
                . "will not work.\n";
    }

    /**
     * GET /admin/users/{user}/account-profile
     *
     * THE HALF OF A PERSON'S RECORD THAT LIVED ONLY ON THEIR OWN SCREEN.
     *
     * "My profile & security" and this user record had grown into two different views of
     * one person: the first knew how they are paid and whether two-factor is on, the
     * second knew their roles, rooms and shifts, and neither could answer a question
     * belonging to the other. Anthony, 2026-09-16: migrate the profile and security into
     * user management. This is what the shared panes read when they are rendering
     * somebody OTHER than the person signed in.
     *
     * NOTHING SENSITIVE IS RETURNED, and that is the point rather than an oversight:
     *
     *  · Payout is the same masked shape the OWNER sees — "•••• 4821" — never the account
     *    number, and with no way to change it from here. An admin needs to answer "are
     *    the right details on file", which the hint answers; anything more is somebody
     *    else's bank account. (StaffPayoutMethodController::reveal exists for the one
     *    flow that genuinely needs the number, and is audited.)
     *  · Two-factor reports whether it is on. The secret is never read, here or anywhere.
     *  · The DATES come from the audit log rather than from columns, because there are no
     *    such columns — users carries two_factor_enabled and no two_factor_enabled_at,
     *    and no password_changed_at. Inventing them would mean a migration and a backfill
     *    of dates nobody recorded; reading the log reports only what actually happened,
     *    and says nothing when nothing was logged.
     */
    public function accountProfile(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (! $this->userBelongsToAgency($userId, $agencyId)) {
            return response()->json(['message' => 'User not in your agency'], 403);
        }

        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();
        if (! $user) return response()->json(['message' => 'User not found'], 404);

        // ── how they are paid, masked ──
        $payout = null;
        $row = DB::table('staff_payout_methods')->where('user_id', $userId)->first();
        if ($row) {
            $payout = [
                'method' => $row->method,
                'legal_name' => $row->legal_name,
                'hint' => $row->method === 'interac'
                    ? ($row->interac_email_hint ?: null)
                    : ($row->account_hint ?: null),
                'updated_at' => $row->updated_at,
            ];
        }

        /* ── security, from facts and from the log ──
           The newest row of each kind. `how` is worth carrying: "they chose it" and "an
           admin reset it" are the same date and a different story, and the second is the
           one that explains a lockout. */
        $pwActions = [
            'password_changed' => 'they changed it',
            'password_reset_completed' => 'they used a reset link',
            'password_set_via_invite' => 'they set it from their invite',
            'user.password_reset' => 'an administrator reset it',
        ];
        $pw = DB::table('audit_logs')
            ->whereIn('action', array_keys($pwActions))
            ->where(function ($q) use ($userId) {
                $q->where('user_id', $userId)
                  ->orWhere(function ($w) use ($userId) {
                      $w->where('entity_type', 'user')->where('entity_id', $userId);
                  });
            })
            ->orderByDesc('created_at')->first(['action', 'created_at']);

        $mfaOn = (bool) ($user->two_factor_enabled ?? false);
        $mfaSince = $mfaOn
            ? DB::table('audit_logs')->where('user_id', $userId)->where('action', 'mfa.enabled')
                ->orderByDesc('created_at')->value('created_at')
            : null;

        return response()->json([
            'user' => [
                'id' => (int) $user->id,
                'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: $user->email,
                'email' => $user->email,
                'username' => $user->username ?? null,
                'locale' => $user->locale ?? null,
                'status' => $user->status ?? null,
            ],
            'payout' => $payout,
            'security' => [
                'two_factor_enabled' => $mfaOn,
                'two_factor_since' => $mfaSince,
                'must_change_password' => (bool) ($user->must_change_password ?? false),
                'password_changed_at' => $pw->created_at ?? null,
                'password_changed_how' => $pw ? ($pwActions[$pw->action] ?? null) : null,
                /* No IP. The pane does not show one, and a field nobody renders is a
                   field that leaks the day somebody logs the response. */
                'last_login_at' => $user->last_login_at ?? null,
                'app' => \App\Support\AppInstalls::forUsers([(int) $userId])[(int) $userId] ?? null,
            ],
        ]);
    }

    /**
     * GET /admin/users/{user}/access-summary — how this person signs in and how they
     * want to be contacted, for the Manage dialog's "Sign-in & contact" tab (2026-10-06).
     * Read-only facts, each from where the app really keeps it; anything the server does
     * not hold is reported as such ("device_only" / null) rather than guessed.
     * Consent (texts, calls) is shown, never changed here: it has to come from the person.
     */
    public function accessSummary(Request $request, int $userId): JsonResponse
    {
        // A centre director: their own centre's people (manageGate, 2026-10-07); the
        // agency is then their director agency, so times read in its timezone.
        [$agencyId, $isDirector, $refusal] = $this->manageGate($request, $userId);
        if ($refusal) return $refusal;
        $u = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();
        if (! $u) return response()->json(['message' => 'User not found'], 404);
        $tz = \App\Support\AgencyTime::tz($agencyId ?: null);
        $fmt = fn ($ts) => $ts ? \App\Support\AgencyTime::fmt($ts, $tz, 'M j, Y g:i A') : null;
        $has = fn ($t) => \Illuminate\Support\Facades\Schema::hasTable($t);

        // Passkeys
        $pk = $has('user_passkeys') ? DB::table('user_passkeys')->where('user_id', $userId)->orderByDesc('last_used_at')->get(['label', 'is_synced', 'last_used_at', 'created_at']) : collect();
        // Biometric (server records an enrolment when the device reports one)
        $bio = $has('biometric_enrolments') ? DB::table('biometric_enrolments')->where('user_id', $userId)->whereNull('revoked_at')->orderByDesc('enrolled_at')->get(['device', 'enrolled_at']) : collect();
        // Two-factor
        $mfaOn = (bool) ($u->two_factor_enabled ?? false);
        $mfaSince = $mfaOn ? DB::table('audit_logs')->where('user_id', $userId)->where('action', 'mfa.enabled')->orderByDesc('created_at')->value('created_at') : null;
        // Kiosk check-in PIN (guardians)
        $kiosk = null;
        if (\Illuminate\Support\Facades\Schema::hasColumn('guardians', 'kiosk_pin_hash')) {
            $g = DB::table('guardians')->where('user_id', $userId)->whereNotNull('kiosk_pin_hash')->orderByDesc('kiosk_pin_set_at')->first(['kiosk_pin_set_at']);
            $isGuardian = DB::table('guardians')->where('user_id', $userId)->exists();
            $kiosk = $isGuardian ? ['set' => (bool) $g, 'set_at' => $fmt($g->kiosk_pin_set_at ?? null)] : null;
        }
        // Lockout (held by the sign-in throttle, keyed on what was typed)
        $lockMins = 0;
        foreach (array_filter([$u->email, $u->username]) as $ident) {
            try { $lockMins = max($lockMins, (int) \App\Support\PasswordPolicy::lockedFor((string) $ident)); } catch (\Throwable $e) {}
        }
        // Sessions and devices
        $tok = DB::table('personal_access_tokens')->where('tokenable_id', $userId)->where('tokenable_type', 'like', '%User')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('name', 'not like', 'claude-debug%');
        $sessions = ['active' => (clone $tok)->count(), 'last_used' => $fmt((clone $tok)->max('last_used_at'))];
        $push = $has('device_tokens') ? DB::table('device_tokens')->where('user_id', $userId)->orderByDesc('last_active_at')->get(['platform', 'device_name', 'last_active_at']) : collect();

        // Contact preferences
        $recBy = $u->sms_consent_recorded_by ? DB::table('users')->where('id', $u->sms_consent_recorded_by)->value(DB::raw("TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,'')))")) : null;
        $prefs = $has('notification_prefs') ? DB::table('notification_prefs')->where('user_id', $userId)->get(['event_key', 'email', 'sms', 'voice', 'push', 'updated_at']) : collect();
        $dir = null;
        if ($has('directory_optins')) {
            $famIds = DB::table('guardians')->where('user_id', $userId)->pluck('family_id');
            if ($famIds->count()) {
                $d = DB::table('directory_optins')->whereIn('family_id', $famIds)->orderByDesc('updated_at')->first();
                $dir = $d ? ['share_email' => (bool) $d->share_email, 'share_phone' => (bool) $d->share_phone, 'share_address' => (bool) $d->share_address,
                    'share_children_names' => (bool) $d->share_children_names, 'since' => $fmt($d->opt_in_at ?? $d->updated_at)] : ['none' => true];
            }
        }
        $rsvpOut = ($has('rsvp_optouts') && $agencyId && $u->email)
            ? DB::table('rsvp_optouts')->where('agency_id', $agencyId)->where('email', strtolower(trim($u->email)))->value('created_at') : null;
        $agencyEmailOn = $agencyId ? (($s0 = json_decode((string) DB::table('agencies')->where('id', $agencyId)->value('settings'), true)) ? (($s0['notifications_enabled'] ?? true) !== false) : true) : null;

        return response()->json([
            'identity' => [
                'first_name' => $u->first_name, 'last_name' => $u->last_name, 'preferred_name' => $u->preferred_name ?? null,
                'email' => $u->email, 'username' => $u->username, 'phone' => $u->phone, 'status' => $u->status,
                'email_verified' => (bool) $u->email_verified_at, 'phone_verified' => (bool) ($u->phone_verified_at ?? null),
                'rota_exempt' => (bool) ($u->rota_exempt ?? false),
            ],
            'security' => [
                'passkeys' => ['count' => $pk->count(), 'last_used' => $fmt($pk->max('last_used_at')),
                    'items' => $pk->map(fn ($r) => ['label' => $r->label ?: 'Passkey', 'synced' => (bool) $r->is_synced, 'added' => $fmt($r->created_at), 'last_used' => $fmt($r->last_used_at)])->values()],
                'two_factor' => ['enabled' => $mfaOn, 'since' => $fmt($mfaSince), 'method' => $mfaOn ? 'Authenticator app' : null],
                'biometric' => ['count' => $bio->count(), 'last' => $fmt($bio->max('enrolled_at'))],
                'quick_unlock_pin' => 'device_only',
                'kiosk_pin' => $kiosk,
                'password_changed' => $fmt($u->password_changed_at ?? null),
                'must_change_password' => (bool) ($u->must_change_password ?? false),
                'last_login' => $fmt($u->last_login_at ?? null),
                'last_login_ip' => $isDirector ? null : ($u->last_login_ip ?? null),
                'last_seen' => $fmt($u->last_seen_at ?? null),
                'onboarded' => $fmt($u->onboarded_at ?? null),
                'status' => $u->status,
                'locked_minutes' => $lockMins,
                'sessions' => $sessions,
                'push_devices' => $push->map(fn ($r) => ['platform' => $r->platform, 'name' => $r->device_name, 'last_active' => $fmt($r->last_active_at)])->values(),
            ],
            'contact' => [
                'sms' => ['opted_in' => (int) ($u->sms_opt_in ?? 0) === 1, 'opted_in_at' => $fmt($u->sms_opt_in_at ?? null), 'opted_out_at' => $fmt($u->sms_opt_out_at ?? null),
                    'source' => $u->sms_consent_source ?? null, 'recorded_by' => $recBy ?: null, 'phone' => $u->phone],
                'voice' => ['opted_out' => (bool) ($u->voice_opt_out ?? false), 'at' => $fmt($u->voice_opt_out_at ?? null)],
                'email' => ['agency_email_on' => $agencyEmailOn, 'address' => $u->email],
                'push' => ['devices' => $push->count()],
                'notification_prefs' => $prefs->map(fn ($r) => ['event' => $r->event_key, 'email' => (bool) $r->email, 'sms' => (bool) $r->sms, 'voice' => (bool) $r->voice, 'push' => (bool) $r->push, 'updated' => $fmt($r->updated_at)])->values(),
                'directory' => $dir,
                'rsvp_unsubscribed' => $fmt($rsvpOut),
            ],
            'tz' => $tz,
        ]);
    }

    public function resetUserPassword(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (!$this->userBelongsToAgency($userId, $agencyId)) {
            return response()->json(['message' => 'User not in your agency'], 403);
        }

        $data = $request->validate([
            'send_email'           => ['nullable', 'boolean'],
            'set_status_invited'   => ['nullable', 'boolean'],
        ]);
        $sendEmail = $data['send_email'] ?? true;

        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();
        if (!$user) return response()->json(['message' => 'User not found'], 404);

        /* DON'T OVERWRITE A PASSWORD SOMEBODY HAS JUST CHOSEN (2026-09-14).

           This always minted a temporary password. On 2026-09-14 Lloydene King finally
           got in, chose her own password at 16:35:49 and signed in again at 16:41 — and
           an admin pressed Reset password at 16:46:20, which silently replaced the
           password she had just set with another random one out of an email. From her
           side the reset she had completed eleven minutes earlier had simply stopped
           working, for the third time that day.

           So: an account that is ACTIVE and has actually signed in gets a reset LINK,
           the same as resendWelcome already sends. The link proves they own the address,
           needs nothing typed twice, and leaves their current password working until
           they choose a new one — so pressing this button on a working account can no
           longer lock anybody out.

           A temporary password is still available, because sometimes it is genuinely
           what is wanted (somebody with no access to their inbox, read out over the
           phone). It now has to be asked for: force_temp_password=true. */
        $hasSignedIn = ! empty($user->last_login_at);
        $isClaimed = ! in_array((string) $user->status, ['invited', 'not_invited'], true);
        $forceTemp = $request->boolean('force_temp_password');
        $issueTemp = $forceTemp || ! ($isClaimed && $hasSignedIn);

        /* NO PASSWORD IN AN EMAIL (2026-11-27, Anthony). An account nobody has signed in to used to be given a
           temporary password by email. It now gets a one-time "Set your password" link (App\Support\SetPasswordLink:
           7 days, works once) and its password is NOT changed, so a temporary password already sent keeps working.
           force_temp_password still makes one, shown to the admin only and never emailed. */
        if ($issueTemp && ! $forceTemp) {
            $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
            $emailed = $sendEmail && $this->sendWelcomeLink($request, $user, $userId, $name, (int) $agencyId);
            $this->audit($request->user()->id, 'user.password_reset', 'user', $userId, [
                'name' => $name, 'email' => $user->email, 'channel' => 'email',
                'mode' => 'set_password_link', 'email_sent' => $emailed,
                'reason' => 'account_not_signed_in_yet',
            ]);

            return response()->json([
                'message' => $emailed
                    ? 'They have not signed in yet, so a link to set their password was emailed (works once, for ' . \App\Support\SetPasswordLink::DAYS . ' days). Nothing else changed.'
                    : 'Could not send the link. Their account is unchanged.',
                'mode' => 'set_password_link',
                'email_sent' => $emailed,
            ]);
        }

        if (! $issueTemp) {
            $emailed = $this->sendResetLink($request, $user, $userId);

            $this->audit($request->user()->id, 'user.password_reset', 'user', $userId, [
                /* WHOSE PASSWORD, by name and address (2026-10-21). Rachel's reset was here
                   all along, filed as "user #193": searching her name found nothing, while
                   the email log showed her address. The row now carries both. */
                'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
                'email' => $user->email,
                'channel' => 'email',
                'mode' => 'reset_link',
                'email_sent' => $emailed,
                'reason' => 'account_is_active_and_has_signed_in',
            ]);

            return response()->json([
                'message' => $emailed
                    ? 'Reset link sent. Their current password keeps working until they choose a new one.'
                    : 'Could not send the reset link.',
                'mode' => 'reset_link',
                'email_sent' => $emailed,
            ]);
        }

        // 12-char, mixed-case + digits — a one-time key, not a credential to keep.
        $tempPassword = Str::random(12);

        DB::transaction(function () use ($userId, $tempPassword, $data) {
            $upd = [
                'password' => Hash::make($tempPassword),
                /* A password that has travelled through an inbox in plain text is not a
                   credential. must_change_password makes it a one-time key:
                   EnsurePasswordChanged refuses every endpoint outside auth/* until they
                   choose their own. */
                'must_change_password' => true,
                'updated_at' => now(),
            ];
            if (!empty($data['set_status_invited'])) {
                $upd['status'] = 'invited';
            }
            DB::table('users')->where('id', $userId)->update($upd);
            // Revoke existing sessions so the old password really stops working — this
            // is the "boot them out" half; the flag above is the "keep them out" half.
            DB::table('personal_access_tokens')->where('tokenable_id', $userId)->delete();
        });

        // Shown to the admin to pass on; never emailed (2026-11-27).
        $emailed = false;

        $this->audit($request->user()->id, 'user.password_reset', 'user', $userId, [
            'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
            'email' => $user->email,
            'channel' => 'shown_to_admin',
            'mode' => 'temp_password',
            'forced' => $forceTemp,
            'email_sent' => $emailed,
            'sessions_revoked' => true,
        ]);

        return response()->json([
            'message'       => 'Temporary password made. Share it with them directly; nothing was emailed.',
            'mode'          => 'temp_password',
            'temp_password' => $tempPassword,
            'email_sent'    => $emailed,
        ]);
    }

    /**
     * POST /admin/users/{user}/resend-welcome
     * Re-send the welcome invite email (user record, Users list, HR "Resend invite").
     *
     * NO PASSWORD IN THE EMAIL (2026-11-27, Anthony). A never-claimed account is emailed a one-time
     * "Set your password" link (App\Support\SetPasswordLink: 7 days, works once). Its password is NOT
     * changed, so a temporary password someone already received keeps working. Body {manual:true} is
     * "Manual sign-in": the admin is shown a temporary password to read out, and nothing is emailed.
     */
    public function resendWelcome(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (!$this->userBelongsToAgency($userId, $agencyId)) {
            return response()->json(['message' => 'User not in your agency'], 403);
        }

        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();
        if (!$user) return response()->json(['message' => 'User not found'], 404);

        /* ── DO NOT RESET A WORKING PASSWORD ──────────────────────────────────
           This used to replace the password, set status back to 'invited' and
           delete every session — for ANY user, including someone signing in fine.
           An admin usually clicks this because a parent said "I can't get in", so
           the fix made the problem: her own password stopped working, her sessions
           died, and the mail gate (which keys off 'invited') then suppressed the
           password reset the email itself told her to use. Locked out by the help.
           2026-09-01, Umera Aziz: five failed sign-ins, a suppressed reset, and she
           only got in by finding the temp password in the very email that broke it.

           So the behaviour now depends on whether the account was ever claimed:

             never claimed  a temp password is exactly what "resend the welcome"
                            means; nothing is being taken away.
             already active they have a password that works. Send a reset LINK and
                            change nothing. If it really is a lockout, the link
                            fixes it; if it is not, nothing was destroyed.

           An admin who genuinely wants to force a new temp password on an active
           account can still ask for it explicitly with reset_password=true. */
        $wasClaimed = ! in_array((string) $user->status, ['invited', 'not_invited'], true);
        $forceReset = $request->boolean('reset_password');
        // Only "Manual sign-in" makes a temporary password now, and it is shown to the admin, never emailed.
        $manual = $request->boolean('manual');
        $issueTemp = $manual;
        $sendInvite = ! $manual && ($forceReset || ! $wasClaimed);

        $tempPassword = null;
        if ($issueTemp) {
            $tempPassword = Str::random(12);
            DB::transaction(function () use ($userId, $tempPassword) {
                DB::table('users')->where('id', $userId)->update([
                    'password'   => Hash::make($tempPassword),
                    'status'     => 'invited',
                    // One-time key, same as the admin reset — see EnsurePasswordChanged.
                    'must_change_password' => true,
                    'updated_at' => now(),
                ]);
                DB::table('personal_access_tokens')->where('tokenable_id', $userId)->delete();
            });
        }

        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));

        if ($issueTemp) {
            $emailed = false;   // manual sign-in: the admin passes it on; no password ever goes by email
        } elseif ($sendInvite) {
            $emailed = $this->sendWelcomeLink($request, $user, $userId, $name, (int) $agencyId);
        } else {
            /* A reset link rather than a temp password: it proves they own the
               address, needs nothing typed twice, and leaves their current password
               working until they actually choose a new one. */
            $emailed = false;
            try {
                /* Built exactly the way AuthController::forgotPassword builds it —
                   `password_resets`, a sha256 of the token, an expiry, and the
                   reset-password.html page on the PORTAL host. My first attempt
                   invented its own table, hashing and URL, which would have sent a
                   link that could never validate: a worse failure than the one
                   being fixed, because it looks like it worked. */
                /* SCOPED TO THIS ACCOUNT (2026-09-14). This cleared every outstanding
                   token on the ADDRESS and minted a replacement carrying no user_id -
                   so on a shared address it revoked a colleague's live invite, and the
                   link it sent could only be resolved back to an account by guessing
                   from the address at consume time. That guess took the lowest id and
                   set the wrong account's password. Same fix as
                   AuthController::forgotPassword(): invalidate this account's tokens
                   only, and stamp the account onto the new one. */
                DB::table('password_resets')
                    ->where('email', $user->email)
                    ->where(function ($q) use ($userId) {
                        $q->where('user_id', $userId)->orWhereNull('user_id');
                    })
                    ->whereNull('used_at')->update(['used_at' => now()]);

                $token = Str::random(64);
                $ttl = 60;
                DB::table('password_resets')->insert([
                    'email' => $user->email,
                    'user_id' => $userId,
                    'token' => hash('sha256', $token),
                    'expires_at' => now()->addMinutes($ttl),
                    'requester_ip' => $request->ip(),
                    'created_at' => now(),
                ]);

                $shared = DB::table('users')
                    ->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $user->email))])
                    ->whereNull('deleted_at')
                    ->whereNotIn('status', \App\Support\Audience::OFF_STATUSES)
                    ->count() > 1;

                \Illuminate\Support\Facades\Mail::to($user->email)->send(
                    (new \App\Mail\PasswordResetEmail(
                        recipientName: $user->first_name ?: 'there',
                        resetUrl: 'https://app.kiddietrac.com/reset-password.html?token=' . $token
                            . '&email=' . urlencode($user->email),
                        expiresInMinutes: (string) $ttl,
                        // Says which of their accounts this link opens.
                        accountLabel: $shared ? (($user->username ?: null) ?: ('account #' . $userId)) : null,
                    ))->withSymfonyMessage(function ($msg) {
                        // Account recovery belongs to the person, not to a tenant.
                        \App\Support\MailScope::platform($msg);
                    })
                );
                $emailed = true;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Resend welcome: reset link failed', [
                    'user' => $userId, 'error' => $e->getMessage(),
                ]);
            }
        }

        $mode = $issueTemp ? 'manual' : ($sendInvite ? 'set_password_link' : 'reset_link');
        $this->audit($request->user()->id, 'user.welcome_resent', 'user', $userId, [
            'email_sent' => $emailed,
            'mode' => $mode,
            'was_claimed' => $wasClaimed,
        ]);

        return response()->json([
            'message' => $issueTemp
                ? 'Temporary password made. Share it with them directly; nothing was emailed.'
                : ($sendInvite
                    ? ($emailed ? 'Welcome email sent with a link to set their password (works once, for ' . \App\Support\SetPasswordLink::DAYS . ' days).'
                                : 'The welcome email could not be sent. Nothing about their account was changed.')
                    : ($emailed ? 'This account is already in use, so a password-reset link was sent instead — their current password still works.'
                                : 'Could not send the reset link. Their current password is unchanged.')),
            'temp_password' => $tempPassword,
            'email_sent'    => $emailed,
            'mode'          => $mode,
        ]);
    }

    /**
     * The welcome email with a one-time "Set your password" link (2026-11-27). Changes nothing on the account
     * except moving a never-invited one to 'invited'; its password (and any temporary one already sent) still works.
     */
    /** A new pick-up person's first email: a one-time "Set your password" link, never a password (2026-11-27). */
    private function sendPickupWelcome(Request $request, int $userId, string $email, string $name, int $agencyId): bool
    {
        try {
            $link = \App\Support\SetPasswordLink::issue($userId, $email, $request->ip());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Pick-up welcome link failed', ['user' => $userId, 'error' => $e->getMessage()]);
            return false;
        }

        return $this->sendAccountEmail($email, $name ?: 'there',
            'Your KiddieTrac pick-up login',
            "You've been added to KiddieTrac by your childcare provider as an authorised pick-up person.\n\n"
            . "Once you are in, you can see the children you can pick up and check them in and out with One-Tap.\n\n"
            . "Your sign-in email: {$email}\n\n"
            . "Use the button below to choose your own password, then sign in with your email and that password. "
            . "The link works once and expires in " . \App\Support\SetPasswordLink::DAYS . " days; after that, use \"Forgot password\" on the sign-in page.",
            $agencyId, 'Set your password', $link);
    }

    private function sendWelcomeLink(Request $request, object $user, int $userId, string $name, ?int $agencyId): bool
    {
        try {
            $link = \App\Support\SetPasswordLink::issue($userId, (string) $user->email, $request->ip());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Welcome link failed', ['user' => $userId, 'error' => $e->getMessage()]);
            return false;
        }
        if ((string) $user->status === 'not_invited') {
            DB::table('users')->where('id', $userId)->update(['status' => 'invited', 'updated_at' => now()]);
        }

        return $this->sendAccountEmail(
            (string) $user->email,
            $name,
            'Welcome to Kiddietrac',
            "Welcome to Kiddietrac!\n\n" .
            "Your account is ready. Use the button below to choose your own password, then sign in with your email and that password.\n\n" .
            "The link works once and expires in " . \App\Support\SetPasswordLink::DAYS . " days. If it has expired, use \"Forgot password\" on the sign-in page." .
            $this->signInHint($user),
            $agencyId,
            'Set your password',
            $link
        );
    }

    /**
     * POST /admin/users/{user}/reopen-onboarding
     * Clear onboarded_at so the user is presented with the wizard again on
     * next dashboard load. Used when the admin wants the user to top up
     * their profile (eg, an educator's expired First Aid date).
     * v22p3.5.
     */
    /**
     * POST /admin/users/{user}/reactivate
     * Restore a soft-deleted (deactivated) user: clear deleted_at, set status active, and
     * re-activate their role assignments for THIS agency. The reverse of destroyUser.
     */
    public function reactivateUser(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (!$this->userBelongsToAgency($userId, $agencyId)) {
            return response()->json(['message' => 'User not in your agency'], 403);
        }

        $user = DB::table('users')->where('id', $userId)->whereNotNull('deleted_at')->first();
        if (!$user) return response()->json(['message' => 'Deactivated user not found'], 404);

        $centreIds = $this->getCentreIds($agencyId);
        DB::transaction(function () use ($userId, $agencyId, $centreIds) {
            // Re-activate the assignments scoped to THIS agency only — never touch a
            // separate agency's assignment for the same person.
            DB::table('role_assignments')->where('user_id', $userId)
                ->where(function ($q) use ($agencyId, $centreIds) {
                    $q->where('agency_id', $agencyId);
                    if (!empty($centreIds)) $q->orWhereIn('centre_id', $centreIds);
                })
                ->update(['active' => true]);
            DB::table('users')->where('id', $userId)->update([
                'status'     => 'active',
                'deleted_at' => null,
                'updated_at' => now(),
            ]);
        });

        $this->audit($request->user()->id, 'user.reactivated', 'user', $userId, ['email' => $user->email]);

        return response()->json(['message' => 'User reactivated', 'id' => $userId]);
    }

        public function reopenOnboarding(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (!$this->userBelongsToAgency($userId, $agencyId)) {
            return response()->json(['message' => 'User not in your agency'], 403);
        }
        // Clear the saved resume point too. The wizard remembers the step a user
        // stopped on; leaving it behind would drop them at the end of the very run
        // the admin is reopening for them to do again.
        $extras = json_decode((string) DB::table('users')->where('id', $userId)->value('profile_extras'), true);
        $keep = is_array($extras) ? $extras : null;
        if ($keep !== null) { unset($keep['onboarding_step']); }
        DB::table('users')->where('id', $userId)->update([
            'onboarded_at'   => null,
            'profile_extras' => $keep === null ? null : json_encode($keep),
            'updated_at'     => now(),
        ]);
        $this->audit($request->user()->id, 'user.onboarding_reopened', 'user', $userId);
        return response()->json(['message' => 'Onboarding reopened — the user will see the wizard on their next sign-in.']);
    }

    /**
     * POST /admin/centres/{centre}/logo
     * Upload a centre logo (jpg/png/webp/svg, max 2 MB). v22p3.4.
     */
    public function uploadCentreLogo(Request $request, int $centreId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        $centre = DB::table('centres')->where('id', $centreId)->where('agency_id', $agencyId)->whereNull('deleted_at')->first();
        if (!$centre) return response()->json(['message' => 'Centre not found'], 404);

        $request->validate([
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,svg', 'max:2048'],
        ]);

        $file = $request->file('logo');
        $ext  = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $name = (string) Str::uuid() . '.' . $ext;
        $file->storeAs('centre-logos', $name, 'public');

        $publicPath = '/storage/centre-logos/' . $name;
        DB::table('centres')->where('id', $centreId)->update([
            'logo_url'   => $publicPath,
            'updated_at' => now(),
        ]);

        $this->audit($request->user()->id, 'centre.logo_updated', 'centre', $centreId, ['path' => $publicPath]);

        return response()->json([
            'logo_url' => $publicPath,
            'message'  => 'Centre logo updated',
        ]);
    }

    /**
     * POST /admin/users/{user}/avatar
     * Upload an avatar image (jpg/png/webp, max 2 MB) and persist photo_url.
     * v22p3.2.
     */
    public function uploadAvatar(Request $request, int $userId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (!$agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (!$this->userBelongsToAgency($userId, $agencyId)) {
            return response()->json(['message' => 'User not in your agency'], 403);
        }

        $request->validate([
            'avatar' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $file = $request->file('avatar');
        if (\App\Support\AvatarCheck::looksBlank($file->getRealPath())) {
            return response()->json(['message' => \App\Support\AvatarCheck::MESSAGE, 'errors' => ['avatar' => [\App\Support\AvatarCheck::MESSAGE]]], 422);
        }
        $ext  = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $name = (string) Str::uuid() . '.' . $ext;
        $file->storeAs('avatars', $name, 'public');

        /* Make the small copy NOW, while we are already holding the file. (2026-09-21)

           MediaFileController falls back to generating it on first request, so this is
           not required for correctness — it just moves the one-off resize off the first
           person to open a roster and onto the upload that caused it. Failure is fine and
           silent: the original is still served, and the next fetch will try again. */
        try {
            \App\Support\MediaThumb::make(
                \Illuminate\Support\Facades\Storage::disk('public')->path('avatars/' . $name),
                384
            );
        } catch (\Throwable $e) {
        }

        $publicPath = '/storage/avatars/' . $name;
        DB::table('users')->where('id', $userId)->update([
            'photo_url'  => $publicPath,
            'updated_at' => now(),
        ]);

        $this->audit($request->user()->id, 'user.avatar_updated', 'user', $userId, ['path' => $publicPath]);

        return response()->json([
            'photo_url' => $publicPath,
            'message'   => 'Avatar updated',
        ]);
    }

    /**
     * Upload a child photo DURING family setup — before the child row exists —
     * and return its public URL. The add-family wizard attaches the URL to the
     * child on createFamily. Child photos are mandatory (educator safety +
     * identification); same image validation as avatars.
     */
    public function uploadChildPhoto(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) {
            return response()->json(['message' => 'No agency access'], 403);
        }
        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);
        $file = $request->file('photo');
        $ext  = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $name = (string) Str::uuid() . '.' . $ext;
        $file->storeAs('child-photos', $name, 'public');

        return response()->json(['photo_url' => '/storage/child-photos/' . $name, 'message' => 'Photo uploaded']);
    }

    /**
     * Send the warm provider welcome email (emails/provider-welcome.blade) to a
     * family's guardians. Carries X-KT-Invite so it reaches not-yet-onboarded
     * parents; normal agency suppression still applies. Best-effort per recipient.
     */
    private function sendProviderWelcomeToFamily(int $centreId, ?int $agencyId, array $guardians, array $childFirstNames): void
    {
        // The body of this lives in ProviderWelcomeMailer now, because the parent
        // invite in FamilyController sends the same email and a private method on
        // a controller cannot be shared. Kept as a thin call so the three existing
        // callers here did not have to change.
        \App\Support\ProviderWelcomeMailer::sendToFamily($centreId, $agencyId, $guardians, $childFirstNames);
    }

    /** POST /admin/families/{family}/provider-welcome — manually (re)send the provider welcome. */
    /**
     * A guardian who has never claimed their account.
     *
     * The same test resendWelcome uses, deliberately: 'invited' / 'not_invited' means
     * nobody has ever signed in with this account, so issuing a temporary password
     * takes nothing away. Any other status has a password that works, and replacing it
     * is how an admin trying to help locks somebody out
     * (see the note on resendWelcome).
     */
    private const UNCLAIMED_STATUSES = ['invited', 'not_invited'];

    /** GET /admin/families/{family}/welcome-preflight — who would get what. */
    public function welcomePreflight(Request $request, int $familyId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        $family = DB::table('families')->where('id', $familyId)->whereNull('deleted_at')->first();
        if (! $family) {
            return response()->json(['message' => 'Family not found'], 404);
        }
        $centre = DB::table('centres')->where('id', $family->centre_id)->first();
        if (! $centre || ($agencyId && (int) $centre->agency_id !== (int) $agencyId)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $rows = DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')
            ->where('g.family_id', $familyId)->whereNotNull('u.email')->where('u.email', '!=', '')
            ->whereNull('u.deleted_at')
            ->get(['u.id', 'u.email', 'u.first_name', 'u.last_name', 'u.status', 'u.last_login_at', 'u.onboarded_at']);

        return response()->json([
            'family_id'   => $familyId,
            'family_name' => $family->family_name,
            'centre_name' => $centre->name,
            'guardians'   => $rows->map(function ($r) {
                $unclaimed = in_array((string) $r->status, self::UNCLAIMED_STATUSES, true);

                return [
                    'id'    => (int) $r->id,
                    'name'  => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: $r->email,
                    'email' => $r->email,
                    'status' => $r->status,
                    'signed_in'    => ! empty($r->last_login_at),
                    'onboarded'    => ! empty($r->onboarded_at),
                    // Only these get sign-in details; the rest already have a password.
                    'needs_activation' => $unclaimed,
                    'why' => $unclaimed
                        ? 'Has never signed in — would be sent a temporary password.'
                        : 'Already has a working password; sign-in details would not be resent.',
                ];
            })->values(),
        ]);
    }

    public function resendProviderWelcome(Request $request, int $familyId): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        $family = DB::table('families')->where('id', $familyId)->whereNull('deleted_at')->first();
        if (! $family) {
            return response()->json(['message' => 'Family not found'], 404);
        }
        $centre = DB::table('centres')->where('id', $family->centre_id)->first();
        if (! $centre || ($agencyId && (int) $centre->agency_id !== (int) $agencyId)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $rows = DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')
            ->where('g.family_id', $familyId)->whereNotNull('u.email')->where('u.email', '!=', '')
            ->whereNull('u.deleted_at')
            ->get(['u.id', 'u.email', 'u.first_name', 'u.last_name', 'u.status']);
        if ($rows->isEmpty()) {
            return response()->json(['message' => 'No guardian email addresses on this family.'], 422);
        }
        $guardians = $rows->map(fn ($r) => ['email' => $r->email, 'first_name' => $r->first_name])->all();

        $childNames = DB::table('children')->where('family_id', $familyId)->whereNull('deleted_at')->pluck('first_name')->all();
        $this->sendProviderWelcomeToFamily((int) $family->centre_id, (int) $centre->agency_id, $guardians, $childNames);

        /* THE SECOND EMAIL, ON PURPOSE.

           The provider welcome introduces the provider; it does not let anyone in.
           Guardians were being welcomed, then reminded four times to "finish setting
           up", without ever having been sent a password — four real iLearn parents
           were in exactly that state. Opt-in rather than automatic, and never for an
           account that already has a working password. */
        $activated = [];
        $skipped = [];
        if ($request->boolean('send_activation')) {
            foreach ($rows as $r) {
                if (! in_array((string) $r->status, self::UNCLAIMED_STATUSES, true)) {
                    $skipped[] = $r->email;
                    continue;
                }
                if ($this->issueActivation((int) $r->id, $r->email, trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')), $agencyId)) {
                    $activated[] = $r->email;
                }
            }
        }

        $this->audit($request->user()->id, 'family.provider_welcome_resent', 'family', $familyId, [
            'guardians'  => count($guardians),
            'activation_sent_to' => $activated,
            'activation_skipped' => $skipped,
        ]);

        $msg = 'Provider welcome email sent.';
        if ($activated) {
            $msg .= ' Sign-in details sent to ' . count($activated) . ' guardian'
                . (count($activated) === 1 ? '' : 's') . '.';
        }

        return response()->json([
            'message'    => $msg,
            'recipients' => count($guardians),
            'activation_sent' => count($activated),
            'activation_skipped' => count($skipped),
        ]);
    }

    /**
     * Send one never-claimed guardian their welcome: a one-time "Set your password" link (2026-11-27; it emailed a
     * temporary password). Their password is not changed, so one they already received keeps working.
     *
     * Mirrors resendWelcome's unclaimed branch — the caller has ALREADY checked the
     * status, and this checks again rather than trusting it, because the cost of
     * getting it wrong is overwriting a working password.
     */
    private function issueActivation(int $userId, string $email, string $name, ?int $agencyId): bool
    {
        $user = DB::table('users')->where('id', $userId)->whereNull('deleted_at')->first();
        if (! $user || ! in_array((string) $user->status, self::UNCLAIMED_STATUSES, true)) {
            return false;
        }

        return $this->sendWelcomeLink(request(), (object) (['email' => $email] + (array) $user), $userId, $name, $agencyId);
    }

    /** GET /admin/email-template/provider-welcome — the agency's editable blocks. */
    public function getProviderWelcomeTemplate(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) {
            return response()->json(['message' => 'No agency access'], 403);
        }
        $ag = DB::table('agencies')->where('id', $agencyId)->first();
        $s = ($ag && $ag->settings) ? (json_decode($ag->settings, true) ?: []) : [];
        return response()->json([
            'key'        => 'provider-welcome',
            'label'      => 'Provider welcome',
            'fields'     => [
                ['k' => 'subject',      'label' => 'Subject',       'rich' => false, 'minH' => 0],
                ['k' => 'intro',        'label' => 'Introduction',  'rich' => true,  'minH' => 120],
                ['k' => 'care_message', 'label' => 'Our care',      'rich' => true,  'minH' => 160],
                ['k' => 'expect_intro', 'label' => 'What to expect intro', 'rich' => true, 'minH' => 80],
                ['k' => 'closing',      'label' => 'Closing',       'rich' => true,  'minH' => 70],
            ],
            'blocks'     => \App\Support\ProviderWelcomeTemplate::blocks($s),
            'defaults'   => \App\Support\ProviderWelcomeTemplate::defaults(),
            'merge_tags' => \App\Support\ProviderWelcomeTemplate::mergeTags(),
        ]);
    }

    /** PUT /admin/email-template/provider-welcome — save the agency's custom blocks. */
    public function saveProviderWelcomeTemplate(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) {
            return response()->json(['message' => 'No agency access'], 403);
        }
        $data = $request->validate([
            'subject'      => ['nullable', 'string', 'max:200'],
            'intro'        => ['nullable', 'string', 'max:4000'],
            'care_message' => ['nullable', 'string', 'max:6000'],
            'expect_intro' => ['nullable', 'string', 'max:2000'],
            'closing'      => ['nullable', 'string', 'max:2000'],
        ]);
        $ag = DB::table('agencies')->where('id', $agencyId)->first();
        $s = ($ag && $ag->settings) ? (json_decode($ag->settings, true) ?: []) : [];
        $clean = [];
        foreach (array_filter($data, fn ($v) => $v !== null && $v !== '') as $k => $v) {
            // Subject stays plain text; the body blocks may be rich HTML from the
            // editor — sanitise them (strip scripts / event handlers / js: urls).
            $clean[$k] = $k === 'subject' ? trim(strip_tags((string) $v)) : $this->sanitizeEmailHtml((string) $v);
        }
        $s['provider_welcome'] = $clean;
        DB::table('agencies')->where('id', $agencyId)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        $this->audit($request->user()->id, 'agency.provider_welcome_template_updated', 'agency', $agencyId, []);

        return response()->json(['message' => 'Template saved.']);
    }

    /** Strip dangerous markup from admin-authored email HTML. */
    private function sanitizeEmailHtml(string $html): string
    {
        $html = preg_replace('#<\s*(script|style|iframe|object|embed|form)[^>]*>.*?<\s*/\s*\1\s*>#is', '', $html) ?? $html;
        $html = preg_replace('#<\s*(script|style|iframe|object|embed|form)[^>]*/?>#is', '', $html) ?? $html;
        $html = preg_replace('#\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)#i', '', $html) ?? $html;
        $html = preg_replace('#(href|src)\s*=\s*(["\']?)\s*javascript:[^"\'>]*\2#i', '$1="#"', $html) ?? $html;
        return $html;
    }

    /** POST /admin/email-template/provider-welcome/preview — render the draft to HTML. */
    public function previewProviderWelcomeTemplate(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) {
            return response()->json(['message' => 'No agency access'], 403);
        }
        $ag = DB::table('agencies')->where('id', $agencyId)->first();
        $s = ($ag && $ag->settings) ? (json_decode($ag->settings, true) ?: []) : [];
        $brand = $s['branding'] ?? [];
        $abs = fn ($u) => $u ? (preg_match('#^https?://#', (string) $u) ? $u : ('https://api.kiddietrac.com' . $u)) : null;
        $centre = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->first();
        $view = [
            'agencyName'      => $s['name'] ?? ($ag->name ?? 'Your agency'),
            'agencyLogoUrl'   => $abs($brand['logo_url'] ?? null),
            'agencyPhone'     => $s['phone'] ?? null,
            'agencyEmail'     => $s['data_contact_email'] ?? ($ag->email ?? null),
            'providerName'    => $centre->name ?? 'Your provider',
            'providerPhotoUrl'=> $abs($centre->logo_url ?? null),
            'providerBio'     => ($centre->provider_bio ?? null) ?: "Hi! I'm your provider — I can't wait to care for your little one.",
            'providerPhone'   => $centre->phone ?? null,
            'providerEmail'   => $centre->email ?? null,
            'providerAddress' => trim(($centre->address_line1 ?? '') . ' ' . ($centre->city ?? '')) ?: null,
            'parentFirstName' => $request->user()->first_name ?: 'Alex',
            'childName'       => 'Ava',
            'portalUrl'       => 'https://app.kiddietrac.com',
            'primaryColor'    => $brand['primary_color'] ?? '#081C41',
            'accentColor'     => $brand['accent_color'] ?? '#2EA9AC',
            'privacyUrl'      => $s['brand_privacy_url'] ?? null,
            'termsUrl'        => $s['brand_terms_url'] ?? null,
            'agencyAddress'   => $s['brand_address'] ?? null,
            'agencyOwnerName' => $s['owner']['name'] ?? null,
            'websiteUrl'      => $s['brand_website_url'] ?? ($s['website'] ?? null),
        ];
        if ($request->filled('blocks') && is_array($request->input('blocks'))) {
            $blocks = [];
            foreach ($request->input('blocks') as $k => $v) {
                $blocks[$k] = $k === 'subject' ? strip_tags((string) $v) : $this->sanitizeEmailHtml((string) $v);
            }
            $s['provider_welcome'] = $blocks;
        }
        $view = \App\Support\ProviderWelcomeTemplate::viewData($view, $s);
        return response()->json(['html' => view('emails.provider-welcome', $view)->render()]);
    }

    /** POST /admin/email-template/provider-welcome/test — send a live preview to the caller. */
    public function testProviderWelcomeTemplate(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) {
            return response()->json(['message' => 'No agency access'], 403);
        }
        $to = strtolower(trim((string) $request->input('to')));
        if ($to === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'Enter the email address to send the test to.'], 422);
        }
        $before = (int) DB::table('email_logs')->max('id');
        /* Send the REAL email to one address rather than rebuilding the view here.

           This endpoint used to assemble its own copy of the template data, and the
           copy drifted: it still read settings.data_contact_email and agencies.email
           for the contact block (neither exists, so the block came out empty) and
           still took the provider photo from centres.logo_url, which is empty for
           every home provider. So the preview showed something no parent ever
           received — the exact opposite of what a test send is for. It now runs the
           same code path as a live send, addressed to the tester, with no BCC. */
        $centre = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->first();
        if (! $centre) {
            return response()->json(['message' => 'This agency has no centre to preview with.'], 422);
        }

        // Unsaved blocks from the editor, so the test reflects the screen.
        $drafts = ($request->filled('blocks') && is_array($request->input('blocks')))
            ? array_map(fn ($v) => (string) $v, $request->input('blocks'))
            : [];

        $sent = \App\Support\ProviderWelcomeMailer::sendToFamily(
            (int) $centre->id,
            (int) $agencyId,
            [['email' => $to, 'first_name' => $request->user()->first_name ?: 'there']],
            ['Ava'],
            $to,
            $drafts
        );

        $o = $sent ? $this->mailOutcome($before, $to) : ['status' => 'failed', 'reason' => 'The send did not complete — see the mail log for the reason.'];
        $this->audit($request->user()->id, 'agency.email_template_test', 'agency', (int) $agencyId,
            ['template' => 'provider-welcome', 'to' => $to, 'status' => $o['status'], 'used_draft' => ! empty($drafts)]);
        return $this->testReply($o, $to);
    }

    // ── Generic multi-template editor (#77) ─────────────────────────────
    // Covers the templates in App\Support\EmailTemplates (parent-daily-summary,
    // onboarding-welcome, invite, announcement). provider-welcome keeps its own
    // endpoints above; the picker lists it too but routes it there.

    /** GET /admin/email-templates — the picker list (provider-welcome + registry). */
    public function emailTemplateList(Request $request): JsonResponse
    {
        if (! $this->getAgencyId($request)) return response()->json(['message' => 'No agency access'], 403);
        return response()->json(['templates' => \App\Support\EmailTemplates::list((int) $this->getAgencyId($request)),
            'groups' => \App\Support\EmailTemplates::GROUPS]);
    }

    /** GET /admin/email-template/{key} — a registry template's editable blocks + fields. */
    public function getEmailTemplate(Request $request, string $key): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (! \App\Support\EmailTemplates::exists($key)) return response()->json(['message' => 'Unknown template'], 404);
        $def = \App\Support\EmailTemplates::registry()[$key];
        return response()->json([
            'key'        => $key,
            'label'      => $def['label'],
            'fields'     => $def['fields'],
            'blocks'     => \App\Support\EmailTemplates::blocks((int) $agencyId, $key),
            'defaults'   => $def['defaults'],
            'merge_tags' => $def['merge_tags'],
        ]);
    }

    /** PUT /admin/email-template/{key} — save a registry template's custom blocks. */
    public function saveEmailTemplate(Request $request, string $key): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (! \App\Support\EmailTemplates::exists($key)) return response()->json(['message' => 'Unknown template'], 404);
        $def = \App\Support\EmailTemplates::registry()[$key];
        $in = (array) $request->input('blocks', []);
        $clean = [];
        foreach ($def['fields'] as $f) {
            $v = $in[$f['k']] ?? null;
            if ($v === null || trim((string) $v) === '') continue;
            $v = mb_substr((string) $v, 0, 8000);
            // Rich blocks may carry editor HTML → sanitise; plain fields → strip tags.
            $clean[$f['k']] = ! empty($f['rich']) ? $this->sanitizeEmailHtml($v) : trim(strip_tags($v));
        }
        $ag = DB::table('agencies')->where('id', $agencyId)->first();
        $s = ($ag && $ag->settings) ? (json_decode($ag->settings, true) ?: []) : [];
        if (! isset($s['email_templates']) || ! is_array($s['email_templates'])) $s['email_templates'] = [];
        $s['email_templates'][$key] = $clean;
        DB::table('agencies')->where('id', $agencyId)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        $this->audit($request->user()->id, 'agency.email_template_updated', 'agency', (int) $agencyId, ['template' => $key]);
        return response()->json(['message' => 'Template saved.']);
    }

    /** POST /admin/email-template/{key}/preview — render draft blocks to HTML. */
    public function previewEmailTemplate(Request $request, string $key): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (! \App\Support\EmailTemplates::exists($key)) return response()->json(['message' => 'Unknown template'], 404);
        $blocks = $this->draftOrStoredBlocks($request, (int) $agencyId, $key);
        $sample = \App\Support\EmailTemplates::sample((int) $agencyId, $request->user()->first_name);
        /* The whole envelope, not just the body: the subject it goes out with, who it
           comes from (the agency's own mailer), and which {{tags}} the words use — with
           any the template does not know flagged, since those would be sent as-is. */
        $mailer = \App\Services\AgencyMailer::forAgency((int) $agencyId);
        return response()->json([
            'html'    => \App\Support\EmailTemplates::render((int) $agencyId, $key, $blocks, $sample),
            'subject' => \App\Support\EmailTemplates::subjectFor((int) $agencyId, $key, $blocks, $sample),
            'from'    => ['name' => $mailer->fromName(), 'address' => $mailer->fromAddress()],
            'tags'    => \App\Support\EmailTemplates::tagsIn($key, $blocks),
        ]);
    }

    /* What the mail layer did with a message just handed to it, read from email_logs
       (the same rows the MessageSent logger, the suppression listener and the failure-
       auditing transport write). "Sent" means the mail layer accepted it — never just
       "we called send". */
    private function mailOutcome(int $beforeLogId, string $to): array
    {
        $row = DB::table('email_logs')->where('id', '>', $beforeLogId)
            ->where('to_email', 'like', '%' . str_replace(['%', '_'], ['\%', '\_'], strtolower($to)) . '%')
            ->orderByDesc('id')->first(['id', 'status', 'error']);
        if (! $row) {
            return ['status' => 'unknown', 'reason' => 'The mail layer recorded nothing for this message, so it cannot be confirmed as sent.'];
        }
        $status = in_array($row->status, ['sent', 'suppressed', 'failed'], true) ? $row->status : 'failed';
        $reason = $status === 'sent' ? null : (string) ($row->error ?: ($status === 'suppressed'
            ? 'Held back by this agency’s email settings.' : 'Delivery failed.'));
        return ['status' => $status, 'reason' => $reason === null ? null : mb_substr($reason, 0, 300), 'log_id' => (int) $row->id];
    }

    private function testReply(array $o, string $to): JsonResponse
    {
        $msg = $o['status'] === 'sent' ? 'Test sent to ' . $to
            : ($o['status'] === 'suppressed' ? 'Not sent to ' . $to . ' — ' . $o['reason']
            : 'Not sent to ' . $to . ' — ' . $o['reason']);
        return response()->json(['sent' => $o['status'] === 'sent', 'status' => $o['status'], 'reason' => $o['reason'], 'message' => $msg],
            $o['status'] === 'failed' ? 502 : 200);
    }

    /** POST /admin/email-template/{key}/test — send the rendered draft to the admin. */
    public function testEmailTemplate(Request $request, string $key): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        if (! \App\Support\EmailTemplates::exists($key)) return response()->json(['message' => 'Unknown template'], 404);
        /* THE ADDRESS IS REQUIRED. It used to fall back to the admin's own email, which is
           a recipient nobody chose; a test goes exactly where the person typed. */
        $to = strtolower(trim((string) $request->input('to')));
        if ($to === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['message' => 'Enter the email address to send the test to.'], 422);
        }
        $blocks = $this->draftOrStoredBlocks($request, (int) $agencyId, $key);
        $sample = \App\Support\EmailTemplates::sample((int) $agencyId, $request->user()->first_name);
        $html = \App\Support\EmailTemplates::render((int) $agencyId, $key, $blocks, $sample);
        $subject = '[Test] ' . \App\Support\EmailTemplates::subjectFor((int) $agencyId, $key, $blocks, $sample);
        $before = (int) DB::table('email_logs')->max('id');
        /* Through the agency's own mailer — the same From and transport as the real email —
           and WITHOUT the suppression bypass this used to add: an agency whose email is
           switched off gets an honest "held back", not a message to an outside address. */
        try {
            \App\Services\AgencyMailer::forAgency((int) $agencyId)->html($html, function ($m) use ($to, $subject, $agencyId) {
                $m->to($to)->subject($subject);
                \App\Support\MailScope::agency($m, (int) $agencyId);
            });
            $o = $this->mailOutcome($before, $to);
        } catch (\Throwable $e) {
            $o = ['status' => 'failed', 'reason' => mb_substr($e->getMessage(), 0, 300)];
        }
        $this->audit($request->user()->id, 'agency.email_template_test', 'agency', (int) $agencyId,
            ['template' => $key, 'to' => $to, 'status' => $o['status'], 'used_draft' => $request->filled('blocks')]);
        return $this->testReply($o, $to);
    }

    /**
     * Notify an agency's admins + directors that a user was added / invited, so it
     * shows in the portal (top-bar bell + notifications inbox). Skips the actor.
     * Directors are resolved via their centre → agency; admins via agency_id direct.
     */
    private function notifyStaffOfNewUser(int $agencyId, string $name, string $role, bool $inviteSent, int $byUserId): void
    {
        $centreIds = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->pluck('id')->all();
        $recipients = DB::table('role_assignments')
            ->where('active', true)
            ->whereIn('role', ['agency_admin', 'centre_director'])
            ->where(function ($q) use ($agencyId, $centreIds) {
                $q->where('agency_id', $agencyId)->orWhereIn('centre_id', $centreIds ?: [0]);
            })
            ->pluck('user_id')->unique()->filter()->all();

        $roleLabel = [
            'agency_admin' => 'agency admin', 'centre_director' => 'director', 'educator' => 'educator',
            'home_visitor' => 'home visitor', 'guardian' => 'parent', 'sales_rep' => 'sales rep',
            'auditor' => 'auditor', 'platform_admin' => 'platform admin',
        ][$role] ?? str_replace('_', ' ', $role);

        $who = $name !== '' ? $name : 'A new user';
        $an = preg_match('/^[aeiou]/i', $roleLabel) ? 'an' : 'a';
        $title = $inviteSent ? '📨 Invitation sent' : '👤 New user added';
        $body = $inviteSent
            ? "{$who} was invited as {$an} {$roleLabel} — a set-password email has been sent."
            : "{$who} was added as {$an} {$roleLabel}.";
        $now = now();

        foreach ($recipients as $uid) {
            if ((int) $uid === $byUserId) continue;   // don't notify the person who did it
            \App\Support\Notify::write([
                'user_id'    => (int) $uid,
                'type'       => 'user_invited',
                'title'      => $title,
                'body'       => mb_substr($body, 0, 500),
                'data'       => json_encode(['role' => $role, 'invite_sent' => $inviteSent, 'link' => '#admin-users']),
                'created_at' => $now,
            ]);
        }
    }

    /**
     * GET /admin/duplicate-users — agency-scoped report of likely duplicate people:
     * accounts sharing one email, or the same full name across different emails.
     * Read-only, so admins can spot messes like one person holding several logins.
     */
    public function duplicateUsers(Request $request): JsonResponse
    {
        $isPlatform = DB::table('role_assignments')->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();
        $allMode = $isPlatform && strtolower(trim((string) $request->header('X-Active-Agency-Id'))) === 'all';
        $agencyId = $allMode ? null : $this->getAgencyId($request);
        if (! $allMode && ! $agencyId) return response()->json(['message' => 'No agency access'], 403);
        $centreIds = $allMode ? [] : $this->getCentreIds($agencyId);

        $userIds = DB::table('role_assignments')->where('active', true)
            ->when(! $allMode, function ($q) use ($agencyId, $centreIds) {
                $q->where(function ($qq) use ($agencyId, $centreIds) {
                    $qq->where('agency_id', $agencyId);
                    if (! empty($centreIds)) $qq->orWhereIn('centre_id', $centreIds);
                });
            })->pluck('user_id')->unique();
        if ($allMode) {
            $gids = DB::table('guardians')->whereNotNull('user_id')->pluck('user_id');
        } else {
            $gids = DB::table('guardians')->join('families', 'families.id', '=', 'guardians.family_id')
                ->where(fn ($w) => $w->whereIn('families.centre_id', $centreIds ?: [0])->orWhereIn('families.id', $this->heldFamilyIds($agencyId)))->pluck('guardians.user_id');   // or held on the agency waitlist (provider closed, 2026-11-24)
        }
        $ids = $userIds->merge($gids)->unique()->values();
        if ($ids->isEmpty()) return response()->json(['groups' => [], 'count' => 0]);

        $users = DB::table('users')->whereIn('id', $ids)->whereNull('deleted_at')
            ->get(['id', 'email', 'username', 'first_name', 'last_name', 'photo_url', 'last_login_at']);
        $rolesByUser = DB::table('role_assignments')->whereIn('user_id', $users->pluck('id'))
            ->where('active', true)->get()->groupBy('user_id');
        $fmt = function ($u) use ($rolesByUser) {
            return [
                'id' => $u->id,
                'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                'email' => $u->email,
                'username' => $u->username,
                'photo_url' => $u->photo_url,
                'last_login_at' => $u->last_login_at,
                'roles' => ($rolesByUser[$u->id] ?? collect())->pluck('role')->unique()->values()->all(),
            ];
        };

        $groups = [];
        foreach ($users->filter(fn ($u) => filled($u->email))
            ->groupBy(fn ($u) => mb_strtolower(trim((string) $u->email))) as $email => $grp) {
            if ($grp->count() < 2) continue;
            $groups[] = ['type' => 'email', 'key' => $email, 'members' => $grp->map($fmt)->values()->all()];
        }
        foreach ($users->filter(fn ($u) => filled(trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''))))
            ->groupBy(fn ($u) => mb_strtolower(trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')))) as $nm => $grp) {
            if ($grp->count() < 2) continue;
            $distinctEmails = $grp->map(fn ($u) => mb_strtolower(trim((string) $u->email)))->unique();
            if ($distinctEmails->count() < 2) continue; // pure email-dupes already listed above
            $first = $grp->first();
            $groups[] = ['type' => 'name', 'key' => trim(($first->first_name ?? '') . ' ' . ($first->last_name ?? '')), 'members' => $grp->map($fmt)->values()->all()];
        }
        return response()->json(['groups' => $groups, 'count' => count($groups)]);
    }

    /**
     * GET /admin/duplicate-check?type=user|child|family&name=&email= — likely-existing
     * records so the entry UI can warn before creating a duplicate. Agency-scoped.
     */
    public function duplicateCheck(Request $request): JsonResponse
    {
        $agencyId = $this->getAgencyId($request);
        if (! $agencyId) return response()->json(['matches' => []]);
        $type  = (string) $request->query('type', 'user');
        $name  = trim((string) $request->query('name', ''));
        $email = trim((string) $request->query('email', ''));
        $centreIds = DB::table('centres')->where('agency_id', $agencyId)->pluck('id')->all();
        $matches = [];

        if ($type === 'user') {
            /* THIS AGENCY ONLY. The query below used to run across the whole users
               table, so typing an email here reported whether that address exists at
               another agency and handed back the person's name — one tenant reading
               another tenant's people from an entry form.
               Same scope duplicateUsers() uses: staff assigned to this agency or its
               centres, plus guardians of families at those centres. */
            $scopedIds = DB::table('role_assignments')->where('active', true)
                ->where(function ($qq) use ($agencyId, $centreIds) {
                    $qq->where('agency_id', $agencyId);
                    if (! empty($centreIds)) { $qq->orWhereIn('centre_id', $centreIds); }
                })->pluck('user_id')
                ->merge(
                    DB::table('guardians')->join('families', 'families.id', '=', 'guardians.family_id')
                        ->where(fn ($w) => $w->whereIn('families.centre_id', $centreIds ?: [0])->orWhereIn('families.id', $this->heldFamilyIds($agencyId)))   // or held on the agency waitlist (provider closed, 2026-11-24)
                        ->whereNotNull('guardians.user_id')
                        ->pluck('guardians.user_id')
                )->unique()->values();

            // Fail closed: no scope means no matches, never "everybody".
            if ($scopedIds->isEmpty()) {
                return response()->json(['matches' => []]);
            }

            // DUP-DEACT: include deactivated accounts so re-inviting a deactivated
            // person prompts a reactivate instead of creating a duplicate.
            $q = DB::table('users')->whereIn('id', $scopedIds);
            if ($email !== '') $q->whereRaw('LOWER(email) = ?', [mb_strtolower($email)]);
            elseif (mb_strlen($name) >= 3) $q->whereRaw("LOWER(CONCAT(first_name,' ',last_name)) LIKE ?", ['%' . mb_strtolower($name) . '%']);
            else return response()->json(['matches' => []]);
            foreach ($q->limit(6)->get(['id', 'first_name', 'last_name', 'email', 'deleted_at']) as $u) {
                $matches[] = ['id' => (int) $u->id, 'label' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: 'User', 'detail' => $u->email, 'deactivated' => ! empty($u->deleted_at)];
            }
        } elseif ($type === 'child' && mb_strlen($name) >= 3) {
            foreach (DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')
                ->where(fn ($w) => $w->whereIn('f.centre_id', $centreIds ?: [0])->orWhereIn('f.id', $this->heldFamilyIds($agencyId)))->whereNull('c.deleted_at')   // or held on the agency waitlist (provider closed, 2026-11-24)
                ->whereRaw("LOWER(CONCAT(c.first_name,' ',COALESCE(c.last_name,''))) LIKE ?", ['%' . mb_strtolower($name) . '%'])
                ->limit(6)->get(['c.id', 'c.first_name', 'c.last_name', 'f.family_name']) as $c) {
                $matches[] = ['id' => (int) $c->id, 'label' => trim(($c->first_name ?? '') . ' ' . ($c->last_name ?? '')) ?: 'Child', 'detail' => 'Family: ' . ($c->family_name ?: '—')];
            }
        } elseif ($type === 'family' && (mb_strlen($name) >= 3 || $email !== '')) {
            /* DUP-DEENROLLED: include families that have been de-enrolled, and match on
               EMAIL as well as name.

               Both were missing, and both had to be missing for the bug to happen: the old
               query filtered `whereNull('deleted_at')`, so a de-enrolled family was
               invisible to the check meant to catch exactly this, and it only ever compared
               names. Two iLearn families were re-created from scratch days (in one case
               hours) after being de-enrolled, splitting each child's history across two
               records. (2026-08-30)

               Same reasoning the user branch already applies to deactivated accounts:
               better to offer a reactivate than to let someone build a second record. */
            $q = DB::table('families')->whereIn('centre_id', $centreIds ?: [0]);
            if ($email !== '') {
                $q->whereRaw('LOWER(primary_email) = ?', [mb_strtolower($email)]);
            } else {
                $q->whereRaw('LOWER(family_name) LIKE ?', ['%' . mb_strtolower($name) . '%']);
            }
            foreach ($q->orderByRaw('deleted_at IS NULL DESC')->limit(6)
                ->get(['id', 'family_name', 'primary_email', 'deleted_at', 'departure_date']) as $f) {
                $gone = ! empty($f->deleted_at);
                $matches[] = [
                    'id' => (int) $f->id,
                    'label' => $f->family_name ?: 'Family',
                    // Say plainly that it left, and when — that is what tells the admin to
                    // reactivate the record rather than start a new one.
                    'detail' => $gone
                        ? ('De-enrolled' . ($f->departure_date ? ' — last day ' . substr((string) $f->departure_date, 0, 10) : '')
                           . ($f->primary_email ? ' · ' . $f->primary_email : ''))
                        : ('Existing family' . ($f->primary_email ? ' · ' . $f->primary_email : '')),
                    // Same key the user branch returns, so any UI handling already applies.
                    'deactivated' => $gone,
                ];
            }
        }
        return response()->json(['matches' => $matches]);
    }

    /** Use unsaved draft blocks from the request when present, else the stored ones. */
    private function draftOrStoredBlocks(Request $request, int $agencyId, string $key): array
    {
        $stored = \App\Support\EmailTemplates::blocks($agencyId, $key);
        if ($request->filled('blocks') && is_array($request->input('blocks'))) {
            foreach ((array) $request->input('blocks') as $k => $v) {
                if ($v !== null && trim((string) $v) !== '') $stored[$k] = (string) $v;
            }
        }
        return $stored;
    }

    /**
     * Send a transactional account email via the branded layout
     * (app/Mail/AccountNotice + emails/account-notice.blade.php). Returns
     * true on dispatch, false if the mailer threw. Errors are logged.
     *
     * v22p3.3: was Mail::raw() — now uses the branded HTML layout with
     * logo, primary colour, and footer (privacy + terms + contact).
     */
    private function sendAccountEmail(string $to, string $name, string $subject, string $body, ?int $agencyId = null,
        ?string $ctaLabel = null, ?string $ctaUrl = null): bool
    {
        /* Onboarding emails carry the Google Play card (2026-10-28): every caller here is a welcome, an invitation or a
           pick-up login except the password reset, which is told apart by its subject. */
        $showApp = ! preg_match('/password has been reset|reset your password/i', $subject);
        try {
            /* QUEUED, so the request context is gone by the time this sends — the
               sending agency travels on the mailable itself, as a scalar. A
               withSymfonyMessage() closure cannot be serialized onto a queue. */
            $mailable = new \App\Mail\AccountNotice(
                recipientName: $name ?: 'there',
                subjectLine:   $subject,
                bodyText:      $body,
                ctaLabel:      $ctaLabel ?: 'Sign in to Kiddietrac',
                ctaUrl:        $ctaUrl ?: config('app.url', 'https://app.kiddietrac.com'),
                agencyId:      $agencyId,
                showApp:       $showApp,
            );
            $mailable->onQueue('mail');
            Mail::to($to, $name ?: null)->queue($mailable); // background — returns immediately
            return true;
        } catch (\Throwable $e) {
            Log::warning('sendAccountEmail failed', [
                'to' => $to, 'subject' => $subject, 'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    // ── Per-user files / documents (v23, 2026-07-20) ─────────────────────
    // Files filed against a user's record live in the polymorphic `documents`
    // table (scope_type='user'). The signed NDA is auto-filed there by
    // AgreementController (category='agreement'), so it shows up here without
    // any extra work; admins can also attach their own files (contracts,
    // certificates, ID, etc.).

    /** Can the caller manage this user's record? Platform admins: any user; others: same-agency only. */
    private function canManageUser(Request $request, int $userId): bool
    {
        $isPlatform = DB::table('role_assignments')->where('user_id', $request->user()->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();
        if ($isPlatform) return true;
        $agencyId = $this->getAgencyId($request);
        return $agencyId && $this->userBelongsToAgency($userId, $agencyId);
    }

    /** List every document filed against a user's record. */
    public function userDocuments(Request $request, int $userId): JsonResponse
    {
        if (!$this->canManageUser($request, $userId)) return response()->json(['message' => 'No access to this user'], 403);

        $docs = DB::table('documents')
            ->where('scope_type', 'user')->where('scope_id', $userId)
            ->orderByDesc('created_at')
            ->get(['id', 'title', 'category', 'file_url', 'file_type', 'file_size', 'signed_at', 'signature_url', 'expires_at', 'created_at', 'notes']);

        return response()->json(['documents' => $docs]);
    }

    /** Attach a file to a user's record. */
    public function uploadUserDocument(Request $request, int $userId): JsonResponse
    {
        if (!$this->canManageUser($request, $userId)) return response()->json(['message' => 'No access to this user'], 403);

        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx', 'max:10240'],
            'title' => ['nullable', 'string', 'max:200'],
            'category' => ['nullable', 'string', 'max:60'],
        ]);

        $file = $request->file('file');
        $ext  = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $name = (string) Str::uuid() . '.' . $ext;
        // Public disk so the file lands under the /storage symlink (Laravel 11).
        $file->storeAs('user-documents/' . $userId, $name, 'public');
        $publicPath = '/storage/user-documents/' . $userId . '/' . $name;

        $title = trim((string) ($data['title'] ?? '')) ?: ($file->getClientOriginalName() ?: 'Document');
        $id = DB::table('documents')->insertGetId([
            'scope_type'     => 'user',
            'scope_id'       => $userId,
            'category'       => $data['category'] ?? 'file',
            'title'          => mb_substr($title, 0, 200),
            'file_url'       => $publicPath,
            'file_type'      => $file->getClientMimeType() ?: 'application/octet-stream',
            'file_size'      => $file->getSize(),
            'uploaded_by_id' => $request->user()->id,
            'created_at'     => now(),
        ]);

        $this->audit($request->user()->id, 'user.document_uploaded', 'user', $userId, ['document_id' => $id, 'title' => $title]);

        return response()->json(['id' => $id, 'file_url' => $publicPath, 'message' => 'File attached']);
    }

    /** Remove an attached file. Signed agreements (the NDA) are a legal record and can't be deleted. */
    public function deleteUserDocument(Request $request, int $userId, int $docId): JsonResponse
    {
        if (!$this->canManageUser($request, $userId)) return response()->json(['message' => 'No access to this user'], 403);

        $doc = DB::table('documents')->where('id', $docId)
            ->where('scope_type', 'user')->where('scope_id', $userId)->first();
        if (!$doc) return response()->json(['message' => 'Not found'], 404);
        if (($doc->category ?? '') === 'agreement') {
            return response()->json(['message' => 'Signed agreements are a legal record and cannot be deleted.'], 422);
        }

        try {
            $rel = ltrim(str_replace('/storage/', '', (string) $doc->file_url), '/');
            if ($rel !== '') \Illuminate\Support\Facades\Storage::disk('public')->delete($rel);
        } catch (\Throwable $e) {
            // File may already be gone; the DB row is what matters.
        }
        DB::table('documents')->where('id', $docId)->delete();

        $this->audit($request->user()->id, 'user.document_deleted', 'user', $userId, ['document_id' => $docId]);

        return response()->json(['message' => 'File removed']);
    }

    /** Stream a user's document through the API (so the mobile WebView can open it). */
    public function downloadUserDocument(Request $request, int $userId, int $docId)
    {
        if (!$this->canManageUser($request, $userId)) return response()->json(['message' => 'No access to this user'], 403);

        $doc = DB::table('documents')->where('id', $docId)
            ->where('scope_type', 'user')->where('scope_id', $userId)->first();
        if (!$doc) abort(404);
        $rel = ltrim(str_replace('/storage/', '', (string) $doc->file_url), '/');
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if ($rel === '' || !$disk->exists($rel)) abort(404);
        return response()->file($disk->path($rel));
    }
}
