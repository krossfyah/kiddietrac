<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Centre;
use App\Models\Child;
use App\Models\Family;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Generic agency-integration API (v1).
 *
 * Lets an external agency platform (first consumer: iLearn) feed its
 * centres / families / children into KiddieTrac under ITS OWN agency, with
 * idempotent upserts keyed by the caller's own `external_id`. Every request is
 * scoped to the authenticated agency_admin's agency, so one agency can never
 * read or write another's data. Reusable by any agency: obtain an agency_admin
 * API token, then POST here.
 *
 * Auth: Bearer <Sanctum token>, role agency_admin (or platform_admin).
 * Agency: the token's active agency, or override with X-Active-Agency-Id.
 * Source: set X-Integration-Source (e.g. "ilearn") so each external system's
 *         records are namespaced and never collide.
 */
class IntegrationController extends Controller
{
    /**
     * GET /integration/audit — what do you actually hold for me?
     *
     * A push integration can only ever report that it SENT something. Whether it
     * arrived, and whether it is still there, are different questions, and until now
     * nothing could ask them. That gap was not theoretical: 19 parent invoices for two
     * active families sat missing here for three weeks (2026-08-31). The observer that
     * pushes them had missed them once, and the only scheduled reconcile used a rolling
     * one-week window — so by the time anybody could have noticed, the window had moved
     * past and nothing would ever pick them up again. Silent, permanent, and invisible
     * from both ends.
     *
     * So this returns the ids, not just the counts. Counts tell you THAT something is
     * wrong; ids tell you WHICH, which is the difference between an alarm and a fix.
     * Agency-scoped and namespaced by source like everything else here.
     */
    public function audit(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);
        $source = $this->source($request);

        $centreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $famRows = Family::withTrashed()->whereIn('centre_id', $centreIds)
            ->where('external_source', $source)->whereNotNull('external_id')
            ->get(['id', 'external_id', 'deleted_at']);

        // Every family of ours, including de-enrolled ones — the caller needs to tell
        // "you never sent it" apart from "we removed it", which are opposite problems.
        $active = $famRows->whereNull('deleted_at');
        $gone = $famRows->whereNotNull('deleted_at');

        return response()->json([
            'ok' => true,
            'agency_id' => $agencyId,
            'source' => $source,
            'at' => now()->toIso8601String(),
            'families' => [
                'active' => $active->count(),
                'de_enrolled' => $gone->count(),
                'active_external_ids' => $active->pluck('external_id')->values(),
                'de_enrolled_external_ids' => $gone->pluck('external_id')->values(),
            ],
            /* Scoped on agency_id + external_source, which both mirrors carry, rather
               than through family_id. A family join would quietly drop every invoice
               belonging to a family the caller has since de-enrolled -- and "my invoice
               vanished" is precisely the alarm this endpoint exists to raise. */
            'invoices' => [
                'count' => DB::table('external_invoices')->where('agency_id', $agencyId)
                    ->where('external_source', $source)->count(),
                'external_ids' => DB::table('external_invoices')->where('agency_id', $agencyId)
                    ->where('external_source', $source)->pluck('external_id')->values(),
                /* What each one SAYS, not only that it is here (2026-11-02): a paid-in-the-partner invoice still open
                   here is the fault the id list cannot see. */
                'states' => DB::table('external_invoices as x')->leftJoin('invoices as n', 'n.id', '=', 'x.applied_to_invoice_id')
                    ->where('x.agency_id', $agencyId)->where('x.external_source', $source)
                    ->get(['x.external_id', 'x.status', 'x.total', 'x.amount_paid', 'x.balance_due', 'n.invoice_number as applied_to'])
                    ->keyBy('external_id'),
            ],
            /* Partner payments mirrored onto our own invoices, and the state of every open invoice of ours in a
               family the partner bills too - so the partner can name a payment that never landed. */
            'native' => \Illuminate\Support\Facades\Schema::hasColumn('payments', 'external_ref') ? [
                'mirrored' => DB::table('payments as p')->join('invoices as i', 'i.id', '=', 'p.invoice_id')
                    ->join('centres as c', 'c.id', '=', 'i.centre_id')->where('c.agency_id', $agencyId)
                    ->where('p.external_source', $source)
                    ->get(['p.external_id', 'p.external_ref', 'p.amount', 'i.invoice_number', 'i.status', 'i.balance_due']),
                'open' => DB::table('invoices as i')->join('centres as c', 'c.id', '=', 'i.centre_id')
                    ->join('families as f', 'f.id', '=', 'i.family_id')->where('c.agency_id', $agencyId)
                    ->whereNotIn('i.status', ['paid', 'void', 'draft', 'cancelled'])->where('i.balance_due', '>', 0)
                    ->get(['i.invoice_number', 'i.status', 'i.total', 'i.balance_due', 'i.due_at', 'i.family_id',
                        'f.family_name', 'f.external_id as family_external_id']),
            ] : null,
            'payroll' => [
                'count' => DB::table('payroll_documents')->where('agency_id', $agencyId)
                    ->where('external_source', $source)->whereNotNull('external_id')->count(),
                'external_ids' => DB::table('payroll_documents')->where('agency_id', $agencyId)
                    ->where('external_source', $source)->whereNotNull('external_id')
                    ->pluck('external_id')->values(),
            ],
        ]);
    }

    /**
     * GET /integration/families/open-invoices?family_external_id= — ONE family's open invoices of ours (2026-11-03).
     *
     * So the partner's payment approval can ask "which KiddieTrac invoice does this e-Transfer pay?" at the moment a
     * person knows the answer, instead of hoping the parent typed the number (Kicks-Ward, Oct 23). Read-only. Scoped
     * like upsertInvoice: the token's agency, the caller's own family id or ktfam-{id} for a family that started here
     * (only a family of THIS agency with no external id), and that family's native invoices only. 404 for any other.
     */
    public function familyOpenInvoices(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);
        $data = $request->validate(['family_external_id' => 'required|string|max:191']);
        $source = $this->source($request);

        $centreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $family = Family::whereIn('centre_id', $centreIds)->where('external_source', $source)
            ->where('external_id', $data['family_external_id'])->first();
        if (! $family && preg_match('/^ktfam-(\d+)$/', $data['family_external_id'], $m)) {
            $family = Family::whereIn('centre_id', $centreIds)->whereKey((int) $m[1])->whereNull('external_id')->first();
        }
        if (! $family) {
            return response()->json(['ok' => true, 'known' => false, 'invoices' => []], 404);
        }

        $rows = DB::table('invoices')->where('family_id', $family->id)->whereIn('centre_id', $centreIds)
            ->whereNotIn('status', ['paid', 'void', 'draft', 'cancelled', 'refunded'])->where('balance_due', '>', 0)
            ->whereNotNull('invoice_number')
            ->orderBy('due_at')->orderBy('id')->limit(40)
            ->get(['invoice_number', 'status', 'issued_at', 'due_at', 'total', 'amount_paid', 'balance_due']);

        return response()->json([
            'ok' => true, 'known' => true,
            'invoices' => $rows->map(fn ($r) => [
                'number' => (string) $r->invoice_number, 'status' => (string) $r->status,
                'issued_at' => $r->issued_at ? substr((string) $r->issued_at, 0, 10) : null,
                'due_at' => $r->due_at ? substr((string) $r->due_at, 0, 10) : null,
                'total' => round((float) $r->total, 2), 'amount_paid' => round((float) $r->amount_paid, 2),
                'balance_due' => round((float) $r->balance_due, 2),
            ])->values(),
        ]);
    }

    /** GET /integration/ping — verify the token + see which agency it writes to. */
    public function ping(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);
        $agency = Agency::find($agencyId);

        return response()->json([
            'ok'          => true,
            'agency_id'   => $agencyId,
            'agency_name' => $agency?->name,
            'source'      => $this->source($request),
            'now'         => now()->toIso8601String(),
        ]);
    }

    /** POST /integration/centres — upsert a centre (provider) by external_id. */
    public function upsertCentre(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'external_id'      => 'required|string|max:191',
            'name'             => 'required|string|max:191',
            'supervisor_first_name' => 'nullable|string|max:120',
            'supervisor_last_name'  => 'nullable|string|max:120',
            'license_number'   => 'nullable|string|max:120',
            'license_capacity' => 'nullable|integer|min:0',
            'address_line1'    => 'nullable|string|max:191',
            'address_line2'    => 'nullable|string|max:191',
            'city'             => 'nullable|string|max:120',
            'province'         => 'nullable|string|max:120',
            'postal_code'      => 'nullable|string|max:20',
            'country'          => 'nullable|string|max:120',
            'phone'            => 'nullable|string|max:60',
            'email'            => 'nullable|email|max:191',
            'status'           => 'nullable|string|max:40',
            'date_of_birth'    => 'nullable|date', // provider DOB
        ]);
        $source = $this->source($request);

        /* CLOSING A PROVIDER DID NOT STICK (2026-09-21).

           Anthony: "why is Priscilla added back as an educator when we closed her."

           Because this lookup could not see her. Centre uses SoftDeletes, so archiving
           c#13 on 18 September hid it from this query; the next sync at 07:15 on the 19th
           looked for iLearn's provider-1776864171017, found nothing, and created c#45 - a
           second "Priscilla Abankwa", active, with the SAME external id. Archiving a
           synced provider therefore guaranteed a duplicate rather than a closure, every
           morning, for as long as iLearn kept sending her.

           withTrashed() is the fix for the duplicate. But finding it is not enough: the
           line below defaults status to 'active', so simply matching the archived row
           would have un-closed her instead - trading a duplicate for a silent
           resurrection, which is worse because nobody would see a second record appear.

           So an archived centre is LEFT ARCHIVED and reported back. A close is a local
           decision, made by somebody who knew why; a nightly import is not entitled to
           overturn it. If the provider really has reopened, an administrator restores
           them in the portal - one click, with their name against it. */
        $centre = Centre::withTrashed()
            ->where('agency_id', $agencyId)
            ->where('external_source', $source)
            ->where('external_id', $data['external_id'])->first();

        if ($centre && $centre->deleted_at) {
            /* Recorded, not silent. "The sync keeps trying to bring back somebody we
               closed" is a thing worth being able to read, and it is the evidence that
               the source system still holds them. */
            try {
                \App\Support\Audit::write([
                    'user_id' => optional($request->user())->id,
                    'agency_id' => $agencyId,
                    'action' => 'integration.skipped_archived_centre',
                    'entity_type' => 'centre',
                    'entity_id' => $centre->id,
                    'payload' => json_encode([
                        'summary' => 'The ' . $source . ' sync offered "' . $data['name'] . '" again, but that '
                            . 'provider was archived here on ' . $centre->deleted_at . '. Left archived; '
                            . 'restore them in the portal if they have genuinely reopened.',
                        'external_id' => $data['external_id'],
                        'archived_at' => (string) $centre->deleted_at,
                    ]),
                    'created_at' => now(),
                ]);
            } catch (\Throwable $e) {
            }

            return response()->json([
                'ok' => true,
                'entity' => 'centre',
                'created' => false,
                'skipped' => 'archived',
                'id' => $centre->id,
                'external_id' => $centre->external_id,
                'message' => 'This provider is archived in KiddieTrac and was not re-created. '
                    . 'Restore them in the portal if they have reopened.',
            ], 200);
        }

        $created = ! $centre;

        $attrs = collect($data)->except('external_id')->filter(fn ($v) => $v !== null)->all();
        $attrs['agency_id'] = $agencyId;
        $attrs['external_id'] = $data['external_id'];
        $attrs['external_source'] = $source;
        $attrs['country'] = $attrs['country'] ?? 'Canada';
        $attrs['status'] = $attrs['status'] ?? 'active';

        /* NEW PROVIDERS ARE PAUSED TOO (2026-10-09, Anthony: "remove the sync from ilearn
           to kiddie on new users/providers - pause this sync"). Families, children and
           parent logins were already behind this switch; providers were not, and that is
           how a second "Lorraine Cooper" (c#55, no staff) appeared beside the one created
           here by hand (c#47, her login, no room). A provider KiddieTrac already has keeps
           taking updates; a new one is declined and recorded. */
        if ($created && ! $this->inboundCreateAllowed($agencyId, $source, 'centre', $data['external_id'], [
            'name' => $data['name'] ?? null,
        ])) {
            return $this->declinedCreate('centre', $data['external_id']);
        }

        /* An import opening a centre - a new one, or a closed one sent as open - counts against the licence's
           centre cap (App\Support\CentreCap, 2026-11-26). */
        $opening = $created || (in_array((string) ($centre->status ?? ''), \App\Support\Live::CLOSED_CENTRE_STATUSES, true)
            && ! in_array((string) ($attrs['status'] ?? ''), \App\Support\Live::CLOSED_CENTRE_STATUSES, true));
        if ($opening && ($capped = \App\Support\CentreCap::refusal((int) $agencyId))) return $capped;

        if ($created) {
            $attrs['slug'] = $this->uniqueSlug($data['name']);
            $centre = Centre::create($attrs);
        } else {
            $centre->update($attrs);
        }

        // Home-childcare providers have no rooms; without at least one, an educator
        // assigned here hits "No rooms assigned" and can't work. Guarantee a room.
        $this->ensureDefaultRoom($centre);

        return response()->json([
            'ok' => true, 'entity' => 'centre', 'created' => $created,
            'id' => $centre->id, 'external_id' => $centre->external_id, 'slug' => $centre->slug,
        ], $created ? 201 : 200);
    }

    /**
     * Every centre needs ≥1 room so the room-centric educator/care flows work,
     * and its children must be ENROLLED in a room or the educator roster stays
     * empty ("no children" even with a room). Ensures both.
     */
    private function ensureDefaultRoom($centre): void
    {
        $DB = \Illuminate\Support\Facades\DB::class;
        try {
            $roomId = \Illuminate\Support\Facades\DB::table('rooms')->where('centre_id', $centre->id)->value('id');
            if (! $roomId) {
                $roomId = \Illuminate\Support\Facades\DB::table('rooms')->insertGetId([
                    'centre_id'       => $centre->id,
                    /* Named for the provider, not "Main room". Every centre in a
                       home-childcare agency IS a provider, so nine identical
                       "Main room" entries told an admin nothing about whose room
                       they were looking at. Admins can rename it afterwards —
                       this only sets what it starts as. */
                    'name'            => trim((string) ($centre->name ?? '')) ?: 'Main room',
                    'age_group'       => 'preschool',
                    'age_min_months'  => 0,
                    'age_max_months'  => 72,
                    'capacity'        => $centre->license_capacity ?: 6,
                    'ratio_educators' => 1,
                    'ratio_children'  => 6,
                    'active'          => 1,
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
            }
            // Enroll any of this centre's children who aren't in a room yet.
            $unenrolled = \Illuminate\Support\Facades\DB::table('children as c')
                ->join('families as f', 'f.id', '=', 'c.family_id')
                ->where('f.centre_id', $centre->id)->whereNull('c.deleted_at')
                ->whereNotExists(function ($q) {
                    $q->select(\Illuminate\Support\Facades\DB::raw(1))->from('enrollments')->whereColumn('enrollments.child_id', 'c.id');
                })
                ->pluck('c.id');
            foreach ($unenrolled as $cid) {
                $this->placeChildInRoom((int) $cid, (int) $roomId);
            }
        } catch (\Throwable $e) {
            // never fail the sync because of the default room / enrolment
        }
    }

    /**
     * Put a child in a room — BOTH halves of it, idempotently.
     *
     * "Being in a room" is stored twice, and the portal reads the two separately:
     * children.primary_room_id drives the educator's room list, the ratios and the day
     * brief, while the centre roster, room roster and QR check-in INNER JOIN enrollments.
     * Writing only one leaves a child who shows up in some screens and not others, with
     * nothing anywhere to say why — which is far harder to notice than a child who is
     * plainly missing everywhere.
     *
     * Returns the room id it settled on, or null if it could not place the child.
     */
    private function placeChildInRoom(int $childId, int $roomId): ?int
    {
        try {
            $child = \Illuminate\Support\Facades\DB::table('children')->find($childId);
            if (! $child) {
                return null;
            }
            // Not a child who has left, not a closed centre's room (2026-10-09).
            if (\App\Http\Controllers\Concerns\EnrolmentGuard::refusal($childId, $roomId) !== null) {
                return null;
            }

            if (! $child->primary_room_id) {
                \Illuminate\Support\Facades\DB::table('children')->where('id', $childId)
                    ->update(['primary_room_id' => $roomId, 'updated_at' => now()]);
            }

            $hasEnrolment = \Illuminate\Support\Facades\DB::table('enrollments')
                ->where('child_id', $childId)->exists();

            if (! $hasEnrolment) {
                /* The start date must not be in the FUTURE. app.timezone is UTC, so
                   now()->toDateString() after ~8pm Toronto returns tomorrow — and a
                   roster filtering start_date <= today would then skip the child for a
                   day. Prefer the date the child was actually enrolled, and fall back to
                   the centre's own clock rather than the server's. */
                /* BUG (fixed 2026-09-09): this used to read ce.timezone. There is no such
                   column on centres — the timezone lives on the AGENCY — so every call
                   threw a QueryException that the catch below swallowed as "could not
                   place". primary_room_id had already been written by then, so the child
                   looked half-placed: visible to the educator, absent from every roster
                   that INNER JOINs enrollments. CareSchedule::tzForChild has carried the
                   correct lookup (and a comment about this exact mistake) all along. */
                $centreId = \Illuminate\Support\Facades\DB::table('families')
                    ->where('id', $child->family_id)->value('centre_id');
                $tz = \App\Support\AgencyTime::tzForCentre($centreId ? (int) $centreId : null) ?: 'America/Toronto';

                $start = $child->enrolled_at
                    ? substr((string) $child->enrolled_at, 0, 10)
                    : now($tz)->toDateString();

                \Illuminate\Support\Facades\DB::table('enrollments')->insert([
                    'child_id'        => $childId,
                    'room_id'         => $roomId,
                    'start_date'      => $start,
                    'schedule'        => json_encode(['mon', 'tue', 'wed', 'thu', 'fri']),
                    'monthly_fee'     => 0,
                    'cwelcc_eligible' => 1,
                    'created_at'      => now(),
                ]);
            }

            return $roomId;
        } catch (\Throwable $e) {
            /* Still never fail a sync over placement — but never again lose the reason.
               A silent null here is indistinguishable from "no room to place them in",
               which is how a broken column reference ran unnoticed for weeks. */
            \Illuminate\Support\Facades\Log::error('placeChildInRoom failed for child ' . $childId
                . ' into room ' . $roomId . ': ' . $e->getMessage());
            try {
                \App\Support\Audit::write([
                    'action'      => 'integration.child_placement_failed',
                    'entity_type' => 'child',
                    'entity_id'   => $childId,
                    'payload'     => json_encode([
                        'room_id' => $roomId,
                        'reason'  => substr($e->getMessage(), 0, 400),
                    ]),
                ]);
            } catch (\Throwable $ignored) {
            }

            return null;
        }
    }

    /**
     * A record the source system still holds, that we deliberately archived.
     *
     * Recorded rather than passed over in silence: "the sync keeps offering somebody we
     * closed" is worth being able to read, and it is the evidence that the other system
     * has not been told. It is also how an admin discovers that a restore is the action
     * they actually want.
     */
    private function noteArchivedSkip(Request $request, int $agencyId, string $type, int $id,
                                      string $label, string $archivedAt, string $source): void
    {
        try {
            \App\Support\Audit::write([
                'user_id' => optional($request->user())->id,
                'agency_id' => $agencyId,
                'action' => 'integration.skipped_archived_' . $type,
                'entity_type' => $type,
                'entity_id' => $id,
                'payload' => json_encode([
                    'summary' => 'The ' . $source . ' sync offered "' . $label . '" again, but that '
                        . $type . ' was archived here on ' . $archivedAt . '. Left archived rather than '
                        . 're-created; restore it in the portal if that is wrong.',
                    'archived_at' => $archivedAt,
                ]),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
        }
    }

    /** One alert per family and destination: the sync runs daily, a nag every morning gets ignored. */
    private function alertHeldProviderChange(Request $request, int $agencyId, $family, $centre, string $source): void
    {
        try {
            $already = \Illuminate\Support\Facades\DB::table('audit_logs')
                ->where('action', 'integration.provider_change_held')
                ->where('entity_type', 'family')->where('entity_id', (int) $family->id)
                ->where('payload', 'like', '%"to_centre":' . (int) $centre->id . ',%')->exists();
            if ($already) { return; }
            $fromName = (string) \Illuminate\Support\Facades\DB::table('centres')->where('id', (int) $family->centre_id)->value('name');
            $summary = 'The ' . $source . ' sync now has ' . ($family->family_name ?: 'this family') . ' with '
                . $centre->name . ', but KiddieTrac has them with ' . ($fromName ?: 'another provider')
                . '. Nothing was moved. If ' . $centre->name . ' is right, use Families → ⋮ → Move to another provider.';
            \App\Support\Audit::write([
                'user_id' => optional($request->user())->id, 'agency_id' => $agencyId,
                'action' => 'integration.provider_change_held', 'entity_type' => 'family', 'entity_id' => (int) $family->id,
                'payload' => json_encode(['summary' => $summary, 'from_centre' => (int) $family->centre_id,
                    'to_centre' => (int) $centre->id, 'source' => $source]),
                'created_at' => now(),
            ]);
            $admins = \Illuminate\Support\Facades\DB::table('role_assignments')
                ->where('agency_id', $agencyId)->where('role', 'agency_admin')->where('active', 1)
                ->pluck('user_id')->unique()->all();
            $rows = [];
            foreach ($admins as $uid) {
                $rows[] = ['user_id' => (int) $uid, 'type' => 'transfer', 'title' => '⚠️ Provider change waiting: ' . ($family->family_name ?: 'family'),
                    'body' => $summary, 'data' => json_encode(['link' => '#admin-families']), 'created_at' => now()];
            }
            if ($rows) { \App\Support\Notify::write($rows); }
        } catch (\Throwable $e) {
            // An alert must never fail the sync.
        }
    }

    /** POST /integration/families — upsert a family by external_id, linked to a centre. */
    public function upsertFamily(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'external_id'        => 'required|string|max:191',
            'centre_external_id' => 'required|string|max:191',
            'family_name'        => 'required|string|max:191',
            'primary_phone'      => 'nullable|string|max:60',
            'primary_email'      => 'nullable|email|max:191',
            'address_line1'      => 'nullable|string|max:191',
            'address_line2'      => 'nullable|string|max:191',
            'city'               => 'nullable|string|max:120',
            'province'           => 'nullable|string|max:120',
            'postal_code'        => 'nullable|string|max:20',
            'preferred_lang'     => 'nullable|string|max:20',
            'notes'              => 'nullable|string',
        ]);
        $source = $this->source($request);

        $centre = Centre::where('agency_id', $agencyId)
            ->where('external_source', $source)
            ->where('external_id', $data['centre_external_id'])->first();
        abort_unless($centre, 422, 'Unknown centre_external_id for this agency — upsert the centre first.');

        $agencyCentreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        /* Same hole as the centre above, and it has already bitten: three families exist
           TWICE under one external id because the first copy was archived, hidden from
           this lookup, and re-created on the next sync. 24 archived families still carry
           an external id, so every one of them is a duplicate waiting to happen.
           (2026-09-21) */
        $family = Family::withTrashed()
            ->whereIn('centre_id', $agencyCentreIds)
            ->where('external_source', $source)
            ->where('external_id', $data['external_id'])->first();

        if ($family && $family->deleted_at) {
            $this->noteArchivedSkip($request, $agencyId, 'family', $family->id,
                (string) ($data['family_name'] ?? 'family'), (string) $family->deleted_at, $source);

            return response()->json([
                'ok' => true, 'entity' => 'family', 'created' => false, 'skipped' => 'archived',
                'id' => $family->id, 'external_id' => $family->external_id,
                'message' => 'This family is archived in KiddieTrac and was not re-created.',
            ], 200);
        }

        $created = ! $family;

        $attrs = collect($data)->except(['external_id', 'centre_external_id'])->filter(fn ($v) => $v !== null)->all();
        $attrs['centre_id'] = $centre->id;
        $attrs['external_id'] = $data['external_id'];
        $attrs['external_source'] = $source;

        if ($created && ! $this->inboundCreateAllowed($agencyId, $source, 'family', $data['external_id'], [
            'family_name' => $data['family_name'] ?? null,
            'centre_external_id' => $data['centre_external_id'] ?? null,
        ])) {
            return $this->declinedCreate('family', $data['external_id']);
        }

        /* A PROVIDER CHANGE FROM THE SYNC IS HELD, NOT APPLIED (2026-10-09, Anthony: "hold
           and alert admins"). Writing centre_id here moved the family's label and nobody
           else: Victoria (Amarachi Ihenekwe) stayed enrolled at Sukhman Malhi and Natasha
           Satnarine, on their rosters and check-in, while the family record and provider
           history disagreed. Once a child in the family is enrolled, a move is
           Families → ⋮ → Move to another provider (rooms, parent letter, both educators,
           history). So the family keeps its provider, and the agency's admins get one
           alert per family and new provider, saying what iLearn now says. */
        $held = null;
        if (! $created && (int) $family->centre_id !== (int) $centre->id
            && \App\Http\Controllers\Api\AdminController::familyHasEnrolment((int) $family->id)) {
            $held = ['from' => (int) $family->centre_id, 'to' => (int) $centre->id];
            unset($attrs['centre_id']);
            $this->alertHeldProviderChange($request, $agencyId, $family, $centre, $source);
        }

        if ($created) {
            $family = Family::create($attrs);
        } else {
            $family->update($attrs);
        }

        return response()->json([
            'ok' => true, 'entity' => 'family', 'created' => $created,
            'id' => $family->id, 'external_id' => $family->external_id, 'centre_id' => (int) $family->centre_id,
            'provider_change_held' => $held,
        ], $created ? 201 : 200);
    }

    /** POST /integration/children — upsert a child by external_id, linked to a family. */
    public function upsertChild(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'external_id'        => 'required|string|max:191',
            'family_external_id' => 'required|string|max:191',
            'first_name'         => 'required|string|max:120',
            'last_name'          => 'nullable|string|max:120',
            'preferred_name'     => 'nullable|string|max:120',
            'date_of_birth'      => 'nullable|date',
            'gender'             => 'nullable|string|max:40',
            'dietary_notes'      => 'nullable|string',
            'medical_notes'      => 'nullable|string',
            'preferred_lang'     => 'nullable|string|max:20',
            'enrollment_status'  => 'nullable|string|max:40',
            'enrolled_at'        => 'nullable|date',
        ]);
        $source = $this->source($request);

        $agencyCentreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $family = Family::whereIn('centre_id', $agencyCentreIds)
            ->where('external_source', $source)
            ->where('external_id', $data['family_external_id'])->first();
        abort_unless($family, 422, 'Unknown family_external_id for this agency — upsert the family first.');

        $agencyFamilyIds = Family::whereIn('centre_id', $agencyCentreIds)->pluck('id');
        /* And children - where it is worst. Three children already exist twice under one
           external id and BOTH copies are live, which splits a child's attendance,
           billing and medical record across two rows that nobody knows to reconcile.
           (2026-09-21) */
        $child = Child::withTrashed()
            ->whereIn('family_id', $agencyFamilyIds)
            ->where('external_source', $source)
            ->where('external_id', $data['external_id'])->first();

        if ($child && $child->deleted_at) {
            $this->noteArchivedSkip($request, $agencyId, 'child', $child->id,
                trim((string) (($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''))) ?: 'child',
                (string) $child->deleted_at, $source);

            return response()->json([
                'ok' => true, 'entity' => 'child', 'created' => false, 'skipped' => 'archived',
                'id' => $child->id, 'external_id' => $child->external_id,
                'message' => 'This child is archived in KiddieTrac and was not re-created.',
            ], 200);
        }

        $created = ! $child;

        $attrs = collect($data)->except(['external_id', 'family_external_id'])->filter(fn ($v) => $v !== null)->all();
        $attrs['family_id'] = $family->id;
        $attrs['external_id'] = $data['external_id'];
        $attrs['external_source'] = $source;

        if ($created && ! $this->inboundCreateAllowed($agencyId, $source, 'child', $data['external_id'], [
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
            'family_external_id' => $data['family_external_id'] ?? null,
        ])) {
            return $this->declinedCreate('child', $data['external_id']);
        }

        if ($created) {
            $child = Child::create($attrs);
        } else {
            $child->update($attrs);
        }

        // Re-enrolment: a child that comes back as "enrolled" must shed a stale
        // withdrawn_at so it doesn't read as both enrolled and withdrawn.
        if (($attrs['enrollment_status'] ?? null) === 'enrolled' && $child->withdrawn_at) {
            $child->withdrawn_at = null;
            $child->save();
        }

        /* Put the child in a room, HERE, on the child's own sync.
           This was only ever done by ensureDefaultRoom(), which runs from upsertCentre.
           So a child who arrived after their centre had already been synced — the normal
           case, because centres are created once and children keep arriving — was never
           placed at all. That is how Briar Mills reached the portal marked "enrolled"
           while her educator's list stayed empty: nothing was broken at sync time, the
           placement step simply never ran again. (Anthony, 2026-08-26) */
        $placed = null;
        if (($child->enrollment_status ?? 'enrolled') === 'enrolled') {
            $roomId = \Illuminate\Support\Facades\DB::table('rooms')
                ->where('centre_id', $family->centre_id)->where('active', 1)
                ->orderBy('id')->value('id');
            if ($roomId) {
                $placed = $this->placeChildInRoom((int) $child->id, (int) $roomId);
            }
        }

        /* A record appearing in the portal with no trace of where it came from is its
           own problem: when a family turned up unplaced there was nothing in the audit
           log to explain it, and the obvious reading — that an admin had added them and
           skipped a step — was wrong. */
        try {
            \App\Support\Audit::write([
                'user_id'     => optional($request->user())->id,
                'agency_id'   => $agencyId,
                'action'      => $created ? 'integration.child_created' : 'integration.child_updated',
                'entity_type' => 'child',
                'entity_id'   => $child->id,
                /* payload, not summary — audit_logs has no summary column, and the
                   surrounding try/catch would have swallowed that quietly, leaving this
                   whole audit silently doing nothing. */
                'payload'     => json_encode([
                    'name'      => trim(($child->first_name ?? '').' '.($child->last_name ?? '')),
                    'source'    => $source,
                    'family_id' => $family->id,
                    'placed_in_room' => $placed,
                ]),
                'created_at'  => now(),
            ]);
        } catch (\Throwable $e) {
            // auditing must never fail a sync
        }

        /* Tell the admins there is a family to set up.
           Fired from the CHILD sync, not the family sync, because the checklist is only
           worth sending once the children are known — a notice listing nothing to do,
           followed a second later by children arriving, is worse than no notice at all.
           Guarded to once per family for its whole life: this runs from a daily cron and
           an observer, and a reminder that arrives every morning gets filtered. */
        if ($created) {
            \App\Services\NewFamilyNotice::forSyncedFamily((int) $family->id, $agencyId);
            // The bell, beside the email. No actor: this runs from a cron, and naming a
            // person who did not do it is worse than naming nobody.
            \App\Services\FamilyJoinedNotice::fire((int) $family->id, null);
        }

        return response()->json([
            'ok' => true, 'entity' => 'child', 'created' => $created,
            'id' => $child->id, 'external_id' => $child->external_id, 'family_id' => $family->id,
            'room_id' => $placed,
        ], $created ? 201 : 200);
    }

    /**
     * POST /integration/children/deactivate — mark a child as withdrawn/graduated.
     *
     * Idempotent counterpart to upsertChild: keyed on the caller's `external_id`
     * within (agency, source). Sets `enrollment_status` (default `withdrawn`) and
     * stamps `withdrawn_at`. The record is KEPT (not soft-deleted) so attendance,
     * billing and roster history survive a child leaving. If the child was never
     * pushed here, returns 200 `found:false` (a no-op) so a batch/observer that
     * fires for an unsynced child never errors.
     */
    public function deactivateChild(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'external_id'       => 'required|string|max:191',
            'enrollment_status' => 'nullable|in:withdrawn,graduated',
            'withdrawn_at'      => 'nullable|date',
        ]);
        $source = $this->source($request);

        $agencyCentreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $agencyFamilyIds = Family::whereIn('centre_id', $agencyCentreIds)->pluck('id');
        $child = Child::whereIn('family_id', $agencyFamilyIds)
            ->where('external_source', $source)
            ->where('external_id', $data['external_id'])->first();

        if (! $child) {
            return response()->json([
                'ok' => true, 'entity' => 'child', 'found' => false,
                'external_id' => $data['external_id'], 'note' => 'not present — nothing to withdraw',
            ]);
        }

        $status = $data['enrollment_status'] ?? 'withdrawn';
        $changed = $child->enrollment_status !== $status;
        $child->enrollment_status = $status;
        $child->withdrawn_at = $data['withdrawn_at'] ?? ($child->withdrawn_at ?? now());
        $child->save();

        /* ...and close the enrolment as well.
           Room membership lives in two tables and this wrote only one of them, so a child
           withdrawn through the sync kept an open `enrollments` row: still a member of the
           room as far as every query that joins enrolments is concerned. Four of the eight
           orphaned rows found on 2026-08-30 came from here — their families were never
           de-enrolled, so nothing else could have caused it.

           Dated to the child's own withdrawn_at, matching the family de-enrolment path. */
        $lastDay = $child->withdrawn_at instanceof \DateTimeInterface
            ? $child->withdrawn_at->format('Y-m-d')
            : substr((string) $child->withdrawn_at, 0, 10);
        if ($lastDay) {
            DB::table('enrollments')
                ->where('child_id', $child->id)
                ->whereNull('end_date')
                // Never close an enrolment before it began — that would be a
                // negative-length placement, and two such records already exist.
                ->where(function ($q) use ($lastDay) {
                    $q->whereNull('start_date')->orWhere('start_date', '<=', $lastDay);
                })
                ->update(['end_date' => $lastDay]);
        }

        return response()->json([
            'ok' => true, 'entity' => 'child', 'found' => true, 'changed' => $changed,
            'id' => $child->id, 'external_id' => $child->external_id,
            'enrollment_status' => $status, 'withdrawn_at' => $child->withdrawn_at?->toIso8601String(),
        ]);
    }

    /**
     * POST /integration/families/deactivate — de-enrol a family that the source
     * system has switched off.
     *
     * iLearn now carries a per-parent "onboard to KiddieTrac" flag. Turning it off
     * has to mean something here, and the honest meaning is the one the portal
     * already has a word for: de-enrolment. Not a delete — de-enrolling keeps the
     * children, the invoices and the history, and restoreFamily() brings it all back
     * if the flag goes on again.
     *
     * IT DELEGATES TO AdminController::destroyFamily RATHER THAN REPEATING IT. That
     * method is not a soft delete with a nice name — it ends open enrolments, closes
     * the guardians' logins, tells the affected rooms, honours a FUTURE last day as a
     * booking rather than a departure, computes the last day in the AGENCY's timezone,
     * and writes the audit row. A second implementation reached through the API would
     * be that list minus whatever was forgotten, drifting further apart with every
     * change to either one.
     *
     * THE MONEY GUARD IS DELIBERATELY NOT BYPASSED. destroyFamily answers 422 with
     * `requires_balance_acknowledgement` and the figure when the family still owes,
     * and that answer is passed straight back to the caller so it can put the number
     * in front of a person — the same warn-don't-block bargain the de-enrolment dialog
     * makes. An integration is not a reason to skip the safeguard; it is a second
     * doorway that has to honour it.
     */
    public function deactivateFamily(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'external_id'          => 'required|string|max:191',
            'reason'               => 'nullable|string|max:500',
            'last_day'             => 'nullable|date',
            'acknowledged_balance' => 'nullable|boolean',
        ]);
        $source = $this->source($request);

        $centreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $family = Family::whereIn('centre_id', $centreIds)
            ->where('external_source', $source)
            ->where('external_id', $data['external_id'])
            ->whereNull('deleted_at')
            ->first();

        /* Idempotent on purpose. The caller may retry, or may be switching off a
           family that never reached us — neither is an error, and answering 404
           would leave the far end unable to tell "already done" from "broken". */
        if (! $family) {
            return response()->json([
                'ok' => true, 'entity' => 'family', 'found' => false,
                'external_id' => $data['external_id'],
                'note' => 'not present (or already de-enrolled) — nothing to do',
            ]);
        }

        /* destroyFamily() resolves the agency from the header, and an integration
           caller has no reason to have sent one. Set it to the agency this request
           has ALREADY been authorised against, two lines above — not to anything the
           caller supplied. */
        $request->headers->set('X-Active-Agency-Id', (string) $agencyId);
        $request->merge([
            'reason_code'          => 'other',
            'reason'               => $data['reason']
                ?? 'Onboarding to KiddieTrac was switched off in ' . $source . '.',
            'last_day'             => $data['last_day'] ?? null,
            'acknowledged_balance' => (bool) ($data['acknowledged_balance'] ?? false),
        ]);

        return app(AdminController::class)->destroyFamily($request, (int) $family->id);
    }

    /**
     * POST /integration/families/restore — the flag went back on.
     *
     * Without this, re-enabling a family would fall through to the ordinary upsert,
     * which cannot see a de-enrolled record (every lookup filters deleted_at) and so
     * would build a SECOND family beside the first — the children orphaned from their
     * invoices and history, and two rows where a parent expects one. Duplicate
     * families are the specific mess that made the lifecycle work necessary in the
     * first place; a reversible switch has to reverse, not re-create.
     */
    public function restoreFamilyExternal(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate(['external_id' => 'required|string|max:191']);
        $source = $this->source($request);

        $centreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        // withTrashed: the whole point is to find one that IS de-enrolled.
        $family = Family::withTrashed()->whereIn('centre_id', $centreIds)
            ->where('external_source', $source)
            ->where('external_id', $data['external_id'])
            ->first();

        if (! $family) {
            return response()->json([
                'ok' => true, 'entity' => 'family', 'found' => false,
                'external_id' => $data['external_id'],
                'note' => 'never synced here — the ordinary upsert will create it',
            ]);
        }
        if (! $family->deleted_at) {
            return response()->json([
                'ok' => true, 'entity' => 'family', 'found' => true, 'restored' => false,
                'id' => $family->id, 'note' => 'already active — nothing to restore',
            ]);
        }

        $request->headers->set('X-Active-Agency-Id', (string) $agencyId);

        return app(AdminController::class)->restoreFamily($request, (int) $family->id);
    }

    /**
     * POST /integration/guardians — upsert a parent's KiddieTrac login account
     * (User + Guardian + guardian role) linked to a family. Lets parents access
     * the parent-portal. Created users start `invited` with a random password;
     * they activate via the normal forgot-password flow (no email sent here by
     * default, so a bulk backfill doesn't spam parents).
     */
    public function upsertGuardian(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'family_external_id' => 'required|string|max:191',
            'email'              => 'required|email|max:191',
            'first_name'         => 'required|string|max:120',
            'last_name'          => 'nullable|string|max:120',
            'phone'              => 'nullable|string|max:60',
            'relationship'       => 'nullable|string|max:60',
            'is_primary'         => 'nullable|boolean',
            'can_pickup'         => 'nullable|boolean',
            'date_of_birth'      => 'nullable|date', // parent DOB
        ]);
        $source = $this->source($request);

        $agencyCentreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $family = Family::whereIn('centre_id', $agencyCentreIds)
            ->where('external_source', $source)
            ->where('external_id', $data['family_external_id'])->first();
        abort_unless($family, 422, 'Unknown family_external_id for this agency — upsert the family first.');

        $existing = DB::table('users')->where('email', $data['email'])->whereNull('deleted_at')->first();
        $createdUser = ! $existing;

        /* A parent LOGIN is a user account, and creating one here is the third way the
           other system could invent a household member. Declined on the same rule as
           families and children; an existing account still gets its guardian row and
           role kept in step below. */
        if ($createdUser && ! $this->inboundCreateAllowed($agencyId, $source, 'guardian', $data['family_external_id'] ?? null, [
            'email' => $data['email'],
            'first_name' => $data['first_name'] ?? null,
            'last_name' => $data['last_name'] ?? null,
        ])) {
            return $this->declinedCreate('guardian', $data['family_external_id'] ?? null);
        }

        if ($existing) {
            $userId = (int) $existing->id;
        } else {
            $userId = (int) DB::table('users')->insertGetId([
                'email'      => $data['email'],
                'password'   => \Illuminate\Support\Facades\Hash::make(Str::random(24)),
                'first_name' => $data['first_name'],
                'last_name'  => $data['last_name'] ?? '',
                'phone'      => $data['phone'] ?? null,
                'locale'     => 'en-CA',
                'timezone'   => 'America/Toronto',
                'status'     => 'invited',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        /* AN EXISTING GUARDIAN KEEPS WHAT WAS SET HERE (2026-10-19). This was one
           updateOrInsert with defaults, so every push from the source system re-wrote
           can_pickup = true, relationship = 'guardian' and is_primary = false on a parent
           who already existed -- a director's "cannot pick up" was undone by the next
           nightly sync. Defaults now apply on INSERT only; an update carries just the
           fields the caller actually sent. */
        $gKey = ['family_id' => $family->id, 'user_id' => $userId];
        if (DB::table('guardians')->where($gKey)->exists()) {
            $upd = [];
            foreach (['relationship', 'is_primary', 'can_pickup', 'date_of_birth'] as $k) {
                if ($request->has($k) && ($data[$k] ?? null) !== null) {
                    $upd[$k] = $data[$k];
                }
            }
            if ($upd) {
                DB::table('guardians')->where($gKey)->update($upd);
            }
        } else {
            DB::table('guardians')->insert($gKey + array_filter([
                'relationship'        => $data['relationship'] ?? 'guardian',
                'is_primary'          => $data['is_primary'] ?? false,
                'can_pickup'          => $data['can_pickup'] ?? true,
                'can_receive_billing' => false,
                'billing_share_pct'   => 0,
                'date_of_birth'       => $data['date_of_birth'] ?? null,
                'created_at'          => now(),
            ], fn ($v) => $v !== null));
        }
        DB::table('role_assignments')->updateOrInsert(
            ['user_id' => $userId, 'role' => 'guardian', 'agency_id' => $agencyId, 'centre_id' => null],
            ['active' => true, 'created_at' => now()]
        );

        return response()->json([
            'ok' => true, 'entity' => 'guardian', 'created_user' => $createdUser,
            'user_id' => $userId, 'family_id' => $family->id,
        ], $createdUser ? 201 : 200);
    }

    /**
     * POST /integration/invoices — upsert a parent invoice by external_id, linked
     * to a family. Read-only mirror of the source platform's invoice so the parent
     * portal can display it; KiddieTrac never collects payment on these.
     */
    public function upsertInvoice(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'external_id'         => 'required|string|max:191',
            'family_external_id'  => 'required|string|max:191',
            'number'              => 'nullable|string|max:120',
            'status'              => 'nullable|string|max:40',
            'issued_at'           => 'nullable|date',
            'due_at'              => 'nullable|date',
            'total'               => 'nullable|numeric',
            'amount_paid'         => 'nullable|numeric',
            'balance_due'         => 'nullable|numeric',
            'currency'            => 'nullable|string|max:8',
            'description'         => 'nullable|string',
            'items'               => 'nullable|array',
            'source_label'        => 'nullable|string|max:60',
            'pdf_url'             => 'nullable|string|max:500',
            'external_updated_at' => 'nullable|date',
            /* The source withdrew this invoice. Stated rather than inferred — the sync
               pushes in chunks, so an invoice missing from a batch means nothing. */
            'deleted'             => 'nullable|boolean',
            /* The payments behind it (2026-10-28) - the parent's account ledger shows when each was made. */
            'payments'            => 'nullable|array|max:200',
            'payments.*.date'     => 'nullable|date',
            'payments.*.amount'   => 'required_with:payments|numeric',
            'payments.*.method'   => 'nullable|string|max:60',
            'payments.*.reference' => 'nullable|string|max:120',
            /* PAID IN THE PARTNER, AGAINST ONE OF OUR INVOICES (2026-11-02). The partner's payment id (the mirror's
               idempotency key), the KiddieTrac invoice number(s) the payment names (e-Transfer memo / notes), and
               how much of it the partner has refunded. See App\Support\ExternalPaymentSync. */
            'payments.*.id'           => 'nullable|string|max:60',
            'payments.*.applies_to'   => 'nullable|array|max:12',
            'payments.*.applies_to.*' => 'string|max:60',
            'payments.*.refunded'     => 'nullable|numeric',
            /* The partner's staff said this payment is not for one of our invoices (2026-11-03): no reminder hold. */
            'payments.*.not_for_invoice' => 'nullable|boolean',
            /* lft1201: staff picked these invoices knowing the amount differs - fill them in due order, then the next open
               invoice, then credit on account (ExternalPaymentSync). Not listed here, validate() dropped it and every
               such payment was refused as "does not equal" (Lina, 2026-12-01). */
            'payments.*.leftover'        => 'nullable|boolean',
            /* rcg1201: the whole payment, when the partner spread it over several of its own invoices (each push carries
               only that invoice's share) - PartnerReceipts waits for every share, then sends one receipt. */
            'payments.*.paid_total'      => 'nullable|numeric',
            /* The partner made this invoice only to hold an e-Transfer (its approval needs one). */
            'auto_created'        => 'nullable|boolean',
        ]);
        $source = $this->source($request);

        /* WITHDRAWN UPSTREAM.

           Handled before the family lookup below, which aborts 422 on an unknown
           family: an invoice being withdrawn may belong to a family that has since
           been de-enrolled, and a tidy-up must not need the thing it is tidying up
           after.

           Voided rather than removed — the row keeps its history, and $isOpenStatus()
           already treats 'void' as not-open, so the balance leaves the outstanding
           figures without anything being destroyed. Never creates: an invoice we never
           mirrored has nothing to withdraw. */
        if (! empty($data['deleted'])) {
            $row = DB::table('external_invoices')
                ->where('agency_id', $agencyId)->where('external_source', $source)
                ->where('external_id', $data['external_id'])->first();

            if (! $row) {
                return response()->json([
                    'ok' => true, 'entity' => 'invoice', 'withdrawn' => true,
                    'existed' => false, 'external_id' => $data['external_id'],
                ]);
            }

            $wasOpen = ! in_array(strtolower((string) $row->status), ['paid', 'void'], true);
            DB::table('external_invoices')->where('id', $row->id)->update([
                'status'      => 'void',
                'balance_due' => 0,
                'updated_at'  => now(),
            ]);
            // Any of its payments mirrored onto our own invoices go with it (and those invoices re-open).
            try {
                \App\Support\ExternalPaymentSync::apply($agencyId, $source, (int) $row->family_id, $data['external_id'], [],
                    false, false, 0.0, (string) ($row->source_label ?: ucfirst($source)), $request->user()?->id);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('external payment withdraw failed', ['external_id' => $data['external_id'], 'error' => $e->getMessage()]);
            }

            try {
                \App\Support\Audit::write([
                    'agency_id'   => $agencyId,
                    'action'      => 'invoice.withdrawn_upstream',
                    'entity_type' => 'external_invoice',
                    'entity_id'   => $row->id,
                    'payload'     => json_encode([
                        'external_id' => $data['external_id'],
                        'number'      => $row->number,
                        'family_id'   => $row->family_id,
                        'was_status'  => $row->status,
                        'was_balance' => (float) $row->balance_due,
                        'summary'     => 'Voided because ' . $source . ' deleted it at source'
                            . ($wasOpen ? ' — it was still showing as owed.' : '.'),
                    ]),
                    'created_at'  => now(),
                ]);
            } catch (\Throwable $e) { /* never fail a sync over its own audit row */ }

            return response()->json([
                'ok' => true, 'entity' => 'invoice', 'withdrawn' => true,
                'existed' => true, 'id' => $row->id, 'external_id' => $data['external_id'],
            ]);
        }

        $agencyCentreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $family = Family::whereIn('centre_id', $agencyCentreIds)
            ->where('external_source', $source)
            ->where('external_id', $data['family_external_id'])->first();
        /* A FAMILY THAT STARTED HERE (2026-10-28). A family created in KiddieTrac is pulled into the partner as
           "ktfam-{our id}" and has no external_id of ours, so the lookup above could never find it - Patricia Burgess
           and two other families had 20 iLearn invoices refused every night ("Unknown family_external_id") while the
           partner's audit blamed the family sync. The partner now names such a family by ktfam-{id}: accepted only for
           a family of THIS agency that has no external id (a family the partner made is always found by its own id). */
        if (! $family && preg_match('/^ktfam-(\d+)$/', $data['family_external_id'], $m)) {
            $family = Family::whereIn('centre_id', $agencyCentreIds)->whereKey((int) $m[1])
                ->whereNull('external_id')->first();
        }
        abort_unless($family, 422, 'Unknown family_external_id for this agency — upsert the family first.');

        $status  = strtolower($data['status'] ?? 'open');
        $total   = round((float) ($data['total'] ?? 0), 2);
        $paid    = round((float) ($data['amount_paid'] ?? 0), 2);
        $balance = array_key_exists('balance_due', $data) && $data['balance_due'] !== null
            ? round((float) $data['balance_due'], 2)
            : max(0, round($total - $paid, 2));

        $existing = DB::table('external_invoices')
            ->where('agency_id', $agencyId)->where('external_source', $source)
            ->where('external_id', $data['external_id'])->first();
        $created = ! $existing;

        $attrs = [
            'agency_id'           => $agencyId,
            'family_id'           => $family->id,
            'external_source'     => $source,
            'external_id'         => $data['external_id'],
            'number'              => $data['number'] ?? null,
            'status'              => $status,
            'issued_at'           => $data['issued_at'] ?? null,
            'due_at'              => $data['due_at'] ?? null,
            'total'               => $total,
            'amount_paid'         => $paid,
            'balance_due'         => $balance,
            'currency'            => $data['currency'] ?? 'CAD',
            'description'         => $data['description'] ?? null,
            'items'               => isset($data['items']) ? json_encode($data['items']) : null,
            'source_label'        => $data['source_label'] ?? ucfirst($source),
            'pdf_url'             => $data['pdf_url'] ?? null,
            // Normalize any ISO-8601 / offset datetime to a MySQL-storable string
            // (a raw "2026-07-14T14:26:30-04:00" fails a direct query-builder insert).
            'external_updated_at' => ! empty($data['external_updated_at'])
                ? \Illuminate\Support\Carbon::parse($data['external_updated_at'])->utc()->format('Y-m-d H:i:s')
                : null,
            'updated_at'          => now(),
        ];
        if (array_key_exists('payments', $data) && \Illuminate\Support\Facades\Schema::hasColumn('external_invoices', 'payments')) {
            $attrs['payments'] = $data['payments'] === null ? null : json_encode(array_values(array_map(fn ($p) => [
                'date' => $p['date'] ?? null, 'amount' => round((float) ($p['amount'] ?? 0), 2),
                'method' => $p['method'] ?? null, 'reference' => $p['reference'] ?? null,
            ], $data['payments'])));
        }
        if ($created) {
            $attrs['created_at'] = now();
            $id = DB::table('external_invoices')->insertGetId($attrs);
        } else {
            DB::table('external_invoices')->where('id', $existing->id)->update($attrs);
            $id = $existing->id;
        }

        /* PAYMENTS AGAINST OUR OWN INVOICES (2026-11-02). A payment that names a KiddieTrac invoice of this family
           (the parent quoted iL-INV-202610-0136-01 in the e-Transfer) is mirrored onto it, keyed by the partner's
           payment id; when this invoice was only the receipt shell for it, it is voided so the money shows once.
           Never a charge. A payment row created for the first time gets the receipt + paid-in-full notice a manual
           "Record payment" sends, once per partner payment, ever (ExternalPaymentSync::receipt, 2026-11-02). */
        $paymentSync = null;
        if (\Illuminate\Support\Facades\Schema::hasColumn('payments', 'external_ref')) {
            try {
                $paymentSync = \App\Support\ExternalPaymentSync::apply(
                    $agencyId, $source, (int) $family->id, $data['external_id'], (array) ($data['payments'] ?? []),
                    $status !== 'void', ! empty($data['auto_created']), $total,
                    (string) ($data['source_label'] ?? ucfirst($source)), $request->user()?->id
                );
                $shell = $paymentSync['shell_invoice_id'];
                $now = DB::table('external_invoices')->where('id', $id)->first(['applied_to_invoice_id']);
                if ($shell) {
                    DB::table('external_invoices')->where('id', $id)->update([
                        'status' => 'void', 'balance_due' => 0, 'applied_to_invoice_id' => $shell,
                    ]);
                } elseif ($now && $now->applied_to_invoice_id) {
                    // No longer a shell (a payment was unlinked upstream): the attrs above already restored it.
                    DB::table('external_invoices')->where('id', $id)->update(['applied_to_invoice_id' => null]);
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('external_payment_receipts')) {
                    /* ONE RECEIPT PER PARTNER PAYMENT (rcg1201, 2026-12-01). A payment split over three invoices made three
                       rows here and sent three receipts; now the rows of one partner payment go together, with any credit
                       on account it left, and a payment that went to credit alone still gets its receipt. */
                    $paymentSync['receipts'] = [];
                    $groups = [];
                    foreach ($paymentSync['new_payment_ids'] ?? [] as $newPid) {
                        $k = (string) (DB::table('payments')->where('id', $newPid)->value('external_id') ?: ('row-' . $newPid));
                        $groups[$k][] = (int) $newPid;
                    }
                    foreach ((array) ($paymentSync['credits'] ?? []) as $cpid => $camt) {
                        if ((float) $camt > 0.004 && ! isset($groups['payment-' . $cpid])) $groups['payment-' . $cpid] = [];
                    }
                    $byPid = [];
                    foreach ((array) ($data['payments'] ?? []) as $pp) {
                        if (! empty($pp['id'])) $byPid[(string) $pp['id']] = $pp;
                    }
                    foreach ($groups as $k => $ids) {
                        $cpid = str_starts_with($k, 'payment-') ? substr($k, 8) : '';
                        try {
                            $paymentSync['receipts'][] = \App\Support\ExternalPaymentSync::receiptGroup($source, $k, $ids,
                                (float) ($paymentSync['credits'][$cpid] ?? 0), (int) $id, $byPid[$cpid] ?? null,
                                (string) ($data['source_label'] ?? ucfirst($source)));
                        } catch (\Throwable $e) {
                            \Illuminate\Support\Facades\Log::warning('external payment receipt failed', ['payment' => $k, 'error' => $e->getMessage()]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('external payment sync failed', ['external_id' => $data['external_id'], 'error' => $e->getMessage()]);
                $paymentSync = ['error' => 'payment sync failed: ' . $e->getMessage()];
            }
        }

        /* WHICH PARTNER PAYMENTS ARE ON NONE OF OUR INVOICES (2026-11-03). Kicks-Ward paid iL-INV-202610-0448-01 into
           the partner with no number in the message; we emailed her "Overdue" four days running. Each payment on a
           receipt shell is marked linked / unlinked here, so InvoiceReminders can hold that family's reminders and the
           agency's billing people get a bell notice - from our own data, with no call back to the partner. */
        if (array_key_exists('payments', $data) && is_array($paymentSync) && empty($paymentSync['error'])
            && \Illuminate\Support\Facades\Schema::hasColumn('external_invoices', 'payments')) {
            try {
                $prev = $existing && $existing->payments ? (json_decode((string) $existing->payments, true) ?: []) : [];
                $appliedIds = array_map(fn ($a) => (string) $a['payment'], (array) ($paymentSync['applied'] ?? []));
                // rcg1201: a payment that went wholly to credit on account is handled, not unlinked.
                foreach ((array) ($paymentSync['credits'] ?? []) as $cpid => $camt) if ((float) $camt > 0.004) $appliedIds[] = (string) $cpid;
                $list = \App\Support\PartnerPaymentHold::annotate((array) ($data['payments'] ?? []), $appliedIds,
                    ! empty($data['auto_created']), $status !== 'void', is_array($prev) ? $prev : []);
                DB::table('external_invoices')->where('id', $id)->update(['payments' => json_encode($list)]);
                $paymentSync['unlinked'] = [];
                foreach ($list as $p) {
                    if (empty($p['unlinked'])) continue;
                    $paymentSync['unlinked'][] = $p['id'];
                    if (empty($p['alerted_at'])) {
                        \App\Support\PartnerPaymentHold::alert($agencyId, (int) $family->id, $p + [
                            'external_invoice_id' => (int) $id,
                            'label' => (string) ($data['source_label'] ?? ucfirst($source)),
                        ], null);
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('partner payment link state failed', ['external_id' => $data['external_id'], 'error' => $e->getMessage()]);
            }
        }

        /* RECEIPTS FROM HERE, NOT FROM THE PARTNER (prc1201, 2026-12-01). A payment the partner recorded on its own
           invoice gets our receipt (and the paid-in-full notice), once ever; one mirrored onto our invoices already did
           above. App\Support\PartnerReceipts. */
        if (array_key_exists('payments', $data) && is_array($paymentSync) && empty($paymentSync['error'])
            && \Illuminate\Support\Facades\Schema::hasTable('external_payment_receipts')) {
            try {
                $prevP = $existing && $existing->payments ? (json_decode((string) $existing->payments, true) ?: []) : [];
                $paymentSync['partner_receipts'] = \App\Support\PartnerReceipts::forPush($source, (int) $id,
                    (array) ($data['payments'] ?? []), is_array($prevP) ? $prevP : [],
                    array_merge(array_map(fn ($a) => (string) $a['payment'], (array) ($paymentSync['applied'] ?? [])),
                        array_map('strval', array_keys(array_filter((array) ($paymentSync['credits'] ?? []), fn ($v) => (float) $v > 0.004)))),
                    (string) ($data['source_label'] ?? ucfirst($source)), ! empty($data['auto_created']));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('partner receipts failed', ['external_id' => $data['external_id'], 'error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'ok' => true, 'entity' => 'invoice', 'created' => $created,
            'id' => $id, 'external_id' => $data['external_id'], 'family_id' => $family->id,
            'payment_sync' => $paymentSync,
        ], $created ? 201 : 200);
    }

    /**
     * POST /integration/waitlist — mirror ONE of the partner's waitlist leads.
     * Lightweight (no family/child records created); origin is always 'ilearn'
     * here (this endpoint only ingests the partner's own entries). Pass
     * deleted=true to soft-remove one that was cleared on the partner side.
     */
    /**
     * A payroll document issued to staff — a payslip or a payroll invoice.
     *
     * iLearn runs the payroll; KiddieTrac mirrors what was issued so staff can see their
     * own history and admins can read the whole ledger in one place. Deductions come
     * across as sent: iLearn pays net, and a mirror that kept only gross would disagree
     * with the payslip the person actually received.
     *
     * The payee is matched by EMAIL, not name — iLearn's names are free text and already
     * contain a typo across two rows of one person. A match additionally requires an
     * active role in THIS agency: an email that resolves to somebody in another agency is
     * left unlinked rather than filed across the boundary. The document is still stored,
     * because the agency's payroll history has to be complete even where a payee has no
     * KiddieTrac account.
     */
    public function upsertPayroll(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $data = $request->validate([
            'external_id'      => 'required|string|max:120',
            'kind'             => 'required|in:payslip,invoice',
            'payee_name'       => 'nullable|string|max:120',
            'payee_email'      => 'nullable|email|max:190',
            'recipient_type'   => 'nullable|string|max:40',
            'reference'        => 'nullable|string|max:64',
            'period_start'     => 'nullable|date',
            'period_end'       => 'nullable|date',
            'pay_frequency'    => 'nullable|string|max:32',
            'units'            => 'nullable|numeric',
            'ot_hours'         => 'nullable|numeric',
            'ot_mult'          => 'nullable|numeric',
            'ot_amount'        => 'nullable|numeric',
            'unit_label'       => 'nullable|string|max:16',
            'rate'             => 'nullable|numeric',
            'gross'            => 'nullable|numeric',
            'cpp'              => 'nullable|numeric',
            'ei'               => 'nullable|numeric',
            'income_tax'       => 'nullable|numeric',
            'other_deductions' => 'nullable|numeric',
            'vacation_pay'     => 'nullable|numeric',
            'net'              => 'nullable|numeric',
            'benefits'         => 'nullable',
            'status'           => 'nullable|string|max:40',
            'issued_at'        => 'nullable|date',
            'paid_at'          => 'nullable|date',
            'notes'            => 'nullable|string',
            'currency'         => 'nullable|string|max:8',
            'deleted'          => 'nullable|boolean',
            /* The source system's OWN payslip, when it renders one. We draw a payslip
               from the figures above, which is close but not the same paper -- theirs
               carries the branding, the non-employee clause, year-to-date totals and
               terms. Given a url, PayrollDocumentController::pdf() serves that instead.
               url NOT active_url: the far end may be unreachable from here at validation
               time, and a payslip is not worth rejecting over a DNS blip. */
            'pdf_url'           => 'nullable|url|max:500',
            // The FORMAT of the password, never the password itself.
            'pdf_password_hint' => 'nullable|string|max:200',
            // rel1201: the source pressed Send - KiddieTrac emails this payslip now (PayslipNotices).
            'released'          => 'nullable|boolean',
        ]);
        $source = $this->source($request);
        $key = $source . ':' . $data['kind'] . ':' . $data['external_id'];

        // A record deleted upstream is voided here rather than removed: it was really
        // issued, and a payroll ledger that silently loses rows cannot be reconciled.
        if (! empty($data['deleted'])) {
            $n = DB::table('payroll_documents')->where('external_key', $key)
                ->where('agency_id', $agencyId)
                ->update(['status' => 'void', 'updated_at' => now()]);

            return response()->json(['ok' => true, 'voided' => $n]);
        }

        // Match by email, and only to somebody who actually belongs to this agency.
        $userId = null;
        $roleLabel = null;
        $group = null;
        $matchedRole = null;
        $candidate = null;

        if (! empty($data['payee_email'])) {
            $candidate = DB::table('users')->whereRaw('LOWER(email) = ?', [strtolower($data['payee_email'])])
                ->first(['id']);
        } elseif (! empty($data['payee_name'])) {
            // No email on the record. Fall back to the name, but only when it resolves to
            // exactly ONE active person in this agency — an ambiguous name links nobody,
            // because putting one person's pay on another's record is the worst outcome here.
            $named = DB::table('users as u')
                ->join('role_assignments as ra', 'ra.user_id', '=', 'u.id')
                ->where('ra.active', 1)->where('ra.agency_id', $agencyId)
                ->whereRaw("LOWER(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')))) = ?",
                    [strtolower(trim((string) $data['payee_name']))])
                ->distinct()->pluck('u.id');
            if ($named->count() === 1) {
                $candidate = (object) ['id' => $named->first()];
            }
        }

        /* PAY BELONGS ON THE STAFF ACCOUNT (2026-10-28). A person can have two KiddieTrac accounts - a parent one
           and a staff one - and the partner sends pay to whichever address it holds. Safia Ali's payslips all went to
           her PARENT account (her iLearn address) while her educator account (the office address) showed nothing.
           When the email lands on an account that is only a guardian here, and exactly one active staff account in
           this agency has the same first and last name, the pay goes to that staff account. Exactly one, or nobody
           is moved: putting one person's pay on another's record is the worst outcome here. */
        if ($candidate) {
            $roles = DB::table('role_assignments')->where('user_id', $candidate->id)->where('active', 1)
                ->where('agency_id', $agencyId)->pluck('role')->unique()->values()->all();
            if ($roles === ['guardian']) {
                $nm = DB::table('users')->where('id', $candidate->id)->first(['first_name', 'last_name']);
                $full = strtolower(trim(($nm->first_name ?? '') . ' ' . ($nm->last_name ?? '')));
                if ($full !== '' && str_contains($full, ' ')) {
                    $staff = DB::table('users as u')->join('role_assignments as ra', 'ra.user_id', '=', 'u.id')
                        ->where('ra.active', 1)->where('ra.agency_id', $agencyId)->where('ra.role', '!=', 'guardian')
                        ->whereNull('u.deleted_at')->where('u.id', '!=', $candidate->id)
                        ->whereRaw("LOWER(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')))) = ?", [$full])
                        ->distinct()->pluck('u.id');
                    /* Several staff accounts by that name (Safia Ali has an admin login AND an educator login): pay
                       goes to the one that is PAID - an educator or home visitor - if exactly one is. */
                    if ($staff->count() > 1) {
                        $staff = DB::table('role_assignments')->whereIn('user_id', $staff->all())->where('active', 1)
                            ->where('agency_id', $agencyId)->whereIn('role', ['educator', 'home_visitor'])
                            ->distinct()->pluck('user_id');
                    }
                    if ($staff->count() === 1) {
                        $candidate = (object) ['id' => (int) $staff->first()];
                    }
                }
            }
        }

        if ($candidate) {
            $inAgency = DB::table('role_assignments')->where('user_id', $candidate->id)
                ->where('active', 1)->where('agency_id', $agencyId)->exists();
            if ($inAgency) {
                $userId = (int) $candidate->id;
                $matchedRole = \App\Support\Payroll::primaryRole($userId);
                $roleLabel = \App\Support\Payroll::LABEL[$matchedRole] ?? 'Staff';
                $group = \App\Support\Payroll::groupFor($matchedRole);
            }
        }

        // Being a parent at the centre says nothing about how somebody is PAID. Where the
        // only KiddieTrac role is guardian, what iLearn calls them on the payroll wins —
        // otherwise a provider's payslip reads "Parent" and lands on the wrong payroll.
        $rtRaw = strtolower((string) ($data['recipient_type'] ?? ''));
        if ($matchedRole === 'guardian' && in_array($rtRaw, ['provider', 'employee', 'contractor', 'educator'], true)) {
            $roleLabel = ucfirst($rtRaw);
            $group = in_array($rtRaw, ['provider', 'employee', 'educator'], true) ? 'educators' : 'other';
        }

        // Unmatched, or matched but with no KiddieTrac role to read a group from: fall
        // back to what iLearn calls them. A contractor is not on the educator payroll.
        if ($group === null) {
            $rt = strtolower((string) ($data['recipient_type'] ?? ''));
            $group = in_array($rt, ['provider', 'employee', 'educator'], true) ? 'educators' : 'other';
            $roleLabel = $roleLabel ?: ($rt !== '' ? ucfirst($rt) : 'Staff');
        }

        $status = strtolower((string) ($data['status'] ?? 'issued'));
        if (in_array($status, ['paid', 'complete', 'completed'], true)) {
            $status = 'paid';
        } elseif (in_array($status, ['void', 'voided', 'cancelled', 'canceled'], true)) {
            $status = 'void';
        } else {
            $status = 'issued';   // approved / draft / open all mean "issued, not yet paid"
        }

        $benefits = $data['benefits'] ?? null;
        if (is_array($benefits)) {
            $benefits = json_encode($benefits);
        }

        $row = [
            'agency_id'        => $agencyId,
            'user_id'          => $userId,
            'staff_group'      => $group,
            'role_label'       => $roleLabel,
            'payee_name'       => $data['payee_name'] ?? null,
            'payee_email'      => $data['payee_email'] ?? null,
            'kind'             => $data['kind'],
            'reference'        => $data['reference'] ?? null,
            'period_start'     => $data['period_start'] ?? null,
            'period_end'       => $data['period_end'] ?? null,
            'pay_frequency'    => $data['pay_frequency'] ?? null,
            'units'            => round((float) ($data['units'] ?? 0), 2),
            // Nullable, not zero-defaulted: "no overtime recorded" and "zero overtime
            // hours" are different statements, and a payslip should not assert the second.
            'ot_hours'         => isset($data['ot_hours']) ? round((float) $data['ot_hours'], 2) : null,
            'ot_mult'          => isset($data['ot_mult']) ? round((float) $data['ot_mult'], 2) : null,
            'ot_amount'        => isset($data['ot_amount']) ? round((float) $data['ot_amount'], 2) : null,
            'unit_label'       => $data['unit_label'] ?? 'hours',
            'rate'             => round((float) ($data['rate'] ?? 0), 2),
            'gross'            => round((float) ($data['gross'] ?? 0), 2),
            'cpp'              => isset($data['cpp']) ? round((float) $data['cpp'], 2) : null,
            'ei'               => isset($data['ei']) ? round((float) $data['ei'], 2) : null,
            'income_tax'       => isset($data['income_tax']) ? round((float) $data['income_tax'], 2) : null,
            'other_deductions' => isset($data['other_deductions']) ? round((float) $data['other_deductions'], 2) : null,
            'vacation_pay'     => isset($data['vacation_pay']) ? round((float) $data['vacation_pay'], 2) : null,
            'net'              => isset($data['net']) ? round((float) $data['net'], 2) : null,
            'benefits'         => $benefits,
            'currency'         => $data['currency'] ?? 'CAD',
            'status'           => $status,
            'source'           => $source,
            'external_source'  => $source,
            'external_id'      => $data['external_id'],
            'external_key'     => $key,
            'issued_at'        => $data['issued_at'] ?? null,
            'paid_at'          => $data['paid_at'] ?? null,
            'notes'            => $data['notes'] ?? null,
            /* Where the source system's own payslip lives, and how to open it. Null
               for anything KiddieTrac produces itself, so nothing changes for those. */
            'pdf_url'           => $data['pdf_url'] ?? null,
            'pdf_password_hint' => $data['pdf_password_hint'] ?? null,
            'updated_at'       => now(),
        ];

        $existing = DB::table('payroll_documents')->where('external_key', $key)->first(['id', 'agency_id', 'user_id', 'staff_group', 'role_label']);
        /* RELEASED (rel1201). Stamped once, here, in our own clock, the first time the source says it was sent - never
           moved or cleared by a later push, so a payslip is emailed once. */
        if (! empty($data['released']) && \Illuminate\Support\Facades\Schema::hasColumn('payroll_documents', 'released_at')) {
            $was = $existing ? DB::table('payroll_documents')->where('id', $existing->id)->value('released_at') : null;
            if (! $was) $row['released_at'] = now();
        }
        if ($existing) {
            // Never let a re-push move a document between agencies.
            abort_unless((int) $existing->agency_id === $agencyId, 422, 'That document belongs to another agency.');
            /* A RE-PUSH NEVER UNLINKS (2026-10-28). A payslip linked to its person stays linked when this push cannot
               match anyone - an account deleted since (staff who left keep their history), or an address that no
               longer resolves. A full re-sync unlinked 13 payslips that way. A NEW match still wins. */
            if ($userId === null && $existing->user_id) {
                $row['user_id'] = (int) $existing->user_id;
                $row['staff_group'] = $existing->staff_group;
                $row['role_label'] = $existing->role_label;
            }
            DB::table('payroll_documents')->where('id', $existing->id)->update($row);

            return response()->json(['ok' => true, 'created' => false, 'id' => $existing->id, 'linked' => $userId !== null]);
        }

        $row['created_at'] = now();
        $id = DB::table('payroll_documents')->insertGetId($row);

        return response()->json(['ok' => true, 'created' => true, 'id' => $id, 'linked' => $userId !== null]);
    }

    public function upsertWaitlist(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);
        $data = $request->validate([
            'external_id'         => 'required|string|max:191',
            'child_name'          => 'nullable|string|max:191',
            'child_dob'           => 'nullable|date',
            'age_group'           => 'nullable|string|max:60',
            'parent_name'         => 'nullable|string|max:191',
            'email'               => 'nullable|string|max:191',
            'phone'               => 'nullable|string|max:60',
            'desired_start'       => 'nullable|date',
            'days_needed'         => 'nullable|string|max:120',
            'status'              => 'nullable|string|max:40',
            'priority'            => 'nullable|string|max:40',
            'source'              => 'nullable|string|max:80',
            'position'            => 'nullable|integer',
            'notes'               => 'nullable|string',
            'area_of_interest'    => 'nullable|string|max:191',
            'external_updated_at' => 'nullable|date',
            'deleted'             => 'nullable|boolean',
        ]);
        $src = $this->source($request);
        $existing = DB::table('external_waitlist')
            ->where('agency_id', $agencyId)->where('external_source', $src)
            ->where('external_id', $data['external_id'])->first();

        if (! empty($data['deleted'])) {
            if ($existing) {
                DB::table('external_waitlist')->where('id', $existing->id)
                    ->update(['deleted_at' => now(), 'updated_at' => now()]);
            }
            return response()->json(['ok' => true, 'entity' => 'waitlist', 'deleted' => true, 'external_id' => $data['external_id']]);
        }

        $attrs = [
            'agency_id' => $agencyId, 'origin' => 'ilearn', 'external_source' => $src,
            'external_id' => $data['external_id'],
            'child_name' => $data['child_name'] ?? null, 'child_dob' => $data['child_dob'] ?? null,
            'age_group' => $data['age_group'] ?? null,
            'parent_name' => $data['parent_name'] ?? null, 'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'desired_start' => $data['desired_start'] ?? null, 'days_needed' => $data['days_needed'] ?? null,
            'status' => $data['status'] ?? 'Waiting', 'priority' => $data['priority'] ?? null,
            'source' => $data['source'] ?? null, 'position' => (int) ($data['position'] ?? 0),
            'notes' => $data['notes'] ?? null, 'area_of_interest' => $data['area_of_interest'] ?? null,
            'external_updated_at' => ! empty($data['external_updated_at'])
                ? \Illuminate\Support\Carbon::parse($data['external_updated_at'])->utc()->format('Y-m-d H:i:s') : null,
            'deleted_at' => null,   // an upsert un-deletes a previously-removed entry
            'updated_at' => now(),
        ];
        // Preserve an admin's KiddieTrac-side decision on this lead — a routine
        // re-push from the source must not reset an Approved/Declined status.
        if ($existing && in_array($existing->status, ['Approved', 'Declined'], true)) {
            $attrs['status'] = $existing->status;
        }
        $created = ! $existing;
        if ($created) {
            $attrs['created_at'] = now();
            $id = DB::table('external_waitlist')->insertGetId($attrs);
        } else {
            DB::table('external_waitlist')->where('id', $existing->id)->update($attrs);
            $id = $existing->id;
        }
        return response()->json(['ok' => true, 'entity' => 'waitlist', 'created' => $created, 'id' => $id, 'external_id' => $data['external_id']], $created ? 201 : 200);
    }

    /**
     * GET /integration/waitlist/pull?since= — the reverse direction. Returns the
     * KiddieTrac-ORIGINATED waitlist entries (origin='kiddietrac') so the partner
     * can ingest them into its own waitlist. Includes soft-deleted rows (with
     * deleted=true) so removals propagate. Never returns partner-origin rows, so
     * there is no echo loop.
     */
    public function pullWaitlist(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);
        $q = DB::table('external_waitlist')->where('agency_id', $agencyId)->where('origin', 'kiddietrac');
        if ($since = $request->query('since')) {
            $q->where('updated_at', '>=', \Illuminate\Support\Carbon::parse($since)->utc()->format('Y-m-d H:i:s'));
        }
        $rows = $q->orderBy('updated_at')->limit(500)->get();
        return response()->json(['ok' => true, 'entries' => $rows->map(function ($r) {
            return [
                'external_id' => $r->external_id, 'child_name' => $r->child_name, 'child_dob' => $r->child_dob,
                'age_group' => $r->age_group, 'parent_name' => $r->parent_name, 'email' => $r->email, 'phone' => $r->phone,
                'desired_start' => $r->desired_start, 'days_needed' => $r->days_needed, 'status' => $r->status,
                'priority' => $r->priority, 'source' => $r->source, 'position' => $r->position, 'notes' => $r->notes,
                'area_of_interest' => $r->area_of_interest, 'deleted' => ! is_null($r->deleted_at),
                'updated_at' => $r->updated_at,
            ];
        })->values()]);
    }

    /**
     * GET /integration/contacts/pull?since= — the reverse contact sync. Returns
     * the CURRENT KiddieTrac field values for this agency's synced children so
     * the partner can pull edits made in KiddieTrac back into its own records
     * (last-writer-wins is decided partner-side by comparing updated_at). Only
     * children that came FROM the partner (external_source + external_id) are
     * returned — those are the ones with a stable id to match on.
     */
    public function pullContacts(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);
        $src = $this->source($request);
        $centreIds = Centre::where('agency_id', $agencyId)->pluck('id');
        $famIds = Family::whereIn('centre_id', $centreIds)->pluck('id');
        $q = DB::table('children')
            ->whereIn('family_id', $famIds)
            ->where('external_source', $src)
            ->whereNotNull('external_id');
        if ($since = $request->query('since')) {
            $q->where('updated_at', '>=', \Illuminate\Support\Carbon::parse($since)->utc()->format('Y-m-d H:i:s'));
        }
        $children = $q->orderBy('updated_at')->limit(2000)
            ->get(['external_id', 'first_name', 'last_name', 'date_of_birth', 'gender', 'updated_at'])
            ->map(fn ($c) => [
                'external_id'   => $c->external_id,
                'first_name'    => $c->first_name,
                'last_name'     => $c->last_name,
                'date_of_birth' => $c->date_of_birth,
                'gender'        => $c->gender,
                'updated_at'    => $c->updated_at,
            ])->values();

        return response()->json(['ok' => true, 'children' => $children]);
    }

    /**
     * POST /integration/sync — batch upsert in dependency order
     * (centres -> families -> guardians -> children -> invoices -> withdrawals).
     * Each item uses the same shape as the single endpoints. Returns per-item results
     * so a partial failure never blocks the rest of the batch.
     */
    /**
     * GET /integration/pull/new — families and children that ORIGINATED in KiddieTrac.
     *
     * The counterpart to pullContacts. That one returns records the caller already owns,
     * so it can refresh their field values; this one returns the records the caller has
     * never seen, so it can create them.
     *
     * `since` is required in spirit if not in syntax: without it this hands back every
     * KiddieTrac-native family in the agency, which for a first run is usually not what
     * anyone wants. The consumer is expected to pass its high-water mark.
     */
    public function pullNew(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        // Everything below hangs off this list, so a caller can only ever reach families
        // inside the agency its token belongs to.
        $centres = DB::table('centres')->where('agency_id', $agencyId)
            ->get(['id', 'name', 'external_id', 'external_source'])->keyBy('id');
        $centreIds = $centres->keys()->all();
        if (! $centreIds) {
            return response()->json(['ok' => true, 'families' => [], 'children' => []]);
        }

        $since = $request->query('since');
        $sinceSql = $since
            ? \Illuminate\Support\Carbon::parse($since)->utc()->format('Y-m-d H:i:s')
            : null;

        $decode = function ($v) {
            if ($v === null || $v === '') {
                return null;
            }
            $j = json_decode((string) $v, true);

            // allergies / dietary_restrictions are JSON arrays here but plain text in
            // iLearn, so they are flattened on the way out rather than at the far end.
            // The Health screen saves each entry as an object ({allergen, severity, ...}
            // or {restriction, details}); older rows are plain strings. Both flatten the
            // same way the CSV export does - an object handed to implode() made every
            // pull 500 from 2026-11-28 14:45 UTC (child 789, iLearn).
            if (! is_array($j)) {
                return (string) $v;
            }
            $parts = array_map(function ($e) {
                if (! is_array($e)) {
                    return is_scalar($e) ? trim((string) $e) : '';
                }
                $name = trim((string) ($e['allergen'] ?? $e['restriction'] ?? $e['alert'] ?? $e['label'] ?? $e['name'] ?? ''));
                if ($name !== '' && ! empty($e['severity']) && is_string($e['severity'])) {
                    $name .= ' (' . $e['severity'] . ')';
                }
                return $name;
            }, $j);

            return implode(', ', array_filter($parts, fn ($x) => $x !== '')) ?: null;
        };

        $mapChild = fn ($c) => [
            'kt_id'             => (int) $c->id,
            'first_name'        => $c->first_name,
            'last_name'         => $c->last_name,
            'date_of_birth'     => $c->date_of_birth,
            'gender'            => $c->gender,
            'allergies'         => $decode($c->allergies ?? null),
            'dietary'           => $decode($c->dietary_restrictions ?? null),
            'medical_notes'     => $c->medical_notes,
            'enrollment_status' => $c->enrollment_status,
            'enrolled_at'       => $c->enrolled_at,
            'updated_at'        => $c->updated_at,
        ];

        $childCols = ['id', 'family_id', 'first_name', 'last_name', 'date_of_birth', 'gender',
            'allergies', 'dietary_restrictions', 'medical_notes', 'enrollment_status',
            'enrolled_at', 'updated_at'];

        // ── 1. Families created here, with their guardians and children ──────
        $famQ = DB::table('families')
            ->whereIn('centre_id', $centreIds)
            ->whereNull('external_source')          // no external origin => created here
            ->whereNull('deleted_at');
        if ($sinceSql) {
            // A family is "changed" if its OWN row changed, or if any of its children
            // did. Adding a child does not touch the family row, so filtering on
            // families.updated_at alone means the family syncs once and every child
            // added afterwards is invisible — in neither this list nor the orphan list
            // below, which only covers families that came FROM the consumer.
            $famQ->where(function ($q) use ($sinceSql) {
                $q->where('families.updated_at', '>=', $sinceSql)
                    ->orWhereExists(function ($w) use ($sinceSql) {
                        $w->select(DB::raw(1))->from('children')
                            ->whereColumn('children.family_id', 'families.id')
                            ->whereNull('children.deleted_at')
                            ->where('children.updated_at', '>=', $sinceSql);
                    });
            });
        }
        $families = $famQ->orderBy('updated_at')->limit(500)->get();
        $famIds = $families->pluck('id')->all();

        $kidsByFamily = $famIds
            ? DB::table('children')->whereIn('family_id', $famIds)->whereNull('deleted_at')
                ->get($childCols)->groupBy('family_id')
            : collect();

        $guardsByFamily = $famIds
            ? DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')
                ->whereIn('g.family_id', $famIds)->whereNull('u.deleted_at')
                ->get(['g.family_id', 'g.relationship', 'g.is_primary',
                       'u.first_name', 'u.last_name', 'u.email', 'u.phone'])
                ->groupBy('family_id')
            : collect();

        $famOut = $families->map(function ($f) use ($centres, $kidsByFamily, $guardsByFamily, $mapChild) {
            $centre = $centres->get($f->centre_id);

            return [
                'kt_id'              => (int) $f->id,
                'family_name'        => $f->family_name,
                'primary_email'      => $f->primary_email ?? null,
                'primary_phone'      => $f->primary_phone ?? null,
                'address_line1'      => $f->address_line1 ?? null,
                'city'               => $f->city ?? null,
                'province'           => $f->province ?? null,
                'postal_code'        => $f->postal_code ?? null,
                'centre_name'        => $centre->name ?? null,
                // The consumer maps its own provider from this, so a KiddieTrac centre
                // that itself has no external origin gives them nothing to match on —
                // said plainly here rather than silently omitted.
                'centre_external_id' => $centre->external_id ?? null,
                'created_at'         => $f->created_at,
                'updated_at'         => $f->updated_at,
                'guardians'          => ($guardsByFamily[$f->id] ?? collect())->map(fn ($g) => [
                    'first_name'   => $g->first_name,
                    'last_name'    => $g->last_name,
                    'email'        => $g->email,
                    'phone'        => $g->phone,
                    'relationship' => $g->relationship,
                    'is_primary'   => (bool) $g->is_primary,
                ])->values(),
                'children'           => ($kidsByFamily[$f->id] ?? collect())->map($mapChild)->values(),
            ];
        })->values();

        // ── 2. Children created here inside a family that came from elsewhere ─
        // A new sibling added in KiddieTrac to a family the consumer already owns. It
        // must attach to the existing parent, not create a second one — hence the
        // family's external id rather than its KiddieTrac id.
        $extFamilies = DB::table('families')->whereIn('centre_id', $centreIds)
            ->whereNotNull('external_id')->whereNull('deleted_at')
            ->get(['id', 'external_id', 'external_source'])->keyBy('id');

        $orphanOut = collect();
        if ($extFamilies->isNotEmpty()) {
            $kidQ = DB::table('children')
                ->whereIn('family_id', $extFamilies->keys()->all())
                ->whereNull('external_source')       // the CHILD was created here
                ->whereNull('deleted_at');
            if ($sinceSql) {
                $kidQ->where('updated_at', '>=', $sinceSql);
            }
            $orphanOut = $kidQ->orderBy('updated_at')->limit(500)->get($childCols)
                ->map(function ($c) use ($mapChild, $extFamilies) {
                    $row = $mapChild($c);
                    $fam = $extFamilies->get($c->family_id);
                    $row['family_external_id'] = $fam->external_id ?? null;
                    $row['family_external_source'] = $fam->external_source ?? null;

                    return $row;
                })->values();
        }

        /* ── 3. DE-ACTIVATIONS: things that have STOPPED here ──────────────────
           Until 2026-08-25 this feed only ever said what had been CREATED or CHANGED.
           A child withdrawn, a family de-enrolled or a provider closed simply stopped
           appearing, and "stopped appearing" is indistinguishable from "unchanged" to a
           poller — so iLearn kept them Active for ever. Departures have to be stated,
           not implied by absence.

           Only genuine endings are listed. A SUSPENDED family is deliberately excluded:
           a suspension is an explicitly reversible pause, and flipping the far end to
           Inactive and back would churn a record that has not actually ended. */
        $deactivations = ['children' => [], 'families' => [], 'centres' => []];

        $kidQ2 = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
            ->whereIn('f.centre_id', $centreIds)
            ->where(function ($q) {
                $q->where('ch.enrollment_status', 'withdrawn')->orWhereNotNull('ch.deleted_at');
            });
        if ($sinceSql) {
            $kidQ2->where('ch.updated_at', '>=', $sinceSql);
        }
        $deactivations['children'] = $kidQ2->orderBy('ch.updated_at')->limit(500)
            // Same omission as families had: a child pushed to us is known over there
            // as 'child-<their id>', never by our kt_id.
            ->get(['ch.id', 'ch.first_name', 'ch.last_name', 'ch.enrollment_status',
                   'ch.external_id', 'ch.external_source', 'ch.deleted_at', 'ch.updated_at'])
            ->map(fn ($c) => [
                'kt_id' => (int) $c->id,
                'name' => trim(($c->first_name ?? '').' '.($c->last_name ?? '')),
                'external_id' => $c->external_id,
                'external_source' => $c->external_source,
                'reason' => $c->deleted_at ? 'deleted' : 'withdrawn',
                'at' => $c->updated_at,
            ])->values();

        $famQ2 = DB::table('families')->whereIn('centre_id', $centreIds)->whereNotNull('deleted_at');
        if ($sinceSql) {
            $famQ2->where('updated_at', '>=', $sinceSql);
        }
        /* external_id / external_source, the same as centres already carry.

           Without them this list was only usable for families that ORIGINATED here —
           the consumer matches those by our kt_id. A family the source system pushed
           to us has no id of ours on its side; it knows the family as its own record
           ('parent-<their id>'), which is exactly the external_id sitting in this row.
           Omitting it meant the commonest case — iLearn de-enrolling a family iLearn
           itself created — arrived as an announcement nobody could act on. */
        $deactivations['families'] = $famQ2->orderBy('updated_at')->limit(500)
            ->get(['id', 'family_name', 'external_id', 'external_source', 'updated_at'])
            ->map(fn ($f) => [
                'kt_id' => (int) $f->id,
                'name' => $f->family_name,
                'external_id' => $f->external_id,
                'external_source' => $f->external_source,
                'reason' => 'de_enrolled',
                'at' => $f->updated_at,
            ])->values();

        $cenQ = DB::table('centres')->where('agency_id', $agencyId)->whereNotNull('deleted_at');
        if ($sinceSql) {
            $cenQ->where('updated_at', '>=', $sinceSql);
        }
        $deactivations['centres'] = $cenQ->orderBy('updated_at')->limit(200)
            ->get(['id', 'name', 'external_id', 'external_source', 'updated_at'])
            ->map(fn ($c) => [
                'kt_id' => (int) $c->id,
                'name' => $c->name,
                // How the consumer knows this provider, when it created it.
                'external_id' => $c->external_id,
                'external_source' => $c->external_source,
                'reason' => 'archived',
                'at' => $c->updated_at,
            ])->values();

        return response()->json([
            'ok'       => true,
            'since'    => $sinceSql,
            'families' => $famOut,
            'children' => $orphanOut,
            'deactivations' => $deactivations,
        ]);
    }

    /**
     * GET /integration/pull/users -- every person in this agency, for a consumer that keeps
     * its own people list (2026-10-19).
     *
     * Anthony: "create a sync back to the ilearn system with any new users added from
     * kiddietrac". pull/new already carries families created here, with the parents they
     * were created with -- but a parent added LATER to an existing family, and every member
     * of staff (educators, home visitors, directors, admins), never reached the far side.
     *
     * Returns the whole current list (it is small, and the consumer matches idempotently, so
     * a full read every run cannot drift), plus `deactivations`: staff who USED to be here
     * and are not any more -- stated, never implied by absence (the lesson of 2026-08-25).
     *
     * Each person carries `staff` (their roles and the centres they work at, with each
     * centre's external id so the consumer can name its own provider) and `guardian_of`
     * (each family, with the family's external id when the consumer created it -- so a new
     * parent attaches to the record it already holds instead of inventing a second family).
     * Service accounts, including the caller's own integration login, are never listed.
     * Scoped to the token's agency like everything else here.
     */
    public function pullUsers(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);

        $centres = DB::table('centres')->where('agency_id', $agencyId)
            ->get(['id', 'name', 'external_id', 'external_source', 'deleted_at'])->keyBy('id');
        $centreIds = $centres->keys()->all() ?: [0];
        /* OPEN CENTRES DECIDE WHAT IS CURRENT (2026-10-20). kt:leak-sweep (support ticket #158)
           found this feed naming closed centres #13 and #20: a provider whose centre had closed
           still held an "active" role there, so the feed told iLearn she was current staff at
           a closed centre. A role at a closed centre is not a current assignment, and a
           family at a closed centre is not attached here (pull/new already reports it). */
        $live = array_flip(\App\Support\Live::centreIds($agencyId));
        $liveIds = array_keys($live) ?: [0];
        $staffRoles = ['educator', 'home_visitor', 'centre_director', 'agency_admin'];
        $me = (int) $request->user()->id;

        $roleRows = DB::table('role_assignments as ra')
            ->whereIn('ra.role', array_merge($staffRoles, ['guardian']))
            ->where(function ($q) use ($agencyId, $centreIds) {
                $q->where('ra.agency_id', $agencyId)->orWhereIn('ra.centre_id', $centreIds);
            })
            ->get(['ra.user_id', 'ra.role', 'ra.centre_id', 'ra.active']);
        $userIds = $roleRows->pluck('user_id')->unique()->values()->all();

        $users = DB::table('users')->whereIn('id', $userIds ?: [0])
            ->get(['id', 'first_name', 'last_name', 'email', 'phone', 'status', 'deleted_at', 'created_at', 'updated_at'])
            ->keyBy('id');

        // The families each guardian belongs to, inside this agency only.
        $guardianRows = DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')
            ->whereIn('g.user_id', $userIds ?: [0])->whereIn('f.centre_id', $liveIds)->whereNull('f.deleted_at')
            ->get(['g.user_id', 'g.is_primary', 'g.relationship', 'f.id as family_id', 'f.family_name',
                   'f.external_id', 'f.external_source', 'f.centre_id'])
            ->groupBy('user_id');

        $out = [];
        $gone = [];
        foreach ($users as $u) {
            if ((int) $u->id === $me || \App\Support\ChatAudience::isServiceEmail((string) $u->email)) {
                continue;
            }
            $rows = $roleRows->where('user_id', $u->id);
            $activeAnywhere = $rows->filter(fn ($r) => (bool) $r->active);
            // Current = active AND agency-wide (no centre) or at a centre that is still open.
            $active = $activeAnywhere->filter(fn ($r) => ! $r->centre_id || isset($live[(int) $r->centre_id]));
            $label = trim(($u->first_name ?? '').' '.($u->last_name ?? ''));

            if ($u->deleted_at || $active->isEmpty()) {
                // Only staff are announced as leaving: a parent leaves with their family,
                // which pull/new already states.
                if ($rows->whereIn('role', $staffRoles)->isNotEmpty()) {
                    $gone[] = ['kt_user_id' => (int) $u->id, 'name' => $label, 'email' => $u->email,
                        'reason' => $u->deleted_at ? 'deleted' : ($activeAnywhere->isNotEmpty() ? 'centre_closed' : 'roles_ended'),
                        'at' => $u->updated_at];
                }
                continue;
            }

            $staff = $active->whereIn('role', $staffRoles);
            $guardianOf = ($guardianRows[$u->id] ?? collect())->map(function ($g) use ($centres) {
                $c = $centres->get($g->centre_id);

                return [
                    'family_kt_id' => (int) $g->family_id,
                    'family_name' => $g->family_name,
                    'family_external_id' => $g->external_id,
                    'family_external_source' => $g->external_source,
                    'centre_external_id' => $c->external_id ?? null,
                    'is_primary' => (bool) $g->is_primary,
                    'relationship' => $g->relationship,
                ];
            })->values();

            if ($staff->isEmpty() && $guardianOf->isEmpty()) {
                continue;   // a guardian role with no family in this agency: nothing to attach to
            }

            $out[] = [
                'kt_user_id' => (int) $u->id,
                'first_name' => $u->first_name,
                'last_name' => $u->last_name,
                'email' => $u->email,
                'phone' => $u->phone,
                'status' => $u->status,
                'roles' => $active->pluck('role')->unique()->values(),
                'staff' => $staff->isEmpty() ? null : [
                    'roles' => $staff->pluck('role')->unique()->values(),
                    'centres' => $staff->pluck('centre_id')->filter()->unique()->map(function ($cid) use ($centres) {
                        $c = $centres->get($cid);

                        return $c ? ['kt_id' => (int) $c->id, 'name' => $c->name, 'external_id' => $c->external_id,
                            'external_source' => $c->external_source] : null;
                    })->filter()->values(),
                ],
                'guardian_of' => $guardianOf,
                'created_at' => $u->created_at,
                'updated_at' => $u->updated_at,
            ];
        }

        return response()->json(['ok' => true, 'users' => $out, 'deactivations' => $gone]);
    }

    public function sync(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $this->assertAgencyAdmin($request, $agencyId);
        $source = $request->header('X-Integration-Source');

        $results = ['centres' => [], 'families' => [], 'guardians' => [], 'children' => [], 'invoices' => [], 'waitlist' => [], 'withdrawals' => []];
        // Order matters: enrol/upsert first, then withdraw — so a child re-pushed
        // as enrolled in the same batch isn't immediately undone by a stale withdrawal.
        // Invoices need their family to exist, so they run after families/guardians.
        // Waitlist is standalone (no family/child dependency).
        $map = ['centres' => 'upsertCentre', 'families' => 'upsertFamily', 'guardians' => 'upsertGuardian', 'children' => 'upsertChild', 'invoices' => 'upsertInvoice', 'waitlist' => 'upsertWaitlist', 'withdrawals' => 'deactivateChild'];
        foreach ($map as $key => $method) {
            foreach ((array) $request->input($key, []) as $row) {
                $sub = Request::create('/', 'POST', (array) $row);
                $sub->setUserResolver(fn () => $request->user());
                $sub->headers->set('X-Active-Agency-Id', (string) $agencyId);
                if ($source) {
                    $sub->headers->set('X-Integration-Source', $source);
                }
                try {
                    $results[$key][] = $this->{$method}($sub)->getData(true);
                } catch (\Throwable $e) {
                    $results[$key][] = ['ok' => false, 'external_id' => $row['external_id'] ?? null, 'error' => $e->getMessage()];
                }
            }
        }

        return response()->json(['ok' => true, 'agency_id' => $agencyId, 'results' => $results]);
    }

    /**
     * MAY AN INBOUND PUSH CREATE A HOUSEHOLD HERE? By default, no.
     *
     * KiddieTrac became the source of record for NEW families and children on
     * 2026-08-19 — they are pulled INTO the connected platform from here. That change
     * did not close the old door: the other side could still push a family, a child or
     * a parent login of its own, so both systems could invent the same household
     * independently, each believing it was the origin. One direction is a feed; two
     * directions of creation is a race.
     *
     * CREATION ONLY. A record KiddieTrac already knows keeps taking updates, so a
     * rename, a date of birth or a withdrawal raised on the other side still lands —
     * stopping those would break the reason the integration exists.
     *
     * Recorded when it declines, because a feed that silently drops records is
     * indistinguishable from a broken one, and the first question will be "did it
     * arrive". `integration.inbound_create_declined` in the audit log answers it.
     *
     * @return bool true when creation is permitted (config switch, default false)
     */
    private function inboundCreateAllowed(int $agencyId, string $source, string $entity, ?string $externalId, array $context = []): bool
    {
        if ((bool) config('integration.inbound_create', false)) {
            return true;
        }

        try {
            \App\Support\Audit::write([
                'user_id'     => optional(request()->user())->id,
                'agency_id'   => $agencyId,
                'action'      => 'integration.inbound_create_declined',
                'entity_type' => $entity,
                'entity_id'   => null,
                'payload'     => json_encode($context + [
                    'entity'      => $entity,
                    'source'      => $source,
                    'external_id' => $externalId,
                    'reason'      => 'KiddieTrac is the source of record for new providers, families, '
                        . 'children and parent logins. Inbound creation is closed; updates '
                        . 'to records that already exist still apply. '
                        . 'Set INTEGRATION_INBOUND_CREATE=true to reopen.',
                ]),
            ]);
        } catch (\Throwable $e) {
            // Never let the record of a refusal turn the refusal into an error.
        }

        return false;
    }

    /**
     * The answer a declined create returns.
     *
     * 200, not an error. The sender is a scheduled job doing what it was built to do,
     * and a 4xx would have it retry, alarm, or halt a batch that still has legitimate
     * updates in it. `created:false` with a reason is the honest, quiet answer: nothing
     * was written, nothing is wrong, stop sending this one.
     */
    private function declinedCreate(string $entity, ?string $externalId): JsonResponse
    {
        return response()->json([
            'ok'          => true,
            'entity'      => $entity,
            'created'     => false,
            'skipped'     => 'inbound_create_disabled',
            'external_id' => $externalId,
            'message'     => 'KiddieTrac is the source of record for new providers, families, children '
                . 'and parent logins. This record does not exist here and was not created; '
                . 'updates to existing records are still applied.',
        ], 200);
    }

    // ── helpers (mirror ImportController's agency scoping) ──────────────────
    private function source(Request $request): string
    {
        $raw = $request->header('X-Integration-Source') ?: $request->input('source', 'external');

        return Str::slug((string) $raw) ?: 'external';
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'centre';
        $slug = $base;
        $i = 1;
        while (Centre::where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$i);
        }

        return $slug;
    }

    private function resolveAgencyId(Request $request): int
    {
        $user = $request->user();
        $activeId = (int) $request->header('X-Active-Agency-Id');

        // The header is user-controlled. Honour it only for a platform_admin, or for
        // someone holding an active role in the agency named. Callers here also run
        // assertAgencyAdmin(), which catches this today -- but the rule holds in every
        // other resolver on the platform and should not be false in this one.
        if ($activeId) {
            $isPlatform = $user && DB::table('role_assignments')->where('user_id', $user->id)
                ->where('role', 'platform_admin')->where('active', true)->exists();
            $belongs = $user && DB::table('role_assignments')->where('user_id', $user->id)
                ->where('active', true)->where('agency_id', $activeId)->exists();
            if ($isPlatform || $belongs) {
                return $activeId;
            }
        }
        $first = DB::table('role_assignments')->where('user_id', $request->user()->id)
            ->where('active', true)->value('agency_id');
        abort_unless($first, 400, 'No active agency for this token.');

        return (int) $first;
    }

    private function assertAgencyAdmin(Request $request, int $agencyId): void
    {
        $u = $request->user();
        $isPlatform = DB::table('role_assignments')->where('user_id', $u->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();
        if ($isPlatform) {
            return;
        }
        $hasRole = DB::table('role_assignments')->where('user_id', $u->id)
            ->where('agency_id', $agencyId)->whereIn('role', ['agency_admin', 'centre_director', 'integration'])
            ->where('active', true)->exists();
        abort_unless($hasRole, 403, 'Token is not an agency_admin for this agency.');
    }
}
