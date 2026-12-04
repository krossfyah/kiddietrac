<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Services\AnthropicService;
use App\Support\AgencyTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DailyEventController extends Controller
{
    use ResolvesCentreContext;

    public function __construct(
        private readonly AnthropicService $ai = new AnthropicService()
    ) {}

    /** Exactly the daily_events.event_type ENUM. One list, so the two cannot drift. */
    public const EVENT_TYPES = [
        'meal', 'snack', 'bottle', 'nap_start', 'nap_end', 'diaper', 'bathroom',
        'activity', 'mood', 'note', 'incident', 'medication', 'sunscreen', 'outdoor', 'walk',
    ];

    /**
     * POST /provider/events/bulk — log the same thing for several children at once.
     *
     * Sunscreen before going out, the afternoon snack, everyone down for a nap: these are
     * one action about a whole room, and doing them one child at a time is the single
     * most repetitive thing an educator does in a day. Ten children meant ten dialogs.
     *
     * Every row is stamped with a shared `bulk_log_id` — the column has existed since the
     * table was created and nothing has ever written it. That makes a bulk entry
     * correctable and undoable as one thing later, rather than ten rows nobody can tell
     * were the same action.
     *
     * Children are guarded INDIVIDUALLY. A room is not a permission: the caller must be
     * able to reach each child, and one they cannot reach is reported rather than
     * silently dropped, so a partial save never looks like a complete one.
     */
    public function storeBulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'child_ids'   => ['required', 'array', 'min:1', 'max:60'],
            'child_ids.*' => ['integer'],
            'room_id'     => ['required', 'integer'],
            'event_type'  => ['required', 'in:'.implode(',', self::EVENT_TYPES)],
            'payload'     => ['nullable', 'array'],
            'occurred_at' => ['nullable', 'date'],
            'notes'       => ['nullable', 'string', 'max:1000'],
        ]);

        $user = $request->user();
        $ids = array_values(array_unique(array_map('intval', $data['child_ids'])));

        /* Children must actually be IN the room being logged. canAccessChildId alone is
           not enough: an agency admin can legitimately reach children right across their
           agency, so without this a room log could quietly pick up a child from another
           centre entirely. Caught in testing when a bulk log for one room accepted a
           child from a different agency the caller also administers. A room bulk-log is
           a statement about that room. */
        /* ...and only the children who are with THIS room today. A bulk log is a
           statement about a room on a day, so a child who is with another provider today
           is not part of it. */
        /* Enrolment AND status, not enrolment alone. A withdrawn child can still carry an
           open enrolment row (8 did, found 2026-08-30), and this is a write path — a
           room-wide log would have attached an entry to a child who had left. The roster
           endpoint has always checked both; this matches it. */
        $inRoom = DB::table('enrollments')
            ->join('children as chk', 'chk.id', '=', 'enrollments.child_id')
            ->whereIn('enrollments.child_id', $ids)
            ->where('enrollments.room_id', (int) $data['room_id'])
            ->whereNull('enrollments.end_date')
            ->where('chk.enrollment_status', 'enrolled')
            ->whereNull('chk.deleted_at')
            ->tap(fn ($q) => \App\Support\CareSchedule::constrain($q, 'enrollments'))
            ->pluck('enrollments.child_id')->map(fn ($v) => (int) $v)->all();

        $allowed = [];
        $refused = [];
        foreach ($ids as $cid) {
            // Staff only, room at a centre you work at (2026-11-05 leak sweep; see ktStaffForChild/ktRoomFitsChild).
            if (in_array($cid, $inRoom, true) && $this->canAccessChildId($user, $cid)
                && $this->ktStaffForChild($user, $cid) && $this->ktRoomFitsChild($user, (int) $data['room_id'], $cid)) {
                $allowed[] = $cid;
            } else {
                $refused[] = $cid;
            }
        }
        if (! $allowed) {
            return response()->json(['message' => 'None of those children are yours to log for.'], 403);
        }
        /* Signed in? (2026-11-04, Anthony: "children not signed in and logging a daily log etc" must be
           apparent.) Not a hard block - catching up after sign-out is real - but the educator is asked
           first, exactly as for care logs (App\Support\SignedInNow). */
        if (! $request->boolean('confirm_absent')) {
            $absent = \App\Support\SignedInNow::absentNames($allowed);
            if ($absent) return \App\Support\SignedInNow::refusal($absent);
        }

        $occurredAt = ! empty($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();
        $payload = json_encode($data['payload'] ?? [], JSON_THROW_ON_ERROR);

        // Groups the rows without needing a new table: the id of the first row written.
        $bulkId = null;
        $saved = [];

        try {
            DB::transaction(function () use ($allowed, $data, $occurredAt, $payload, $user, &$bulkId, &$saved) {
                foreach ($allowed as $cid) {
                    $row = [
                        'child_id' => $cid,
                        'room_id' => $data['room_id'],
                        'event_type' => $data['event_type'],
                        'occurred_at' => $occurredAt,
                        'payload' => $payload,
                        'notes' => $data['notes'] ?? null,
                        'recorded_by_id' => $user->id,
                        'voice_logged' => false,
                        'synced_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                    if ($bulkId !== null) { $row['bulk_log_id'] = $bulkId; }
                    $id = DB::table('daily_events')->insertGetId($row);
                    if ($bulkId === null) {
                        $bulkId = $id;
                        DB::table('daily_events')->where('id', $id)->update(['bulk_log_id' => $bulkId]);
                    }
                    $saved[] = $id;
                }
            });
        } catch (\Throwable $e) {
            \Log::error('daily_events bulk store failed', ['err' => $e->getMessage(), 'input' => $data]);

            return response()->json(['message' => 'Could not save these entries. Please try again.'], 422);
        }

        // Each logged child's own family is told straight away (App\Support\ChildMomentNotify).
        try {
            $items = [];
            foreach ($allowed as $cid) {
                $it = \App\Support\ChildMomentNotify::momentItem((int) $cid, (string) $data['event_type'], $data['notes'] ?? null, $data['payload'] ?? []);
                if ($it) $items[] = $it;
            }
            \App\Support\ChildMomentNotify::after($items);
        } catch (\Throwable $e) { /* telling the family must never fail the log */ }

        // Today's digest is stale for everyone who was logged. Best-effort, as in store().
        try {
            DB::table('ai_daily_digests')->whereIn('child_id', $allowed)
                ->whereDate('digest_date', $occurredAt->toDateString())->delete();
        } catch (\Throwable $e) { /* a stale digest is not worth failing the log for */ }

        return response()->json([
            'ok' => true,
            'bulk_log_id' => $bulkId,
            'saved' => count($saved),
            'event_ids' => $saved,
            'refused' => $refused,
            'message' => count($saved).' '.(count($saved) === 1 ? 'child' : 'children').' logged.',
        ], 201);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'child_id' => ['required', 'integer'],
            'room_id' => ['required', 'integer'],
            /* This list must match the daily_events.event_type ENUM exactly. It did not
               (2026-08-25): it allowed `milestone` and `medication_given`, neither of
               which exists in the column, so those logs passed validation and then died
               at the insert as "Could not save this entry"; and it REJECTED `sunscreen`,
               which the column has always accepted - so sunscreen could not be logged at
               all. Same shape as the phantom 'inactive' status: a value that is simply
               absent fails silently or confusingly. */
            'event_type' => ['required', 'in:'.implode(',', self::EVENT_TYPES)],
            'payload' => ['nullable', 'array'],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        // SECURITY (v22p94): only the child's centre staff (or guardian) may log.
        abort_unless($this->canAccessChildId($request->user(), (int) $data['child_id']), 403);
        /* Staff only, and the room must be this child's at a centre you work at (2026-11-05 leak sweep):
           room_id was written unchecked and a parent with any staff role could log for their own child. */
        abort_unless($this->ktStaffForChild($request->user(), (int) $data['child_id']), 403);
        if (! $this->ktRoomFitsChild($request->user(), (int) $data['room_id'], (int) $data['child_id'])) {
            return response()->json(['message' => 'That room is not one of this child\'s rooms at a centre you work at.'], 422);
        }
        // Signed in? Asked first, as for care logs and room logs (see storeBulk).
        if (! $request->boolean('confirm_absent')) {
            $absent = \App\Support\SignedInNow::absentNames([(int) $data['child_id']]);
            if ($absent) return \App\Support\SignedInNow::refusal($absent);
        }

        // The app sends ISO-8601 ("2026-08-10T15:50:00.000Z"); inserting that raw
        // string into a MySQL datetime column 500s (invalid format). Carbon
        // normalises it to 'Y-m-d H:i:s'. (Same trap already fixed in CareController.)
        $occurredAt = ! empty($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now();

        try {
            $eventId = DB::table('daily_events')->insertGetId([
                'child_id' => $data['child_id'],
                'room_id' => $data['room_id'],
                'event_type' => $data['event_type'],
                'occurred_at' => $occurredAt,
                'payload' => json_encode($data['payload'] ?? [], JSON_THROW_ON_ERROR),
                'notes' => $data['notes'] ?? null,
                'recorded_by_id' => $request->user()->id,
                'voice_logged' => false,
                'synced_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // Never leak a raw 500 to the educator mid-log — surface a clear message.
            \Log::error('daily_events store failed', ['err' => $e->getMessage(), 'input' => $data]);
            return response()->json(['message' => 'Could not save this entry. Please try again.'], 422);
        }

        // The child's family is told straight away (App\Support\ChildMomentNotify).
        try {
            $it = \App\Support\ChildMomentNotify::momentItem((int) $data['child_id'], (string) $data['event_type'], $data['notes'] ?? null, $data['payload'] ?? []);
            if ($it) \App\Support\ChildMomentNotify::after([$it]);
        } catch (\Throwable $e) { /* telling the family must never fail the log */ }

        // Invalidate today's digest since new info is available (best-effort).
        try {
            DB::table('ai_daily_digests')
                ->where('child_id', $data['child_id'])
                ->where('digest_date', \App\Support\AgencyTime::today())
                ->delete();
        } catch (\Throwable $e) { /* non-fatal */ }

        return response()->json([
            'event_id' => $eventId,
            'occurred_at' => $occurredAt->toIso8601String(),
        ], 201);
    }

    public function update(Request $request, int $eventId): JsonResponse
    {
        $event = DB::table('daily_events')->where('id', $eventId)->first();
        if (!$event) {
            return response()->json(['message' => 'Not found'], 404);
        }
        abort_unless($this->canAccessChildId($request->user(), (int) $event->child_id), 403);
        // Staff only (2026-11-05 leak sweep): canAccessChildId() also lets the child's parent through.
        abort_unless($this->ktStaffForChild($request->user(), (int) $event->child_id), 403);

        $data = $request->validate([
            'event_type' => ['in:meal,snack,nap_start,nap_end,diaper,bathroom,activity,mood,note,milestone,bottle,medication_given,outdoor'],
            'payload' => ['nullable', 'array'],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if (array_key_exists('payload', $data)) {
            $data['payload'] = json_encode($data['payload'] ?? [], JSON_THROW_ON_ERROR);
        }
        // Normalise an ISO occurred_at to MySQL datetime (see store()).
        if (! empty($data['occurred_at'])) {
            $data['occurred_at'] = Carbon::parse($data['occurred_at']);
        }

        try {
            DB::table('daily_events')->where('id', $eventId)->update([
                ...$data,
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            \Log::error('daily_events update failed', ['err' => $e->getMessage(), 'id' => $eventId]);
            return response()->json(['message' => 'Could not update this entry. Please try again.'], 422);
        }

        return response()->json(['message' => 'Updated']);
    }

    public function destroy(Request $request, int $eventId): JsonResponse
    {
        $event = DB::table('daily_events')->where('id', $eventId)->first();
        if (! $event) {
            return response()->json(['message' => 'Not found'], 404);
        }
        abort_unless($this->canAccessChildId($request->user(), (int) $event->child_id), 403);
        // Staff only (2026-11-05 leak sweep): canAccessChildId() also lets the child's parent through.
        abort_unless($this->ktStaffForChild($request->user(), (int) $event->child_id), 403);
        DB::table('daily_events')->where('id', $eventId)->delete();

        return response()->json(['message' => 'Deleted']);
    }

    public function timeline(Request $request, int $childId): JsonResponse
    {
        if (!DB::table('children')->where('id', $childId)->exists()) {
            return response()->json(['message' => 'Not found'], 404);
        }
        // SECURITY (v22p94): only the child's guardians/centre staff.
        abort_unless($this->canAccessChildId($request->user(), $childId), 403);

        $date = $request->input('date', \App\Support\AgencyTime::today());
        $tz = $this->tzForChild($childId);

        // v22p98: a "day" is the centre-LOCAL day, not the UTC day. whereDate()
        // compared the raw UTC date, so an evening-Eastern entry (stamped after
        // midnight UTC) filed under the next day and vanished from the correct
        // day's timeline. Build a UTC window from the centre's local midnight.
        $dayStart = Carbon::parse($date, $tz)->startOfDay();
        $startUtc = $dayStart->copy()->utc()->format('Y-m-d H:i:s');
        $endUtc   = $dayStart->copy()->addDay()->utc()->format('Y-m-d H:i:s');

        $events = DB::table('daily_events')
            ->where('child_id', $childId)
            ->whereNull('deleted_at')
            ->where('occurred_at', '>=', $startUtc)
            ->where('occurred_at', '<', $endUtc)
            ->orderBy('occurred_at')
            ->get();

        // v22p98: "Log a moment" writes daily_care_logs — a SEPARATE table from
        // daily_events. The parent timeline only ever read daily_events, so every
        // nappy/meal/nap/bottle an educator logged from "Log a moment" was
        // invisible to parents. Merge both, shaped like a daily_event, so the
        // parent sees the child's full day.
        $careEvents = DB::table('daily_care_logs')
            ->where('child_id', $childId)
            ->where('occurred_at', '>=', $startUtc)
            ->where('occurred_at', '<', $endUtc)
            ->orderBy('occurred_at')
            ->get()
            ->map(function ($r) {
                $lt = (string) $r->log_type;
                if (in_array($lt, ['meal', 'snack'], true)) {
                    $payload = ['meal' => ucfirst($lt), 'amount' => (string) ($r->details ?? '')];
                } elseif ($lt === 'diaper') {
                    $payload = ['type' => (string) ($r->details ?: 'changed')];
                } else {
                    $payload = $r->details ? ['detail' => (string) $r->details] : [];
                }
                $extra = [];
                if (!empty($r->amount_ml)) { $extra[] = $r->amount_ml . ' ml'; }
                if (!empty($r->amount_oz)) { $extra[] = $r->amount_oz . ' oz'; }
                $note = trim((string) ($r->notes ?? ''));
                if ($extra) { $note = trim($note . ($note !== '' ? ' · ' : '') . implode(' · ', $extra)); }
                return (object) [
                    'id'          => 'care-' . $r->id,
                    'event_type'  => $lt,
                    'occurred_at' => $r->occurred_at,
                    'payload'     => json_encode($payload),
                    'notes'       => $note !== '' ? $note : null,
                ];
            });

        $events = $events->concat($careEvents)->sortBy('occurred_at')->values();

        $checks = DB::table('check_events')
            ->where('child_id', $childId)
            ->where('occurred_at', '>=', $startUtc)
            ->where('occurred_at', '<', $endUtc)
            ->orderBy('occurred_at')
            ->get();

        return response()->json([
            'date' => $date,
            'events' => $events->map(fn ($e) => $this->formatEvent($e, $tz))->all(),
            'checks' => $checks->map(fn ($c) => [
                'type' => $c->event_type,
                'occurred_at' => $c->occurred_at,
                /* " (auto)" when the nightly job closed this, not a person.
                   check_events.recorded_by_id borrows a real educator's id because
                   the column is NOT NULL, so without this the row asserts that
                   somebody signed the child out when nobody did. */
                'time_display' => AgencyTime::fmt($c->occurred_at, $tz)
                    . \App\Support\SystemAction::label($c->notes ?? null),
                'automatic' => \App\Support\SystemAction::isAuto($c->notes ?? null),
                'automatic_reason' => \App\Support\SystemAction::explain($c->notes ?? null),
                'by' => $c->notes,
                'mood' => $c->mood_at_event,
            ])->all(),
        ]);
    }

    /** Display timezone (Eastern for Ontario) resolved from a child → family → centre → agency. */
    private function tzForChild(int $childId): string
    {
        $centreId = DB::table('children')
            ->join('families', 'families.id', '=', 'children.family_id')
            ->where('children.id', $childId)
            ->value('families.centre_id');
        return AgencyTime::tzForCentre($centreId ? (int) $centreId : null);
    }

    /**
     * GET /api/v1/parent/children/{child}/digest/{date}
     * Returns cached digest if available, else generates fresh.
     */
    public function digest(Request $request, int $childId, string $date): JsonResponse
    {
        // SECURITY (v22p94): only the child's guardians/centre staff.
        abort_unless($this->canAccessChildId($request->user(), $childId), 403);
        // 1. Check for existing cached digest
        $existing = DB::table('ai_daily_digests')
            ->where('child_id', $childId)
            ->where('digest_date', $date)
            ->first();

        if ($existing && !empty($existing->body)) {
            return response()->json([
                'body' => \App\Support\StoryPrivacy::scrub($existing->body, $childId),   // stories saved before 2026-12-02 too
                'generated_at' => $existing->generated_at,
                'cached' => true,
            ]);
        }

        // 1b. If the child was reported absent for this date, there's no day to
        //     summarise — write a warm little note about their day off instead.
        $absence = DB::table('child_absences')
            ->where('child_id', $childId)
            ->whereDate('absent_on', $date)
            ->first();
        if ($absence) {
            $c = DB::table('children')->where('id', $childId)->first();
            $name = $c ? (($c->preferred_name ?: $c->first_name) ?: 'Your child') : 'Your child';
            $reasonLine = [
                'sick'        => "was home unwell",
                'appointment' => "was away for an appointment",
                'holiday'     => "was away on holiday",
                'family'      => "had a family day",
                'other'       => "was away",
            ][$absence->reason] ?? "was away";
            $note = trim((string) ($absence->note ?? ''));
            $body = "{$name} {$reasonLine} today, so there isn't a daily story to share. "
                . ($note ? "You let us know: \"{$note}\". " : "")
                . "We hope {$name} is feeling good, and we can't wait to see them back at the centre! \u{1F49B}";
            return response()->json([
                'body' => $body,
                'generated_at' => now()->toIso8601String(),
                'absent' => true,
            ]);
        }

        // 2. Decide whether to generate. Only auto-generate if it's:
        //    - Today AND it's past 4 PM (most of the day has happened)
        //    - OR a past date (anything in the past should be available on demand)
        $isPastDate = Carbon::parse($date)->lt(\App\Support\AgencyTime::todayDate());
        $isLateToday = Carbon::parse($date)->isToday() && now()->hour >= 16;

        if (!$isPastDate && !$isLateToday) {
            return response()->json([
                'body' => null,
                'generated_at' => null,
                'message' => 'Digest will be ready after 4 PM today.',
            ]);
        }

        /* 3. Generate digest if we have an Anthropic key — and the AI did not just fail.

           A failure is not stored (only a success is cached below), so every visit to the
           day story called the AI again: one parent opening child 53's story on
           2026-09-30 made ten calls in an hour, each a 400 for an exhausted credit balance
           and each a log ERROR. After a failure the AI is left alone for 30 minutes and
           the templated story is served straight away. */
        $aiResting = \Illuminate\Support\Facades\Cache::has('ai-digest:resting');
        // Without the AI Bundle (2026-10-28) the day story is the templated one, as when the AI is unavailable.
        // + the family asked that AI is not used for their child (2026-12-04, App\Support\AiOptOut): the templated story.
        if (!$this->ai->isConfigured() || $aiResting || !\App\Support\AiBundle::forChild($childId) || \App\Support\AiOptOut::child($childId)) {
            return response()->json([
                'body' => $this->buildFallbackDigest($childId, $date),
                'generated_at' => now()->toIso8601String(),
                'fallback' => true,
            ]);
        }

        try {
            $context = $this->buildDigestContext($childId, $date);
            \App\Support\AiFresh::as('daily_digest', \App\Support\AiFresh::agencyFrom(['child_id' => $childId]));
            $body = $this->ai->generateDailyDigest($context);

            // Cache the result
            DB::table('ai_daily_digests')->insert([
                'child_id' => $childId,
                'digest_date' => $date,
                'body' => $body,
                'generated_at' => now(),
                'model_used' => config('services.anthropic.model'),   // the column is model_used: 'model' failed every insert once the AI had credit again (2026-10-28)
                'created_at' => now(),
            ]);

            return response()->json([
                'body' => $body,
                'generated_at' => now()->toIso8601String(),
                'cached' => false,
            ]);
        } catch (Throwable $e) {
            Log::error('Digest generation failed', [
                'child_id' => $childId,
                'date' => $date,
                'error' => $e->getMessage(),
            ]);
            // An opt-out refusal (AiOptOut::assertAllowed) is not the AI failing: it must not rest the AI for everyone.
            if (! str_starts_with((string) $e->getMessage(), 'ai_opt_out')) {
                try { \Illuminate\Support\Facades\Cache::put('ai-digest:resting', 1, now()->addMinutes(30)); } catch (Throwable $ignored) {}
            }

            // Graceful degradation — return a templated fallback
            return response()->json([
                'body' => $this->buildFallbackDigest($childId, $date),
                'generated_at' => now()->toIso8601String(),
                'fallback' => true,
            ]);
        }
    }

    /**
     * Build the structured context the AI uses to write the digest.
     */
    private function buildDigestContext(int $childId, string $date): array
    {
        $child = DB::table('children')->where('id', $childId)->first();
        // Today's provider, not whichever enrolment happens to sort first.
        $enrollment = DB::table('enrollments')
            ->where('child_id', $childId)
            ->whereNull('end_date')
            ->tap(fn ($q) => \App\Support\CareSchedule::constrain($q, 'enrollments'))
            ->first();
        $room = $enrollment
            ? DB::table('rooms')->where('id', $enrollment->room_id)->first()
            : null;

        // That day in the CHILD's agency, as instants — see AgencyTime::dayRange.
        [$dayFrom, $dayTo] = \App\Support\AgencyTime::dayRangeForChild($childId, $date);

        $events = DB::table('daily_events')
            ->where('child_id', $childId)
            ->where('occurred_at', '>=', $dayFrom)->where('occurred_at', '<', $dayTo)
            ->orderBy('occurred_at')
            ->get();

        $checks = DB::table('check_events')
            ->where('child_id', $childId)
            ->where('occurred_at', '>=', $dayFrom)->where('occurred_at', '<', $dayTo)
            ->orderBy('occurred_at')
            ->get();

        $tz = $this->tzForChild($childId);
        $formattedEvents = $events->map(function ($e) use ($tz) {
            $formatted = $this->formatEvent($e, $tz);
            return [
                'time' => $formatted['time_display'],
                'type' => $formatted['display']['title'],
                'detail' => $formatted['display']['detail'] ?: '(no detail)',
            ];
        })->all();

        $formattedChecks = $checks->map(fn ($c) => [
            'time' => AgencyTime::fmt($c->occurred_at, $tz),
            'type' => $c->event_type,
        ])->all();

        $age = Carbon::parse($child->date_of_birth);
        $months = (int) $age->diffInMonths(now());
        $years = intdiv($months, 12);
        $m = $months % 12;
        $ageHuman = $years > 0 ? "{$years} years {$m} months" : "{$months} months";

        return [
            'child_id' => $childId,   // StoryPrivacy: other children's names out, the agency's name in
            'child_name' => $child->preferred_name ?: $child->first_name,
            'age' => $ageHuman,
            'room' => $room?->name ?? 'their room',
            'events' => $formattedEvents,
            'checks' => $formattedChecks,
        ];
    }

    /**
     * Template-based fallback when AI isn't available.
     */
    /** Pull a human name/title out of a daily_events payload. */
    private function eventName($e): string
    {
        $p = is_string($e->payload ?? null) ? json_decode($e->payload, true) : ($e->payload ?? []);
        if (!is_array($p)) $p = [];
        return trim((string) ($p['name'] ?? $p['title'] ?? $p['description'] ?? ''));
    }

    /** The templated story, never naming another child (a shared group-photo caption can). */
    private function buildFallbackDigest(int $childId, string $date): string
    {
        return \App\Support\StoryPrivacy::scrub($this->buildFallbackDigestText($childId, $date), $childId);
    }

    private function buildFallbackDigestText(int $childId, string $date): string
    {
        $child = DB::table('children')->where('id', $childId)->first();
        $name = $child->preferred_name ?: $child->first_name;

        // That day in the CHILD's agency, as instants — see AgencyTime::dayRange.
        [$dayFrom, $dayTo] = \App\Support\AgencyTime::dayRangeForChild($childId, $date);

        $events = DB::table('daily_events')
            ->where('child_id', $childId)
            ->where('occurred_at', '>=', $dayFrom)->where('occurred_at', '<', $dayTo)
            ->orderBy('occurred_at')
            ->get();

        $checks = DB::table('check_events')
            ->where('child_id', $childId)
            ->where('occurred_at', '>=', $dayFrom)->where('occurred_at', '<', $dayTo)
            ->orderBy('occurred_at')
            ->get();

        // Deterministic per-day variety: the SAME day always reads the same, but
        // consecutive days pull different wording — so the story never feels
        // copy-pasted. Seeded by date+child, advanced with a small LCG.
        $seed = crc32($date.'#'.$childId);
        $pick = function (array $arr) use (&$seed) {
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
            return $arr[$seed % count($arr)];
        };

        $tz = $this->tzForChild($childId);
        // Visits, not first-in / last-out: the final sign-out only counts when the child is not back in (2026-11-05).
        $visits   = \App\Support\ChildVisits::pair($checks);
        $checkIn  = \App\Support\ChildVisits::firstIn($visits);
        $checkOut = \App\Support\ChildVisits::finalOut($visits);
        $inT  = $checkIn  ? AgencyTime::fmt($checkIn->occurred_at, $tz)  : null;
        $outT = $checkOut ? AgencyTime::fmt($checkOut->occurred_at, $tz) : null;

        if ($events->isEmpty() && !$checkIn) {
            return $pick([
                "{$name}'s day is still being written — check back a little later for the full story. \u{1F4D6}",
                "We're still capturing {$name}'s day. Pop back this afternoon for the full recap! \u{2728}",
                "{$name}'s story for today is still coming together — check back soon. \u{1F31F}",
            ]);
        }

        $meals      = $events->whereIn('event_type', ['meal', 'snack']);
        $napsCount  = $events->where('event_type', 'nap_end')->count();
        $activities = $events->where('event_type', 'activity');
        $diapers    = $events->whereIn('event_type', ['diaper', 'bathroom'])->count();
        $moodEvt    = $events->where('event_type', 'mood')->last();

        // Total sleep by pairing nap_start -> nap_end.
        $sleepMin = 0; $openStart = null;
        foreach ($events as $e) {
            if ($e->event_type === 'nap_start') {
                $openStart = Carbon::parse($e->occurred_at);
            } elseif ($e->event_type === 'nap_end' && $openStart) {
                $sleepMin += (int) $openStart->diffInMinutes(Carbon::parse($e->occurred_at));
                $openStart = null;
            }
        }

        $parts = [];
        $parts[] = $pick([
            "Here's how {$name}'s day unfolded:",
            "A little window into {$name}'s day:",
            "Here's what {$name} got up to today:",
            "{$name} had a full day \u{2014} here's the recap:",
            "Here's the story of {$name}'s day:",
        ]);

        if ($inT && count($visits) > 1) {
            // Signed in and out more than once: name each visit rather than one long day.
            $parts[] = 'They were with us ' . \App\Support\ChildVisits::text($visits, $tz, 'now') . '.';
        } elseif ($inT && $outT) {
            $parts[] = $pick([
                "They arrived at {$inT} and headed home at {$outT}.",
                "Signed in at {$inT} and signed out at {$outT}.",
                "Their day with us ran from {$inT} to {$outT}.",
            ]);
        } elseif ($inT) {
            $parts[] = $pick([
                "They arrived bright and ready at {$inT}.",
                "Check-in was at {$inT}.",
                "{$name} joined us at {$inT}.",
            ]);
        }

        if ($meals->count() > 0) {
            $mealNames = $meals->map(fn ($m) => $this->eventName($m))->filter()->take(3)->implode(', ');
            $mc = $meals->count();
            $parts[] = $mealNames
                ? $pick([
                    "At the table, {$name} enjoyed {$mealNames}.",
                    "Mealtimes included {$mealNames}.",
                    "On the menu for {$name}: {$mealNames}.",
                ])
                : $pick([
                    "{$name} had {$mc} meal".($mc === 1 ? '' : 's')." and snacks.",
                    "There ".($mc === 1 ? 'was' : 'were')." {$mc} meal or snack break".($mc === 1 ? '' : 's')." today.",
                ]);
        }

        if ($sleepMin > 0) {
            $h = intdiv($sleepMin, 60); $m = $sleepMin % 60;
            $dur = $h > 0 ? ($h.'h'.($m ? ' '.$m.'m' : '')) : ($m.' minutes');
            $parts[] = $pick([
                "{$name} rested for about {$dur}.",
                "Nap time added up to around {$dur} of sleep.",
                "They recharged with roughly {$dur} of rest.",
            ]);
        } elseif ($napsCount > 0) {
            $parts[] = $pick([
                "Nap time happened {$napsCount} time".($napsCount === 1 ? '' : 's').".",
                "{$name} settled down to rest {$napsCount} time".($napsCount === 1 ? '' : 's').".",
            ]);
        }

        if ($activities->isNotEmpty()) {
            $an = $activities->map(fn ($a) => $this->eventName($a))->filter()->take(3)->implode(', ');
            if ($an) {
                $parts[] = $pick([
                    "Fun moments included {$an}.",
                    "They dove into {$an}.",
                    "Highlights of the day: {$an}.",
                    "{$name} explored {$an}.",
                ]);
            }
        }

        if ($moodEvt) {
            $mood = $this->eventName($moodEvt);
            if ($mood !== '') {
                $parts[] = $pick([
                    "Overall mood: {$mood}.",
                    "{$name} seemed {$mood} today.",
                ]);
            }
        }

        if ($diapers > 0) {
            $parts[] = $pick([
                "We took care of {$diapers} diaper or bathroom break".($diapers === 1 ? '' : 's').".",
                "There ".($diapers === 1 ? 'was' : 'were')." {$diapers} diaper or bathroom check".($diapers === 1 ? '' : 's')." along the way.",
            ]);
        }

        $parts[] = $pick([
            "Ask {$name} about the best part of their day! \u{1F49B}",
            "Give {$name} a big hug from all of us! \u{1F917}",
            "We can't wait to see {$name} again tomorrow. \u{2728}",
            "Ask {$name} what made them smile today! \u{1F60A}",
            "See you next time \u{2014} give {$name} a squeeze from us! \u{1F31F}",
        ]);

        return implode(' ', $parts);
    }

    private function formatEvent(object $event, string $tz = 'America/Toronto'): array
    {
        $payload = is_string($event->payload)
            ? (json_decode($event->payload, true) ?? [])
            : ((array) ($event->payload ?? []));

        $display = match ($event->event_type) {
            'meal', 'snack' => [
                'title' => ucfirst($payload['meal'] ?? $event->event_type),
                'detail' => ($payload['amount'] ?? '').(!empty($payload['items']) ? ' · '.implode(', ', $payload['items']) : ''),
            ],
            'nap_start' => ['title' => 'Started nap', 'detail' => ''],
            'nap_end' => ['title' => 'Woke from nap', 'detail' => ''],
            'diaper' => ['title' => 'Diaper change', 'detail' => $payload['type'] ?? 'changed'],
            'activity' => [
                'title' => \App\Support\PlaySpark::activityTitle($payload),
                'detail' => \App\Support\PlaySpark::isRun($payload) ? \App\Support\PlaySpark::domainsText($payload)
                    : ($payload['domain'] ?? '').(!empty($payload['duration_min']) ? ' · '.$payload['duration_min'].' min' : ''),
            ],
            'mood' => ['title' => 'Mood: '.($payload['score'] ?? '—'), 'detail' => ''],
            // A media note carries kind=media from PhotoFeedController — give it a
            // warm, specific title instead of the bare word "Note".
            'note' => (($payload['kind'] ?? null) === 'media')
                ? [
                    'title' => (($payload['media_type'] ?? 'photo') === 'video')
                        ? 'A new video was shared'
                        : 'A new photo was shared',
                    'detail' => $payload['note'] ?? '',
                ]
                : ['title' => 'Note', 'detail' => $payload['note'] ?? ''],
            default => ['title' => str_replace('_', ' ', ucfirst($event->event_type)), 'detail' => ''],
        };

        return [
            'id' => $event->id,
            'type' => $event->event_type,
            'occurred_at' => $event->occurred_at,
            'time_display' => AgencyTime::fmt($event->occurred_at, $tz),
            'payload' => $payload,
            'notes' => $event->notes,
            'display' => $display,
        ];
    }

    /* A ROOM FOR THIS CHILD, AT A CENTRE YOU WORK AT (2026-11-05 leak sweep). room_id came from the
       request and was written unchecked, so an entry could be filed into another centre's or agency's
       room and show on that room's lists. The room must be at the child's centre or one the child is
       placed in, and the caller must be staff at the room's centre (authorizeCentreAccess: a staff role
       there, its agency's admin, a room there, or a platform admin switched into its agency). */
    private function ktRoomFitsChild($user, int $roomId, int $childId): bool
    {
        $roomCentre = (int) DB::table('rooms')->where('id', $roomId)->value('centre_id');
        if ($roomCentre <= 0 || ! $this->authorizeCentreAccess($user, $roomCentre)) return false;
        $child = DB::table('children')->where('id', $childId)->first(['family_id', 'primary_room_id']);
        if (! $child) return false;
        if ((int) DB::table('families')->where('id', $child->family_id)->value('centre_id') === $roomCentre) return true;
        if ((int) ($child->primary_room_id ?? 0) === $roomId) return true;
        return DB::table('enrollments')->where('child_id', $childId)->whereNull('end_date')->where('room_id', $roomId)->exists();
    }

    /* STAFF, NOT ONLY A PARENT (2026-11-05 leak sweep). canAccessChildId() also says yes to the child's
       own guardian, and these are staff writes: a parent who holds a staff role anywhere passed the route
       gate and could write them for their own child. Call AFTER canAccessChildId() has passed: someone who
       is not the child's guardian passed it as staff; a guardian passes here only if they are also staff
       at the child's centre (or the centre of one of its open placements). */
    private function ktStaffForChild($user, int $childId): bool
    {
        $child = DB::table('children')->where('id', $childId)->first(['family_id']);
        if (! $child) return false;
        $isGuardian = DB::table('guardians')->where('user_id', $user->id)->where('family_id', $child->family_id)->exists();
        if (! $isGuardian) return true;
        $centres = DB::table('enrollments as e')->join('rooms as r', 'r.id', '=', 'e.room_id')
            ->where('e.child_id', $childId)->whereNull('e.end_date')->pluck('r.centre_id')->all();
        $centres[] = DB::table('families')->where('id', $child->family_id)->value('centre_id');
        foreach (array_unique(array_filter(array_map('intval', $centres))) as $cid) {
            if ($this->authorizeCentreAccess($user, $cid)) return true;
        }
        return false;
    }
}
