<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\AgencyMailer;
use App\Services\AiDigestService;
use App\Services\EmailTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * End-of-day summary email to parents (2026-07-13).
 *
 * One email per child, to every guardian on that child's family: the AI story of
 * the day, the photos taken, sign-in/sign-out times, every care log, the day's
 * messages with the centre, and any announcements sent that day.
 *
 * "The day" is the AGENCY's day, not UTC. Everything is bucketed and displayed in
 * the agency's timezone — an entry logged at 8pm Toronto is stamped tomorrow in
 * UTC, and without this it would fall out of the day entirely.
 *
 * Usage:
 *   php artisan kiddietrac:parent-summary                      # today, every enrolled child
 *   php artisan kiddietrac:parent-summary --child=93           # one child
 *   php artisan kiddietrac:parent-summary --child=93 --to=me@x # test send to one address
 *   php artisan kiddietrac:parent-summary --date=2026-07-13 --dry-run
 */
class ParentDailySummaryCommand extends Command
{
    protected $signature = 'kiddietrac:parent-summary
        {--child= : Only this child id}
        {--date= : YYYY-MM-DD in the agency timezone (default: today)}
        {--to= : Send to this address instead of the guardians (for testing)}
        {--due : Scheduled mode: send each one only when due (App\Support\SummaryTiming), once a day}
        {--dry-run : Build it, print what would happen, send nothing}';

    protected $description = "Email each parent an end-of-day summary of their child's day";

    public function handle(AiDigestService $ai): int
    {
        $onlyChild = $this->option('child') ? (int) $this->option('child') : null;
        $override = $this->option('to');
        $dry = (bool) $this->option('dry-run');
        $due = (bool) $this->option('due');

        $children = DB::table('children as c')
            ->join('families as f', 'f.id', '=', 'c.family_id')
            ->join('centres as ce', 'ce.id', '=', 'f.centre_id')
            ->join('agencies as a', 'a.id', '=', 'ce.agency_id')
            // Open centre, family still with us (App\Support\Live, 2026-10-09).
            ->tap(fn ($q) => \App\Support\Live::centres(\App\Support\Live::families($q, 'f'), 'ce'))
            ->whereNull('c.deleted_at')
            ->when($onlyChild, fn ($q) => $q->where('c.id', $onlyChild))
            ->when(!$onlyChild, fn ($q) => $q->where('c.enrollment_status', 'enrolled'))
            ->select([
                'c.id', 'c.first_name', 'c.last_name', 'c.preferred_name', 'c.photo_url', 'c.family_id',
                /* Needed by refer(): without them every child falls to they/them no
                   matter what the record says. */
                'c.pronouns', 'c.gender',
                // The "Good to know" schedule panel (remindersBlock) shows the usual times.
                'c.expected_dropoff_time', 'c.expected_pickup_time',
                'ce.id as centre_id', 'ce.name as centre_name',
                'a.id as agency_id', 'a.name as agency_name', 'a.timezone as agency_tz',
            ])
            ->get();

        if ($children->isEmpty()) {
            $this->warn('No children matched.');
            return self::SUCCESS;
        }

        $sent = 0;
        foreach ($children as $child) {
            // To the family: a home named after its provider reads "Amna's home child care", and "mention it to Amna"
            // (FamilyFacingName, 2026-11-27). Never the provider's full name as the organisation.
            $child->centre_who = \App\Support\FamilyFacingName::who((int) $child->centre_id ?: null, (string) $child->centre_name);
            $child->centre_name = \App\Support\FamilyFacingName::place((int) $child->centre_id ?: null, (string) $child->centre_name);
            // A LIVE agency gets no summary while we are testing.
            if (\App\Support\Suppression::isAgency((int) $child->agency_id)) {
                continue;
            }
            if (\App\Support\TestAgency::isAgency((int) $child->agency_id)) {
                continue;   // test agency: no AI summary, nothing sent (2026-11-24)
            }
            if (! \App\Support\Suppression::summariesEnabled((int) $child->agency_id)) {
                continue;   // the agency's Summaries switch is off
            }

            $tz = $child->agency_tz ?: 'America/Toronto';
            $date = $this->option('date')
                ? Carbon::parse((string) $this->option('date'), $tz)
                : Carbon::now($tz);

            /* SCHEDULED MODE (2026-10-29, App\Support\SummaryTiming): an hour (the agency's
               setting) after the child's last check-out, or the agency's fallback time if nobody
               checked them out - and claimed first, so it can only ever go once a day. */
            if ($due) {
                if (\App\Support\SummaryTiming::sent('parent', (int) $child->id, $date->toDateString())) continue;
                if (! \App\Support\SummaryTiming::parentDue((int) $child->id, (int) $child->agency_id, $tz, $date)) continue;
                if (! $dry && ! $override && ! \App\Support\SummaryTiming::claim('parent', (int) $child->id, $date->toDateString(), 'due')) continue;
            }

            // Only email on the provider's OPERATING days — Mon–Fri by default (or the
            // centre's configured schedule), evaluated in the AGENCY's timezone. A
            // weekend / non-operating day gets NO email (parents shouldn't get a daily
            // summary for a day the centre was never open). EXCEPTION: if the centre
            // was CLOSED on a day it SHOULD have been open (a closure/holiday), we
            // still send — with a clear "closed today" banner — so nobody's left
            // wondering why there's no activity.
            $open = $this->openStatus((int) $child->centre_id, $date);
            if (!$open['is_open_day']) {
                $this->line("· {$child->first_name}: {$date->format('D')} is not an operating day, skipping");
                continue;
            }

            $day = $this->collect($child, $date, $tz, $ai);
            $day['closed_today'] = $open['is_closed'];
            $day['closure_reason'] = $open['closure_reason'] ?? null;

            /* NOTHING LOGGED → NO EMAIL. No exception for a closure.

               This used to read `!$open['is_closed'] && !$day['has_anything']` — an
               exception that re-enabled the email precisely when the centre was SHUT,
               so that parents "know why". On Labour Day 2026 that sent 20 per-child
               recaps for a day with zero attendance, to families who had already been
               told twice: closures:remind announces a holiday on the last WORKING day
               before it, and announceClosure() mails the moment one is added.

               `has_anything` is made only of CHILD-SPECIFIC facts (check-in, logs,
               photos, messages, awards, late pickup, digest), so dropping the exception
               also answers the second half of the report — a child who was not scheduled
               that day has nothing logged either, and no longer gets a write-up from a
               provider who did not have them.

               The case the exception was built for still works: if anything WAS logged
               on a closed day, has_anything is true, the email sends, and the "closed
               today" banner still explains itself. (Anthony, 2026-09-07) */
            if (!$override && !$day['has_anything']) {
                $why = $open['is_closed'] ? 'centre closed, nothing logged' : 'nothing logged';
                $this->line("· {$child->first_name}: {$why}, skipping");
                continue;
            }

            $html = $this->buildHtml($child, $day, $tz);
            // The year matters: these emails get filed, searched and looked back on
            // months later, and "Mon 13 Jul" alone is ambiguous in an inbox.
            $subject = ($child->preferred_name ?: $child->first_name) . "'s day — " . $date->format('D j M Y');

            $recipients = $override
                ? [(object) ['email' => $override, 'name' => 'Test recipient']]
                : $this->guardians((int) $child->family_id);

            if (!$recipients) {
                $this->line("· {$child->first_name}: no guardian email, skipping");
                continue;
            }

            // A hand-run (not --due, not a test address) takes the same one-a-day slot.
            if (! $due && ! $override && ! $dry
                && ! \App\Support\SummaryTiming::claim('parent', (int) $child->id, $date->toDateString(), 'run')) {
                $this->line("· {$child->first_name}: already sent today, skipping");
                continue;
            }
            foreach ($recipients as $g) {
                if ($dry) {
                    $this->info("[dry-run] would send \"{$subject}\" to {$g->email} ("
                        . count($day['photos']) . ' photos, ' . count($day['logs']) . ' logs, '
                        . count($day['messages']) . ' messages)');
                    continue;
                }
                $this->send((int) $child->agency_id, (string) $g->email, (string) $g->name, $subject, $html);
                $sent++;
                $this->info("✓ {$subject} → {$g->email}");
            }
        }

        $this->info("Done. {$sent} email(s) queued.");
        return self::SUCCESS;
    }

    /**
     * Is the centre supposed to be OPEN on this date, and was it closed anyway?
     * Operating days default to Mon–Fri; a centre can override via
     * settings.operating_days (iso day numbers 1–7 or day-name prefixes). A
     * centre_closures row covering the date marks it closed.
     *
     * @return array{is_open_day:bool,is_closed:bool,closure_reason:?string}
     */
    private function openStatus(int $centreId, Carbon $date): array
    {
        // The rule now lives in App\Support\Closures so the educator summary can use the
        // same one. It was private here, which is exactly why that command never had it and
        // wrote up weekends for centres that are shut on them.
        $isOpenDay = \App\Support\Closures::isOperatingDay((int) $centreId, $date->toDateString());

        $isClosed = false; $reason = null;
        if ($isOpenDay) {
            try {
                $d = $date->toDateString();
                // Was: closure_date <= d AND (end_date IS NULL OR end_date >= d). A
                // single-day closure has a null end_date, so the second branch stayed
                // true for every later date and this reported the centre closed forever
                // after its first holiday. Centre 16 has been "closed" since 13 July.
                // App\Support\Closures is the shared version of this rule.
                $cl = \App\Support\Closures::forDate((int) $centreId, $d);
                if ($cl) { $isClosed = true; $reason = $cl->reason ?: ($cl->closure_type ?: 'Closed'); }
            } catch (\Throwable $e) {}
        }
        return ['is_open_day' => $isOpenDay, 'is_closed' => $isClosed, 'closure_reason' => $reason];
    }

    /** Everything that happened to this child on this day, in the agency's timezone. */
    private function collect($child, Carbon $date, string $tz, AiDigestService $ai): array
    {
        // The window is the agency's day, converted to the UTC the DB stores.
        $start = $date->copy()->startOfDay()->utc();
        $end = $date->copy()->endOfDay()->utc();
        $ymd = $date->format('Y-m-d');

        // Sign in / out
        // WHO signed the child in and out matters — for the parent's peace of mind
        // and for the centre's compliance record.
        $events = DB::table('check_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.by_user_id')
            ->where('e.child_id', $child->id)
            ->whereBetween('e.occurred_at', [$start, $end])
            ->orderBy('e.occurred_at')
            ->get([
                'e.event_type', 'e.occurred_at', 'e.notes',
                DB::raw("NULLIF(TRIM(COALESCE(u.first_name,'')),'') as by_name"),   // staff: first name only in email
            ]);
        /* VISITS, not first-in / last-out (2026-11-05). A child signed out at 10 and
           back at 1 had one long day drawn over the gap, and a child who came back
           after an earlier sign-out read as gone home. $checkOut is the FINAL
           sign-out only: null while the child is back in. */
        $visits = \App\Support\ChildVisits::pair($events);
        $checkIn = \App\Support\ChildVisits::firstIn($visits);
        $checkOut = \App\Support\ChildVisits::finalOut($visits);

        // Care logs — BOTH tables (the roster quick-log writes daily_events, the
        // "log a moment" screen writes daily_care_logs).
        $careLogs = DB::table('daily_care_logs')
            ->where('child_id', $child->id)
            ->whereBetween('occurred_at', [$start, $end])
            ->get(['log_type', 'occurred_at', 'details', 'notes'])
            ->map(fn ($r) => (object) [
                'type' => $r->log_type, 'at' => $r->occurred_at,
                'detail' => $r->details, 'note' => $r->notes,
            ]);

        $eventLogs = DB::table('daily_events')
            ->where('child_id', $child->id)
            ->whereNull('deleted_at')
            ->whereBetween('occurred_at', [$start, $end])
            // 'outdoor' was missing, so outdoor-play moments never reached a parent at
            // all. 'walk' is deliberately absent: it has its own section with a map, and
            // listing it here as well would show every walk twice.
            ->whereIn('event_type', ['diaper', 'bathroom', 'nap', 'meal', 'snack', 'bottle', 'sunscreen', 'mood', 'outdoor'])
            ->get(['event_type', 'occurred_at', 'payload', 'notes'])
            ->map(function ($r) {
                $detail = null;
                $p = json_decode((string) $r->payload, true);
                if (is_array($p)) {
                    $vals = array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', array_values($p)));
                    $detail = $vals ? implode(', ', $vals) : null;
                }
                return (object) ['type' => $r->event_type, 'at' => $r->occurred_at, 'detail' => $detail, 'note' => $r->notes];
            });

        $logs = $careLogs->concat($eventLogs)->sortBy('at')->values();

        // The absence record, if the family or the centre filed one. buildHtml has
        // read $day['absence'] since it was written, but nothing ever put it there —
        // so a family that told the centre WHY their child was away never saw that
        // reason acknowledged in the email. Dead code on one side, silence on the
        // other.
        $absence = DB::table('child_absences')
            ->where('child_id', $child->id)
            ->whereDate('absent_on', $date->toDateString())
            ->first();

        // Who actually looked after them today. Both care tables stamp
        // recorded_by_id; this reads the distinct authors so the email can show the
        // parent a face rather than an anonymous list of times.
        $educatorIds = collect()
            ->concat(DB::table('daily_care_logs')->where('child_id', $child->id)
                ->whereBetween('occurred_at', [$start, $end])->pluck('recorded_by_id'))
            ->concat(DB::table('daily_events')->where('child_id', $child->id)->whereNull('deleted_at')
                ->whereBetween('occurred_at', [$start, $end])->pluck('recorded_by_id'))
            ->filter()->unique()->values();
        $educators = $educatorIds->isEmpty() ? collect() : DB::table('users')
            ->whereIn('id', $educatorIds)->whereNull('deleted_at')
            ->get(['id', 'first_name', 'last_name', 'photo_url']);

        // Photos — child_ids is a JSON array on the photo row.
        $photos = DB::table('photos')
            ->where('centre_id', $child->centre_id)
            ->whereBetween('created_at', [$start, $end])
            ->whereNull('hidden_at')
            ->orderBy('created_at')
            ->get(['url', 'thumbnail_url', 'media_type', 'caption', 'taken_at', 'created_at', 'child_ids', 'hidden_at'])
            ->filter(function ($p) use ($child) {
                $ids = json_decode((string) $p->child_ids, true);
                return is_array($ids) && in_array((int) $child->id, array_map('intval', $ids), true);
            })
            ->values();
        // PHOTO CONSENT (2026-11-06): only what this family may see (App\Support\MediaConsent).
        $photos = \App\Support\MediaConsent::filter($photos, \App\Support\MediaConsent::familyChildren(
            [(int) DB::table('children')->where('id', $child->id)->value('family_id')]));

        // The day's messages on this child's conversation.
        $messages = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.sender_id')
            ->where('c.child_id', $child->id)
            ->whereNull('m.deleted_at')
            ->whereBetween('m.created_at', [$start, $end])
            ->orderBy('m.created_at')
            ->get([
                'm.body', 'm.created_at', 'm.is_system',
                DB::raw("COALESCE(NULLIF(TRIM(u.first_name),''),'Centre') as sender"),   // first name only in email
            ]);

        // Announcements sent to this child's centre (or agency) today.
        /* Only ones meant for families, and a marketing campaign's post only when it lists this family
           (2026-11-27, App\Support\CampaignNews): staff-only and waitlist-only posts were in every summary. */
        $famUsers = DB::table('guardians')->where('family_id', (int) ($child->family_id ?? 0))->whereNotNull('user_id')->pluck('user_id')->all();
        $announcements = DB::table('announcements')
            ->whereNotNull('sent_at')
            ->where(fn ($w) => \App\Support\CampaignNews::familyAudience($w))
            ->where(fn ($w) => \App\Support\CampaignNews::visibleToAny($w, $famUsers))
            ->where(function ($q) use ($child) {
                $q->where(fn ($w) => $w->where('scope_type', 'centre')->where('scope_id', $child->centre_id))
                  ->orWhere(fn ($w) => $w->where('scope_type', 'agency')->where('scope_id', $child->agency_id));
            })
            ->whereBetween('created_at', [$start, $end])
            ->orderBy('created_at')
            ->get(['title', 'body', 'created_at']);

        // Awards this child earned today — a highlight parents love to see. Keyed on
        // awarded_on (a date), not created_at, so a daily award shows on its own day.
        $awards = DB::table('child_awards as aw')
            ->leftJoin('users as u', 'u.id', '=', 'aw.awarded_by_id')
            ->where('aw.child_id', $child->id)
            ->whereDate('aw.awarded_on', $ymd)
            ->orderBy('aw.created_at')
            ->get([
                'aw.title', 'aw.badge', 'aw.period', 'aw.note', 'aw.created_at',
                DB::raw("NULLIF(TRIM(COALESCE(u.first_name,'')),'') as by_name"),   // staff: first name only in email
            ]);

        // A late pickup logged today (if any) — shown gently, with the fee if charged.
        $latePickup = DB::table('late_pickup_charges')
            ->where('child_id', $child->id)
            ->whereBetween('pickup_at', [$start, $end])
            ->orderByDesc('pickup_at')
            ->first(['pickup_at', 'close_time', 'minutes_late', 'fee_amount', 'notes']);

        // The note home: written by the AI from the WHOLE day (logs, photo
        // captions, messages, times), addressed to the parent. It sits at the top
        // of the email, above the detail — so it has to pull the day together,
        // not repeat the list underneath it.
        $digest = null;
        try {
            $anthropic = app(\App\Services\AnthropicService::class);
            // The AI note is an AI Bundle feature (2026-10-28); without it the email goes as it always did when the AI was unavailable.
            // + not for a child whose family turned AI off (2026-12-04, App\Support\AiOptOut): the email goes without the AI note.
            if ($anthropic->isConfigured() && \App\Support\AiBundle::on((int) $child->agency_id) && ! \App\Support\AiOptOut::child((int) $child->id)) {
                \App\Support\AiFresh::as('parent_summary', (int) $child->agency_id);   // console: name the agency for AiFresh
                $digest = $anthropic->generateParentSummary([
                    'child_id' => (int) $child->id,   // StoryPrivacy: other children's names out, the agency's name in
                    'child_name' => $child->preferred_name ?: $child->first_name,
                    'facts' => [
                        'date' => $date->format('l, j F Y'),
                        // Who cares for the child, as families know it: the agency for a home named after its provider
                        // (2026-12-02: "the Team at Natasha home child care"), never the educator's name.
                        'centre' => \App\Support\StoryPrivacy::org((int) $child->id),
                        'signed_in' => $checkIn ? Carbon::parse($checkIn->occurred_at)->timezone($tz)->format('g:i A') : null,
                        /* " (auto)" when the nightly job closed the day rather than
                           a person signing the child out. */
                        'signed_out' => $checkOut
                            ? Carbon::parse($checkOut->occurred_at)->timezone($tz)->format('g:i A')
                              . \App\Support\SystemAction::label($checkOut->notes ?? null)
                            : null,
                        // Every visit when there was more than one, so the note never reads as one unbroken day.
                        'visits' => count($visits) > 1 ? array_map(fn ($v) => [
                            'in' => $v['in'] ? Carbon::parse($v['in']->occurred_at)->timezone($tz)->format('g:i A') : null,
                            'out' => $v['out'] ? Carbon::parse($v['out']->occurred_at)->timezone($tz)->format('g:i A') : null,
                        ], $visits) : null,
                        'care_logs' => $logs->map(fn ($l) => [
                            'what' => $l->type,
                            'detail' => $l->detail,
                            'note' => $l->note,
                            'at' => Carbon::parse($l->at)->timezone($tz)->format('g:i A'),
                        ])->values()->all(),
                        'photo_captions' => $photos->pluck('caption')->filter()->values()->all(),
                        'photo_count' => $photos->count(),
                        // Who wrote, not what (2026-11-27, App\Support\ChatPrivacy): message text stays inside the app.
                        'messages_with_centre' => $messages->map(fn ($m) => [
                            'from' => $m->sender,
                        ])->values()->all(),
                        'centre_announcements' => $announcements->pluck('title')->values()->all(),
                        'awards' => $awards->map(fn ($a) => trim(($a->badge ? $a->badge . ' ' : '') . $a->title))->values()->all(),
                    ],
                ]);
            }
        } catch (\Throwable $e) {
            // Fall through — a missing note must never stop the summary going out.
        }

        // Fall back to the digest generated overnight, if the live call failed.
        if (!$digest) {
            $digest = DB::table('ai_daily_digests')
                ->where('child_id', $child->id)
                ->whereDate('digest_date', $ymd)
                ->value('body');
        }

        // Last resort: write the summary ourselves from the same facts. The AI is
        // better, but it costs money and it can be down — and a parent should never
        // get an email with an empty space where their child's day should be.
        if (!$digest) {
            $digest = $this->writeSummary($child, $checkIn, $checkOut, $logs, $photos, $messages, $tz, $visits);
        }
        // Whichever wrote it (the AI, the overnight story, the template): never another child's name.
        $digest = \App\Support\StoryPrivacy::scrub((string) $digest, (int) $child->id);

        // Walks the child was taken on today, with the route map if there is one.
        $walks = DB::table('daily_events')
            ->where('child_id', $child->id)
            ->where('event_type', 'walk')
            ->whereNull('deleted_at')
            ->whereBetween('occurred_at', [$start, $end])
            ->orderBy('occurred_at')
            ->get(['payload', 'notes', 'occurred_at'])
            ->map(function ($w) use ($child) {
                $p = json_decode((string) $w->payload, true) ?: [];
                $tripId = (int) ($p['trip_id'] ?? 0);
                $p['map_url'] = $tripId ? \App\Support\WalkMap::urlFor($tripId) : null;

                /* WHO WENT, AND THE WEATHER (2026-11-02, Anthony: "walk watch section with the children ... on the
                   outing ... their real display pic ... educators real display pic as well. Add some details about
                   the weather"). Other children are a COUNT only - never another family's name or face (Anthony's
                   choice, same rule as group photos, PhotoFeedController 2026-10-20). Educators: the walk's lead plus
                   everyone whose phone sent Walk Watch points on it. */
                $p['friends'] = 0;
                $p['educators'] = [];
                $p['weather'] = null;
                if ($tripId) {
                    try {
                        $p['friends'] = (int) DB::table('daily_events')
                            ->where('event_type', 'walk')->whereNull('deleted_at')
                            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.trip_id')) = ?", [(string) $tripId])
                            ->where('child_id', '!=', (int) $child->id)
                            ->distinct()->count('child_id');
                        $trip = DB::table('field_trips')->where('id', $tripId)->first(['staff_lead_id', 'agency_id']);
                        if ($trip && (int) $trip->agency_id === (int) $child->agency_id) {
                            $ids = DB::table('field_trip_pings')->where('field_trip_id', $tripId)->distinct()->pluck('user_id')
                                ->prepend($trip->staff_lead_id)->filter()->map(fn ($v) => (int) $v)->unique()->values();
                            $p['educators'] = $ids->isEmpty() ? [] : DB::table('users')->whereIn('id', $ids)->whereNull('deleted_at')
                                ->get(['id', 'first_name', 'preferred_name', 'photo_url'])
                                ->sortBy(fn ($u) => $ids->search((int) $u->id))->values()->all();
                        }
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Daily summary: walk people failed', ['trip' => $tripId, 'error' => $e->getMessage()]);
                    }
                    $p['weather'] = \App\Support\WalkWeather::forTrip($tripId);
                }

                return $p;
            })
            ->values();

        /* TODAY'S PLAY (2026-11-24, Anthony: Play Spark in the end-of-day email). This child's own Play Spark activities:
           the name, the learning areas in plain words and the "Try it at home" idea. Only the daily_events row, which is
           already the family's record of the day - never the draft observations, which stay private until an educator
           shares them. Shown whatever the agency's plan is now: it is what happened that day. */
        $plays = collect();
        try {
            $plays = DB::table('daily_events')
                ->where('child_id', $child->id)->where('event_type', 'activity')->whereNull('deleted_at')
                ->whereBetween('occurred_at', [$start, $end])
                ->where('payload', 'like', '%"play_spark_id"%')
                ->orderBy('occurred_at')
                ->get(['payload', 'occurred_at'])
                ->map(function ($r) {
                    $p = json_decode((string) $r->payload, true) ?: [];
                    return [
                        'title' => trim((string) ($p['title'] ?? '')),
                        'areas' => \App\Support\PlaySpark::domainsText($p),
                        'home' => trim((string) ($p['home_idea'] ?? '')),
                        // The end-result picture as a PNG (mail clients drop SVG); none yet = the block as before.
                        'pic' => ! empty($p['play_spark_id']) ? \App\Support\PlaySparkPicture::pngUrlForIdea((int) $p['play_spark_id']) : null,
                    ];
                })
                ->filter(fn ($p) => $p['title'] !== '')
                ->unique('title')
                ->values();
        } catch (\Throwable $e) {
            $plays = collect();   // never cost a family their summary
        }

        /* WHAT WAS ON THE MENU TODAY, with the food photos (2026-11-02, Anthony: the menu photos "also needs to show in
           the parent summary email as well"). Only a PUBLISHED week - a draft is staff-only - for this child's own
           centre, and only the agency-local day this email is about. */
        $menu = []; $menuNotes = null;
        try {
            $mw = DB::table('menu_weeks')->where('centre_id', $child->centre_id)
                ->whereDate('week_start', $date->copy()->startOfWeek(Carbon::MONDAY)->toDateString())
                ->where('status', 'published')->orderByDesc('id')->first();
            if ($mw) {
                $menu = DB::table('menu_items')->where('menu_week_id', $mw->id)
                    ->where('day_of_week', (int) $date->isoWeekday())
                    ->orderByRaw("FIELD(meal_type,'breakfast','morning_snack','lunch','afternoon_snack','dinner')")
                    ->get(['meal_type', 'name', 'description', 'allergens', 'image_url', 'image_source']);
                \App\Support\FoodPhotos::forDisplay($menu, (int) $child->agency_id);
                $menu = $menu->all();
                // The week's notes from the menu (2026-11-04: staff notes never reached families).
                $menuNotes = trim((string) ($mw->notes ?? '')) ?: null;
            }
        } catch (\Throwable $e) {
            $menu = [];   // a menu problem must never cost a family their summary
        }

        return [
            'date' => $date,
            'menu' => $menu,
            'menu_notes' => $menuNotes,
            'walks' => $walks,
            'plays' => $plays,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'visits' => $visits,
            'logs' => $logs,
            'photos' => $photos,
            'messages' => $messages,
            'announcements' => $announcements,
            'awards' => $awards,
            'late_pickup' => $latePickup,
            'educators' => $educators,
            'absence' => $absence,
            'digest' => $digest,
            /* DID ANYTHING ACTUALLY HAPPEN TO THIS CHILD TODAY?

               `$digest` used to be one of the terms, and that made this a tautology:
               $digest is SYNTHESISED, never absent — when the AI is unconfigured or
               fails, writeSummary() below composes prose from whatever facts exist, and
               on a day with no facts at all it still returns "Here is how <name>'s day
               went. ... See you tomorrow!". So has_anything was true for every child on
               every day, and the "empty day → don't email" guard this feeds has never
               once fired since it was written. Labour Day 2026 is what made it visible:
               nine centres closed, zero attendance, 20 emails.

               The digest is a RENDERING of the facts below, not a fact of its own.
               Judge the day by the facts. (Anthony, 2026-09-07) */
            'has_anything' => (bool) ($checkIn || $plays->count() || $logs->count() || $photos->count() || $messages->count() || $awards->count() || $latePickup),
        ];
    }

    /**
     * A written summary of the day, composed from the day's own facts.
     *
     * This is the fallback when the AI is unavailable. It is not an LLM — it
     * reads the logs and writes plain, specific sentences about what actually
     * happened: what they ate, how they slept, what the photos show, how the day
     * ran. It never claims anything the data doesn't say.
     */
    /** How to refer to this child. `children.pronouns` is authoritative when set;
     *  `gender` is consulted only when it actually states one. 'prefer_not_to_say' is an
     *  ANSWER, not a gap -- for those children (70 of 97 today) and for anyone with
     *  nothing recorded we use they/them and lead with their name. A first name is never
     *  used to infer this: that is precisely how every child came to be called "she". */
    private function refer($child): array
    {
        $p = strtolower(trim((string) ($child->pronouns ?? '')));
        if ($p === '') {
            $g = strtolower(trim((string) ($child->gender ?? '')));
            if ($g === 'female') { $p = 'she/her'; }
            elseif ($g === 'male') { $p = 'he/him'; }
        }
        if (str_starts_with($p, 'she')) { return ['she', 'her', 'her']; }
        if (str_starts_with($p, 'he')) { return ['he', 'him', 'his']; }

        return ['they', 'them', 'their'];
    }

    private function writeSummary($child, $checkIn, $checkOut, $logs, $photos, $messages, string $tz, array $visits = []): string
    {
        $name = $child->preferred_name ?: $child->first_name;
        [$sub, $obj, $pos] = $this->refer($child);
        $Sub = ucfirst($sub);
        $t = fn ($ts) => Carbon::parse($ts)->timezone($tz)->format('g:i A');

        $of = fn (string $type) => $logs->filter(fn ($l) => $l->type === $type)->values();
        // ->values() is REQUIRED: Collection::filter() preserves the original keys, so
        // if the first row's detail was blank the array came back without index 0 and
        // the `$m[0]` / `$d[0]` reads below threw "Undefined array key 0" — which
        // aborted the whole command, meaning those parents silently got NO daily email.
        $detailsOf = fn ($rows) => $rows->pluck('detail')->filter()->map(fn ($d) => mb_strtolower((string) $d))->values()->all();

        $meals = $of('meal')->concat($of('snack'));
        $naps = $of('nap');
        $bottles = $of('bottle');
        $nappies = $of('diaper')->concat($of('bathroom'));
        $moods = $of('mood');

        /* EVERY SENTENCE BELOW NAMES SOMETHING THAT WAS ACTUALLY RECORDED. There is no
           `else` anywhere in this method saying what did NOT happen: a missing row means
           nobody wrote one down, which is not the same as it not happening, and saying
           otherwise puts something in a parent's inbox that nobody observed. */

        // ── Opening: how the day ran ──
        $para1 = [];
        if ($checkIn && count($visits) > 1) {
            /* More than one visit: say each one in order, so a parent reads "left at
               10:15 AM and came back at 1:05 PM" instead of one unbroken day. */
            $bits = [];
            foreach ($visits as $i => $v) {
                if ($v['in']) $bits[] = ($i === 0 ? 'arrived at ' : 'came back at ') . $t($v['in']->occurred_at);
                if ($v['out'] && $i < count($visits) - 1) $bits[] = 'left at ' . $t($v['out']->occurred_at);
            }
            $last = end($visits);
            $para1[] = "{$name} " . $this->list($bits)
                . ($last['out']
                    ? (\App\Support\SystemAction::isAuto($last['out']->notes ?? null)
                        ? ', and the day was closed automatically at ' . $t($last['out']->occurred_at) . ' because no sign-out was recorded.'
                        : ', and went home at ' . $t($last['out']->occurred_at) . '.')
                    : ', and is still with us.');
        } elseif ($checkIn) {
            $para1[] = "{$name} arrived at " . $t($checkIn->occurred_at)
                . ($checkOut
                    ? (\App\Support\SystemAction::isAuto($checkOut->notes ?? null)
                        /* Never tell a parent their child "went home" when nobody
                           recorded a pickup — say what actually happened. */
                        ? ' and the day was closed automatically at ' . $t($checkOut->occurred_at)
                          . ' because no sign-out was recorded.'
                        : ' and went home at ' . $t($checkOut->occurred_at) . '.')
                    : ' and is still with us.');
        } else {
            /* No sign-in: there is no day to describe, so do not open as though there
               were. This email now only goes out at all because something WAS recorded,
               so say that plainly and let it stand on its own. */
            $para1[] = "We don't have a sign-in recorded for {$name} today, but here is what we have.";
        }
        if ($moods->count()) {
            $m = $detailsOf($moods);
            if ($m) {
                $para1[] = count($m) === 1
                    ? "{$Sub} seemed " . $m[0] . " today."
                    : ucfirst($pos) . " mood moved through " . $this->list($m) . " across the day.";
            }
        }

        // ── Middle: eating and sleeping — what parents actually ask about ──
        $para2 = [];
        if ($meals->count()) {
            $d = $detailsOf($meals);
            $para2[] = $d
                ? "At mealtimes {$sub} " . $this->list(array_unique($d)) . " (" . $meals->count() . ' '
                    . ($meals->count() === 1 ? 'sitting' : 'sittings') . ")."
                : "{$Sub} ate with the group " . $meals->count() . " times.";
            $notes = $meals->pluck('note')->filter()->values()->all();
            if ($notes) $para2[] = (string) $notes[0] . '.';
        }
        if ($bottles->count()) {
            $d = $detailsOf($bottles);
            $para2[] = $bottles->count() === 1
                ? "{$Sub} had a bottle" . ($d ? " and " . $d[0] : '') . "."
                : "{$Sub} had " . $bottles->count() . " bottles" . ($d ? " (" . $this->list(array_unique($d)) . ")" : '') . ".";
        }
        /* Naps are mentioned ONLY when one was logged. This carried an `else` reading
           "She didn't settle for a nap today", asserted whenever the nap list was empty
           — including for a child never signed in, on a day the centre was shut. */
        if ($naps->count()) {
            $d = $detailsOf($naps);
            $para2[] = $naps->count() === 1
                ? "{$Sub} napped at " . $t($naps[0]->at) . ($d ? " and " . $d[0] : '') . "."
                : "{$Sub} had " . $naps->count() . " naps" . ($d ? " (" . $this->list(array_unique($d)) . ")" : '') . ".";
            $notes = $naps->pluck('note')->filter()->values()->all();
            if ($notes) $para2[] = (string) $notes[0] . '.';
        }
        if ($nappies->count()) {
            $para2[] = "We changed {$obj} " . $nappies->count() . ' '
                . ($nappies->count() === 1 ? 'time' : 'times') . '.';
        }

        // ── Close: photos, messages, and a friendly line ──
        $para3 = [];
        $captions = $photos->pluck('caption')->filter()->values()->all();
        if ($captions) {
            $para3[] = "There are photos below — " . mb_strtolower(rtrim((string) $captions[0], '.'))
                . (count($captions) > 1 ? ", and more from the rest of the day." : ".");
        } elseif ($photos->count()) {
            $para3[] = "There " . ($photos->count() === 1 ? 'is a photo' : 'are ' . $photos->count() . ' photos') . " below.";
        }
        if ($messages->count()) {
            $para3[] = "Thank you for chatting with us today.";
        }
        /* Only when they were actually here — it reads as a taunt on a day nobody
           signed the child in. */
        if ($checkIn) {
            $para3[] = "See you tomorrow!";
        }

        /* Join only the paragraphs that HAVE something, so an empty middle section no
           longer leaves a blank gap down the middle of the email. */
        return implode("\n\n", array_filter([
            implode(' ', $para1),
            implode(' ', $para2),
            implode(' ', $para3),
        ], fn ($para) => trim($para) !== ''));
    }

    private function list(array $items): string
    {
        $items = array_values(array_filter($items));
        if (!$items) return '';
        if (count($items) === 1) return (string) $items[0];
        $last = array_pop($items);
        return implode(', ', $items) . ' and ' . $last;
    }

    private function guardians(int $familyId): array
    {
        return DB::table('guardians as g')
            ->join('users as u', 'u.id', '=', 'g.user_id')
            ->where('g.family_id', $familyId)
            ->whereNull('u.deleted_at')
            ->whereNotNull('u.email')
            // Skip anyone who has not accepted their invite. The mail layer already
            // refuses to deliver to them, but only AFTER the whole digest has been
            // built - AI story included - so the work was done and thrown away. On
            // iLearn that is 29 people generating roughly 400 discarded emails a
            // week. Excluding them here stops the work, not just the delivery.
            ->whereNotIn('u.status', ['invited', 'not_invited', 'deactivated', 'suspended'])
            ->get([
                'u.email',
                DB::raw("COALESCE(NULLIF(TRIM(CONCAT(u.first_name,' ',u.last_name)),''),'there') as name"),
            ])
            ->all();
    }

    private function send(int $agencyId, string $email, string $name, string $subject, string $html): void
    {
        dispatch(function () use ($agencyId, $email, $name, $subject, $html) {
            AgencyMailer::forAgency($agencyId)->html($html, function ($m) use ($email, $name, $subject, $agencyId) {
                // Engagement mail: withheld from anyone who has not accepted
                // their invite. Transactional mail carries no such tag.
                try { $m->getHeaders()->addTextHeader('X-KT-Engagement', '1'); } catch (\Throwable $e) {}
                // Say which agency this belongs to. Without it the mail layer falls
                // back to resolving a tenant from the recipient's ADDRESS, and an
                // address that exists in two agencies then resolves to whichever was
                // found first — which is how one agency's send was logged under
                // another's audit trail. A sender that knows its agency must say so.
                try { $m->getHeaders()->addTextHeader('X-KT-Agency-Id', (string) $agencyId); }
                catch (\Throwable $e) {}
                $m->to($email, $name)
                  ->from('noreply@kiddietrac.com', 'KiddieTrac')
                  ->replyTo('support@kiddietrac.com', 'Kiddietrac Support')
                  ->subject($subject);
            });
        })->onQueue('mail');

    }

    // ── The email ───────────────────────────────────────────────────────

    private function buildHtml($child, array $day, string $tz): string
    {
        $name = e($child->preferred_name ?: $child->first_name);
        $t = fn ($ts) => $ts ? Carbon::parse($ts)->timezone($tz)->format('g:i A') : '—';

        // Opening greeting + intro come from the agency-editable "parent-daily-summary"
        // template (Settings → Email templates, #77). Falls back to the original line
        // if anything goes wrong — a nightly email must never break over wording.
        // Decided HERE, before any wording is chosen. It was previously worked out
        // further down, which is why the cards and story could be suppressed while
        // the greeting still said "Here's how their day went".
        $countOf = static function ($v): int {
            if ($v === null) return 0;
            if (is_array($v)) return count($v);
            if ($v instanceof \Countable) return count($v);
            if (is_object($v) && method_exists($v, 'count')) return (int) $v->count();
            return $v ? 1 : 0;
        };
        $attended = !empty($day['check_in'])
            || $countOf($day['events'] ?? null) > 0
            || $countOf($day['care_logs'] ?? null) > 0
            || $countOf($day['logs'] ?? null) > 0
            || $countOf($day['photos'] ?? null) > 0;

        $greeting = '';
        // Varies by child and by day so a parent is not read the same sentence every
        // evening for a year. Only the DEFAULT varies — the agency-editable block below
        // overwrites it, and an agency's own wording is left exactly as written.
        $phraseSeed = \App\Support\Phrasing::seed((int) $child->id, $day['date']);
        $phraseVars = ['name' => '<strong>' . $name . '</strong>', 'centre' => e($child->centre_name)];
        $intro = \App\Support\Phrasing::pick($phraseSeed, \App\Support\Phrasing::PARENT_INTRO, $phraseVars);
        $signoff = '';
        try {
            $tplData = [
                'child_name'  => $name,
                'centre_name' => $child->centre_name,
                'agency_name' => $child->agency_name ?? '',
            ];
            $g = trim(\App\Support\EmailTemplates::block((int) $child->agency_id, 'parent-daily-summary', 'greeting', $tplData));
            $i = trim(\App\Support\EmailTemplates::block((int) $child->agency_id, 'parent-daily-summary', 'intro', $tplData));
            $s = trim(\App\Support\EmailTemplates::block((int) $child->agency_id, 'parent-daily-summary', 'signoff', $tplData));
            if ($g !== '') $greeting = $g;
            if ($i !== '') $intro = $i;
            if ($s !== '') $signoff = $s;
        } catch (\Throwable $e) { /* keep the safe defaults */ }

        // A day that did not happen gets wording that says so. Thanking a parent for
        // sharing a child who stayed home, under a heading promising the story of
        // their day, is the part that reads as though nobody checked.
        if (! $attended) {
            $absentVars = ['name' => e($name), 'centre' => e($child->centre_name)];
            $greeting = \App\Support\Phrasing::pick($phraseSeed, \App\Support\Phrasing::PARENT_ABSENT_GREETING, $absentVars);
            $intro = \App\Support\Phrasing::pick($phraseSeed, \App\Support\Phrasing::PARENT_ABSENT_INTRO, $absentVars);
            $signoff = \App\Support\Phrasing::pick($phraseSeed, \App\Support\Phrasing::PARENT_ABSENT_SIGNOFF, $absentVars);
        }

        $day['_signoff'] = $signoff;   // rendered near the foot, before the quote
        $body = ($greeting !== '' ? '<div style="font-size:19px;font-weight:800;color:#0B2545;margin:0 0 8px;">' . $greeting . '</div>' : '')
            . '<p style="margin:0 0 16px;font-size:15px;line-height:1.6;">' . $intro . '</p>';

        // Closed-today banner: the centre should have been open but was closed
        // (holiday / snow day / other closure). We send anyway so parents know why
        // there's no activity, rather than leaving them wondering.
        if (!empty($day['closed_today'])) {
            $reason = !empty($day['closure_reason']) ? (' — ' . e($day['closure_reason'])) : '';
            $body = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 16px;"><tr>'
                . '<td style="background:#FEF3C7;border:1px solid #FCD34D;--kt-edge:#F59E0B;border-radius:12px;padding:14px 16px;">'
                . '<div style="font-size:14.5px;font-weight:800;color:#92400E;">🚪 ' . e($child->centre_name) . ' was closed today' . $reason . '</div>'
                . '<div style="font-size:13px;color:#92400E;margin-top:3px;line-height:1.5;">There were no activities to report. Your normal daily update resumes on the next open day.</div>'
                . '</td></tr></table>' . $body;
        }

        // The child's face, above everything. On a phone this is what a parent sees
        // before they read a word, and it makes an email about their child look like
        // one — particularly in a family with more than one child in care.
        $body = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 14px;"><tr>'
            . '<td style="padding-right:11px;vertical-align:middle;">' . $this->avatarChip($name, $child->photo_url ?? null, 46) . '</td>'
            . '<td style="vertical-align:middle;">'
            .   '<div style="font-size:16px;font-weight:800;color:#0B2545;line-height:1.25;">' . $name . '</div>'
            .   '<div style="font-size:12.5px;color:#64748B;margin-top:1px;">' . e((string) $child->centre_name) . ' · ' . $day['date']->format('D, j M Y') . '</div>'
            . '</td></tr></table>' . $body;

        // $attended was established at the top, before the wording was chosen.

        if (! $attended) {
            // Say it once, clearly, at the top. If the family told us why, repeat it
            // back so they can see it was received.
            $why = '';
            if (!empty($day['absence'])) {
                $reason = trim((string) ($day['absence']->reason ?? ''));
                $why = $reason ? (' — reported as ' . e($reason)) : ' — reported absent';
            }
            // The heading and the intro above have ALREADY said that the child was
            // not in and that there is nothing to report. This box used to say both
            // again, so an absent-day email stated the same fact three times before
            // it said anything else. What is genuinely only here is the reason the
            // family gave and the line telling them how to correct a mistake, so
            // that is all that is left.
            $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 16px;"><tr>'
                . '<td style="background:#F8FAFC;border:1px solid #E2E8F0;--kt-edge:#94A3B8;border-radius:12px;padding:14px 16px;">'
                . ($why !== ''
                    ? '<div style="font-size:14.5px;font-weight:800;color:#334155;">' . ucfirst(ltrim($why, ' —')) . '.</div>'
                      . '<div style="font-size:13px;color:#475569;margin-top:3px;line-height:1.5;">'
                    : '<div style="font-size:13px;color:#475569;line-height:1.5;">')
                . 'If this is wrong, please let the centre know so we can correct the record.'
                . '</div></td></tr></table>';
        } else {
            // Sign in / out — with WHO did it, which is the part parents actually want
            // and the part a compliance audit asks for.
            $in = $day['check_in'] ? $t($day['check_in']->occurred_at) : 'Not signed in';
            // Only a child who ARRIVED can still be here. Without a sign-in this said
            // "Still at the centre" about a child who was never there.
            $out = $day['check_out']
                ? $t($day['check_out']->occurred_at)
                  . \App\Support\SystemAction::label($day['check_out']->notes ?? null)
                : ($day['check_in'] ? 'Still at the centre' : 'Not signed out');
            $inBy = $day['check_in']->by_name ?? null;
            $outBy = $day['check_out']->by_name ?? null;
            $body .= EmailTemplate::statRow(
                EmailTemplate::statTile('Signed in', $in, $inBy ? 'by ' . $inBy : '', '#16A34A'),
                EmailTemplate::statTile('Signed out', $out, $outBy ? 'by ' . $outBy : '', '#1F6080')
            );

            // Signed in and out more than once: list every visit under the tiles, so the
            // time away in the middle of the day is on the record the parent reads.
            $visits = $day['visits'] ?? [];
            if (count($visits) > 1) {
                $rows = '';
                foreach ($visits as $i => $v) {
                    $vin = $v['in'] ? $t($v['in']->occurred_at) . (($v['in']->by_name ?? null) ? ' <span style="color:#64748B;">by ' . e($v['in']->by_name) . '</span>' : '') : '—';
                    $vout = $v['out']
                        ? $t($v['out']->occurred_at) . e(\App\Support\SystemAction::label($v['out']->notes ?? null)) . (($v['out']->by_name ?? null) ? ' <span style="color:#64748B;">by ' . e($v['out']->by_name) . '</span>' : '')
                        : 'Still at the centre';
                    $rows .= '<tr><td style="padding:6px 0;border-top:' . ($i ? '1px solid #E2E8F0' : '0') . ';font-size:13px;font-weight:800;color:#334155;white-space:nowrap;vertical-align:top;">Visit ' . ($i + 1) . '</td>'
                        . '<td style="padding:6px 0 6px 12px;border-top:' . ($i ? '1px solid #E2E8F0' : '0') . ';font-size:13px;color:#334155;line-height:1.5;">In ' . $vin . '<br>Out ' . $vout . '</td></tr>';
                }
                $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F8FAFC;border:1px solid #E2E8F0;--kt-edge:#94A3B8;border-radius:12px;margin:4px 0 16px;">'
                    . '<tr><td style="padding:12px 16px;">'
                    . '<div style="font-size:12px;font-weight:800;letter-spacing:.6px;color:#475569;margin-bottom:4px;">SIGNED IN ' . count($visits) . ' TIMES TODAY</div>'
                    . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table>'
                    . '</td></tr></table>';
            }

            // "Still at the centre" on an evening email is not a status, it is a missed
            // sign-out — and a parent reading it at home knows that better than anyone.
            // Saying so, and saying who fixes it, turns a confusing line into an action.
            if ($day['check_in'] && ! $day['check_out']) {
                $body .= '<div style="background:#FEF3C7;border:1px solid #FDE68A;--kt-edge:#F59E0B;'
                    . 'border-radius:0 12px 12px 0;padding:13px 15px;margin:4px 0 16px;">'
                    . '<div style="font-size:14px;font-weight:800;color:#92400E;">No sign-out was recorded today</div>'
                    . '<div style="font-size:13px;color:#78350F;line-height:1.55;margin-top:3px;">'
                    . 'This is almost always a missed tap at pickup rather than anything to worry about. '
                    . 'Your centre has been told and will correct the record — mention it to them if it keeps happening.'
                    . '</div></div>';
            }
        }

        // Late pickup — a factual, non-scolding note. Shows minutes over and the fee
        // if one was charged, so the line item on the invoice is never a surprise.
        if (!empty($day['late_pickup'])) {
            $lp = $day['late_pickup'];
            $mins = (int) ($lp->minutes_late ?? 0);
            $fee = (float) ($lp->fee_amount ?? 0);
            $body .= '<div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:12px;padding:12px 14px;margin:14px 0;">'
                . '<div style="font-size:13.5px;font-weight:800;color:#9A3412;">🕒 Late pickup</div>'
                . '<div style="font-size:13px;color:#7C2D12;line-height:1.5;margin-top:3px;">'
                . 'Picked up at ' . $t($lp->pickup_at) . ($mins > 0 ? ' — ' . $mins . ' minute' . ($mins === 1 ? '' : 's') . ' after close' : '') . '.'
                . ($fee > 0 ? ' A late fee of $' . number_format($fee, 2) . ' has been added to your invoice.' : '')
                . '</div>'
                . ($lp->notes ? '<div style="font-size:12px;color:#9A3412;margin-top:4px;">' . e((string) $lp->notes) . '</div>' : '')
                . '</div>';
        }

        // The AI story — only for a day that happened. A narrative assembled from
        // no events still produces confident prose, and prose about a child who was
        // at home is worse than sending nothing.
        if ($attended && !empty($day['digest'])) {
            $body .= '<div style="background-color:#1F6080;background-image:linear-gradient(135deg,#1F6080,#2c7894);color:#fff;border-radius:14px;padding:18px;margin:18px 0;">'
                . '<div style="font-size:11px;font-weight:800;letter-spacing:1.2px;color:#a3d977;margin-bottom:7px;">✨ TODAY\'S STORY</div>'
                . '<div style="font-size:14.5px;line-height:1.6;">' . nl2br(e($day['digest'])) . '</div>'
                . '</div>';
        }

        // Where they went. A walk is the part of the day a parent most wants to picture,
        // so it gets the map rather than a line of text in among the nappy changes.
        if (! empty($day['walks']) && count($day['walks'])) {
            $body .= $this->section('🚶 ' . $name . ' went out today · Walk Watch');
            foreach ($day['walks'] as $w) {
                $where = trim((string) ($w['destination'] ?? '')) ?: 'A walk';
                $when = trim((string) ($w['started_at'] ?? '') . ' – ' . (string) ($w['ended_at'] ?? ''), ' –');
                $bits = [];
                if ($when !== '') { $bits[] = $when; }
                if (! empty($w['minutes'])) { $bits[] = (int) $w['minutes'] . ' min'; }
                if (! empty($w['distance_km'])) { $bits[] = rtrim(rtrim(number_format((float) $w['distance_km'], 2), '0'), '.') . ' km'; }

                $body .= '<div class="kt-panel" style="background:#F0F9FF;border:1px solid #BAE6FD;border-radius:12px;padding:13px 15px;margin-bottom:10px;">'
                    . '<div style="font-size:15px;font-weight:800;color:#0C4A6E;">' . e($where) . '</div>'
                    . ($bits ? '<div style="font-size:13px;color:#0369A1;margin-top:3px;">' . e(implode(' · ', $bits)) . '</div>' : '');

                // The weather where they walked (WalkWeather: Open-Meteo at the walk's first GPS point).
                if (! empty($w['weather'])) {
                    $body .= '<div class="kt-panel" style="font-size:13.5px;color:#0C4A6E;margin-top:8px;padding:7px 10px;background:#FFFFFF;'
                        . 'border:1px solid #E0F2FE;border-radius:9px;">' . e(\App\Support\WalkWeather::line($w['weather'])) . '</div>';
                }

                // Who went: their own child (real photo when there is one) + a count of friends, then the educators.
                $friends = (int) ($w['friends'] ?? 0);
                $body .= '<table role="presentation" cellpadding="0" cellspacing="0" style="margin-top:10px;border-collapse:collapse;"><tr>'
                    . '<td style="padding-right:10px;vertical-align:middle;">' . $this->avatarChip($name, $child->photo_url ?? null, 40) . '</td>'
                    . '<td style="vertical-align:middle;font-size:14px;color:#0C4A6E;"><b>' . $name . '</b>'
                    . ($friends > 0 ? ' + ' . $friends . ' ' . ($friends === 1 ? 'friend' : 'friends') : '') . '</td></tr></table>';
                if (! empty($w['educators'])) {
                    $body .= '<div style="font-size:11px;font-weight:800;letter-spacing:.6px;text-transform:uppercase;color:#0369A1;margin:10px 0 4px;">With</div>'
                        . '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>';
                    foreach ($w['educators'] as $ed) {
                        $edName = trim((string) (($ed->preferred_name ?? '') ?: $ed->first_name));
                        $body .= '<td style="padding:0 14px 0 0;vertical-align:middle;"><table role="presentation" cellpadding="0" cellspacing="0"><tr>'
                            . '<td style="padding-right:7px;vertical-align:middle;">' . $this->avatarChip($edName, $ed->photo_url ?? null, 32) . '</td>'
                            . '<td style="vertical-align:middle;font-size:13.5px;color:#0C4A6E;font-weight:700;">' . e($edName) . '</td>'
                            . '</tr></table></td>';
                    }
                    $body .= '</tr></table>';
                }

                // Raster, absolute URL, and a width — SVG and CID attachments render as
                // broken images in several mail clients.
                if (! empty($w['map_url'])) {
                    $body .= '<img src="' . e($w['map_url']) . '" width="560" alt="Map of the walk"'
                        . ' style="display:block;width:100%;max-width:560px;height:auto;border:0;'
                        . 'border-radius:10px;margin-top:10px;">';
                }

                $body .= '</div>';
            }
        }

        // Today's play · Play Spark (2026-11-24). The mark is a PNG: SVG does not render in several mail clients.
        if (! empty($day['plays']) && count($day['plays'])) {
            $mark = '<img src="https://app.kiddietrac.com/img/play-spark-email.png" width="20" height="20" alt=""'
                . ' style="display:inline-block;vertical-align:-5px;border:0;border-radius:5px;margin-right:6px;">';
            $body .= $this->section($mark . 'Today\'s play · Play Spark');
            foreach ($day['plays'] as $pl) {
                $body .= '<div class="kt-panel" style="background:#F5F3FF;border:1px solid #DDD6FE;border-radius:12px;padding:13px 15px;margin-bottom:10px;">'
                    . '<div class="kt-h" style="font-size:15px;font-weight:800;color:#1B2350;">' . e($pl['title']) . '</div>'
                    . ($pl['areas'] !== '' ? '<div style="font-size:13px;color:#5B21B6;margin-top:3px;">Learning: ' . e($pl['areas']) . '</div>' : '')
                    . (! empty($pl['pic']) ? '<img src="' . e($pl['pic']) . '" width="520" alt="The end result and the steps, drawn by Play Spark"'
                        . ' style="display:block;width:100%;max-width:520px;height:auto;border:1px solid #DDD6FE;border-radius:10px;margin-top:9px;background:#FFFFFF;">' : '')
                    . ($pl['home'] !== ''
                        ? '<div class="kt-panel" style="margin-top:9px;background:#FFFFFF;border:1px solid #EDE9FE;border-radius:9px;padding:8px 10px;'
                            . 'font-size:13.5px;line-height:1.5;color:#334155;"><b class="kt-h" style="color:#0F172A;">🏠 Try it at home:</b> ' . e($pl['home']) . '</div>'
                        : '')
                    . '</div>';
            }
        }

        // Awards earned today — a celebratory highlight. A gold card per award with
        // its badge, title, the educator who gave it, and any note.
        if (!empty($day['awards']) && count($day['awards'])) {
            $body .= $this->section('🏆 ' . $name . '\'s awards today');
            foreach ($day['awards'] as $a) {
                $badge = trim((string) ($a->badge ?? '')) ?: '🏆';
                $period = $a->period ? ucfirst((string) $a->period) . ' award' : 'Award';
                $body .= '<div style="background-color:#FEF7DC;background-image:linear-gradient(135deg,#FFFBEB,#FEF3C7);border:1px solid #FDE68A;border-radius:12px;padding:13px 15px;margin-bottom:8px;display:flex;gap:12px;align-items:flex-start;">'
                    . '<div style="font-size:30px;line-height:1;">' . e($badge) . '</div>'
                    . '<div>'
                    . '<div style="font-size:11px;font-weight:800;letter-spacing:.6px;color:#B45309;text-transform:uppercase;">' . e($period) . '</div>'
                    . '<div style="font-size:15px;font-weight:800;color:#78350F;margin-top:1px;">' . e((string) $a->title) . '</div>'
                    . ($a->note ? '<div style="font-size:13px;color:#92400E;line-height:1.5;margin-top:3px;">' . e((string) $a->note) . '</div>' : '')
                    . ($a->by_name ? '<div style="font-size:11.5px;color:#A16207;margin-top:4px;">— ' . e((string) $a->by_name) . '</div>' : '')
                    . '</div>'
                    . '</div>';
            }
        }

        // Photos & video
        if (count($day['photos'])) {
            $hasVideo = false;
            foreach ($day['photos'] as $p) { if (($p->media_type ?? '') === 'video') { $hasVideo = true; break; } }
            $body .= $this->section($hasVideo ? '📸 Photos & video from today' : '📸 Photos from today');
            $body .= '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;">';
            $i = 0;
            foreach ($day['photos'] as $p) {
                if ($i % 2 === 0) $body .= '<tr>';
                $isVideo = ($p->media_type ?? '') === 'video';
                if ($isVideo) {
                    // No email client plays an inline <video>, and a video row has no
                    // thumbnail to fall back on (PhotoFeedController stores NULL for
                    // clips, since there is no ffmpeg on the host to grab a frame).
                    // Rendering it as an <img> produced a broken image in the email,
                    // so a clip becomes a tappable card that opens it in the portal.
                    $body .= '<td style="width:50%;padding:4px;vertical-align:top;">'
                        . '<a href="' . e($this->portalPhotosUrl()) . '" style="text-decoration:none;">'
                        . '<div style="background:#0F172A;border-radius:10px;padding:26px 12px;text-align:center;color:#fff;">'
                        . '<div style="font-size:26px;line-height:1;">🎬</div>'
                        . '<div style="font-size:12.5px;font-weight:700;padding-top:7px;">Watch the video</div>'
                        . '<div style="font-size:11px;opacity:.75;padding-top:2px;">Opens in KiddieTrac</div>'
                        . '</div></a>'
                        . ($p->caption ? '<div style="font-size:11.5px;color:#64748B;padding:4px 2px;">' . e($p->caption) . '</div>' : '')
                        . '</td>';
                } else {
                    $src = $this->abs($p->thumbnail_url ?: $p->url);
                    $body .= '<td style="width:50%;padding:4px;vertical-align:top;">'
                        . '<a href="' . e($this->portalPhotosUrl()) . '" style="text-decoration:none;">'
                        . '<img src="' . e($src) . '" alt="Photo" style="width:100%;border-radius:10px;display:block;">'
                        . '</a>'
                        . ($p->caption ? '<div style="font-size:11.5px;color:#64748B;padding:4px 2px;">' . e($p->caption) . '</div>' : '')
                        . '</td>';
                }
                if ($i % 2 === 1) $body .= '</tr>';
                $i++;
            }
            if ($i % 2 === 1) $body .= '<td style="width:50%;"></td></tr>';
            $body .= '</table>';
            $body .= '<p style="margin:6px 2px 0;font-size:12.5px;color:#64748B;">'
                . '<a href="' . e($this->portalPhotosUrl()) . '" style="color:#0E7C90;font-weight:700;text-decoration:none;">'
                . 'See everything in Photos &amp; video &rarr;</a></p>';
        }

        // Care logs
        if (count($day['logs'])) {
            $icons = [
                'diaper' => '🧷', 'bathroom' => '🚽', 'nap' => '😴', 'meal' => '🍽️',
                'snack' => '🍎', 'bottle' => '🍼', 'sunscreen' => '☀️', 'mood' => '🙂',
                'medicine' => '💊', 'clothing' => '👕',
            ];
            $body .= $this->section('📝 Moments and care');
            $body .= '<table role="presentation" style="width:100%;border-collapse:collapse;">';
            foreach ($day['logs'] as $l) {
                $body .= '<tr>'
                    . '<td style="padding:8px 6px 8px 0;font-size:17px;width:26px;">' . ($icons[$l->type] ?? '•') . '</td>'
                    . '<td style="padding:8px 0;border-bottom:1px solid #F1F5F9;">'
                    . '<div style="font-size:14px;font-weight:700;color:#0F172A;">' . e(ucfirst($l->type))
                    . ($l->detail ? ' <span style="font-weight:400;color:#475569;">· ' . e($l->detail) . '</span>' : '') . '</div>'
                    . ($l->note ? '<div style="font-size:12.5px;color:#64748B;margin-top:1px;">' . e($l->note) . '</div>' : '')
                    . '</td>'
                    . '<td style="padding:8px 0;text-align:right;font-size:12px;color:#94A3B8;white-space:nowrap;">' . $t($l->at) . '</td>'
                    . '</tr>';
            }
            $body .= '</table>';
        }

        // Today's menu, with the dish photos (2026-11-02). Not on a day the child was away or the centre was shut.
        if ($attended && empty($day['closed_today']) && ! empty($day['menu'])) {
            $body .= $this->section('🍽️ On the menu today');
            $body .= '<table role="presentation" class="kt-panel" width="100%" cellpadding="0" cellspacing="0" '
                . 'style="width:100%;border-collapse:separate;background:#F8FAFC;border:1px solid #E7EDF3;border-radius:12px;">';
            $n = count($day['menu']); $i = 0;
            foreach ($day['menu'] as $mi) {
                $i++;
                $line = $i < $n ? 'border-bottom:1px solid #EDF2F7;' : '';
                $meal = ucwords(str_replace('_', ' ', (string) $mi->meal_type));
                $img = trim((string) ($mi->image_url ?? ''));
                if ($img !== '') {
                    $img = \App\Support\ProtectedMedia::isProtected($img)
                        ? (string) \App\Support\ProtectedMedia::signForEmail($img)
                        : $this->abs($img);
                }
                // Raster webp/jpg from our own host, absolute, with width/height attributes (Outlook ignores CSS sizes).
                $pic = $img !== ''
                    ? '<img src="' . e($img) . '" width="64" height="48" alt="' . e((string) $mi->name) . '"'
                      . ' style="display:block;width:64px;height:48px;border:0;border-radius:8px;object-fit:cover;background:#E2E8F0;">'
                    : '<div style="width:64px;height:48px;line-height:48px;text-align:center;font-size:22px;">🍽️</div>';
                $body .= '<tr>'
                    . '<td width="64" style="width:64px;padding:9px 0 9px 10px;vertical-align:middle;' . $line . '">' . $pic . '</td>'
                    . '<td style="padding:9px 12px;vertical-align:middle;' . $line . '">'
                    . '<div class="kt-muted" style="font-size:11px;font-weight:800;letter-spacing:.5px;text-transform:uppercase;color:#64748B;">' . e($meal) . '</div>'
                    . '<div class="kt-h" style="font-size:14px;font-weight:700;color:#0F172A;line-height:1.35;margin-top:1px;">' . e((string) $mi->name) . '</div>'
                    . (! empty($mi->description) ? '<div class="kt-muted" style="font-size:12.5px;color:#475569;line-height:1.45;margin-top:2px;">' . nl2br(e((string) $mi->description)) . '</div>' : '')
                    . (! empty($mi->allergens) ? '<div style="font-size:12px;color:#92400E;margin-top:2px;">⚠ ' . e((string) $mi->allergens) . '</div>' : '')
                    . '</td></tr>';
            }
            $body .= '</table>';
            if (! empty($day['menu_notes'])) {
                $body .= '<div class="kt-panel" style="margin-top:8px;background:#F8FAFC;border:1px solid #E7EDF3;border-radius:12px;padding:10px 12px;font-size:13px;line-height:1.5;color:#334155;">'
                    . '<b class="kt-h" style="color:#0F172A;">📝 Notes from the kitchen:</b> ' . nl2br(e((string) $day['menu_notes'])) . '</div>';
            }
        }

        // Messages
        /* Who wrote and when - never the words (2026-11-27, Anthony; App\Support\ChatPrivacy). An inbox is outside the
           app's sign-in, so the summary lists the day's messages and the app shows them. */
        if (count($day['messages'])) {
            $body .= $this->section('💬 Messages today');
            foreach ($day['messages'] as $m) {
                $body .= '<div style="background:#F8FAFC;--kt-edge:#159FB4;border-radius:8px;padding:9px 11px;margin-bottom:7px;">'
                    . '<div style="font-size:12.5px;color:#334155;font-weight:700;">' . e($m->sender) . ' <span style="color:#64748B;font-weight:400;">· ' . $t($m->created_at) . '</span></div>'
                    . '</div>';
            }
            $body .= '<div style="font-size:12px;color:#64748B;margin:0 0 8px;">For your privacy, messages are not shown in email. Open the app to read them.</div>';
        }

        // Announcements
        if (count($day['announcements'])) {
            $body .= $this->section('📢 From the centre');
            foreach ($day['announcements'] as $a) {
                $body .= '<div style="border:1px solid #E7EDF3;border-radius:10px;padding:11px 12px;margin-bottom:7px;">'
                    . '<div style="font-weight:800;font-size:14px;color:#0F172A;">' . e((string) $a->title) . '</div>'
                    . '<div style="font-size:13px;color:#475569;line-height:1.5;margin-top:3px;">'
                    . e(mb_substr(trim(strip_tags((string) $a->body)), 0, 300)) . '</div>'
                    . '<div style="font-size:11px;color:#94A3B8;margin-top:5px;">' . $t($a->created_at) . '</div>'
                    . '</div>';
            }
        }

        // Who looked after them. Shown only when somebody actually logged something,
        // so an absent day does not credit an educator with a day that did not happen.
        $eds = collect($day['educators'] ?? []);
        if ($attended && $eds->count()) {
            $chips = '';
            foreach ($eds->take(4) as $ed) {
                $edName = trim((string) $ed->first_name) ?: 'Your educator';   // no staff last names in email (2026-10-26 rule)
                $chips .= '<td style="padding:0 14px 0 0;vertical-align:middle;"><table role="presentation" cellpadding="0" cellspacing="0"><tr>'
                    . '<td style="padding-right:8px;vertical-align:middle;">' . $this->avatarChip($edName, $ed->photo_url ?? null, 34) . '</td>'
                    . '<td style="vertical-align:middle;font-size:13px;font-weight:700;color:#334155;white-space:nowrap;">' . e($edName) . '</td>'
                    . '</tr></table></td>';
            }
            $body .= '<div style="margin-top:18px;padding-top:14px;border-top:1px solid #EDF2F7;">'
                . '<div style="font-size:11px;font-weight:800;letter-spacing:1px;color:#94A3B8;text-transform:uppercase;margin-bottom:9px;">'
                . ($eds->count() === 1 ? 'Cared for today by' : 'Cared for today by') . '</div>'
                . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>' . $chips . '</tr></table></div>';
        }

        // One idea for tomorrow. Rotates by child and by date, so siblings do not get
        // the same line on the same evening and nobody reads it twice in three weeks.
        $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:18px 0 0;"><tr>'
            . '<td style="background:#F0F7FF;border:1px solid #D8E8F7;--kt-edge:#1F6FB2;border-radius:12px;padding:13px 15px;">'
            . '<div style="font-size:11px;font-weight:800;letter-spacing:1px;color:#1F6FB2;text-transform:uppercase;margin-bottom:4px;">Something to try tomorrow</div>'
            . '<div style="font-size:14px;color:#0F172A;line-height:1.55;">' . $this->tomorrowTip((int) $child->id, $day['date'], $name) . '</div>'
            . '</td></tr></table>';

        // If the day came back thin, say so plainly and point the parent at the people
        // who can fix it. Deliberately NOT shown on an absent or closed day: nothing
        // came back because the child was not there, and telling a parent to raise
        // that would be the software picking a fight on their behalf.
        $loggedCount = $countOf($day['logs'] ?? null) + $countOf($day['photos'] ?? null);
        if ($attended && empty($day['closed_today']) && $loggedCount < 3) {
            $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:12px 0 0;"><tr>'
                . '<td style="background:#FFFBEB;border:1px solid #FDE68A;border-radius:12px;padding:13px 15px;">'
                . '<div style="font-size:13.5px;color:#78350F;line-height:1.6;">'
                . 'There is not much detail in today\'s update. Some days are simply busy — but if you would '
                . 'like to hear more about how ' . $name . ' is getting on, do mention it to '
                . e((string) ($child->centre_who ?? $child->centre_name)) . ' next time you are in. They would rather know.'
                . '</div></td></tr></table>';
        }

        // Agency-editable sign-off line (from the parent-daily-summary template).
        if (! empty($day['_signoff'])) {
            $body .= '<div style="margin-top:18px;font-size:15px;color:#334155;line-height:1.6;">' . $day['_signoff'] . '</div>';
        }

        // What the room had PLANNED today, next to what actually happened. The rest of
        // this email is a record of the day; without the plan a parent sees the events
        // with none of the intent behind them. Renders nothing on a day with no plan.
        try {
            $lpRoom = isset($child->id) ? \App\Support\LessonPlans::roomForChild((int) $child->id) : null;
            $body .= \App\Support\LessonPlans::emailBlock(
                \App\Support\LessonPlans::forDate($lpRoom, (int) ($child->centre_id ?? 0), $day['date']->toDateString()),
                'parent'
            );
        } catch (\Throwable $e) {
            // A missing lesson plan must never cost a parent their daily summary.
            \Illuminate\Support\Facades\Log::warning('Daily summary: lesson plan block failed', ['error' => $e->getMessage()]);
        }

        try {
            $body .= $this->refundsBlock($child, $day['date']->copy());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Daily summary: refunds block failed', ['error' => $e->getMessage()]);
        }

        try {
            $body .= $this->remindersBlock($child, $day['date']->copy());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Daily summary: reminders block failed', ['error' => $e->getMessage()]);
        }

        /* ── The week ahead (2026-11-02, Anthony: "add 5 day forecast in the parent emails and let AI predict if
           they need to dress their kids appropriately going forward") ── WeatherForecast: the centre's next five
           days, then the AI Bundle's what-to-wear note (rule-based without it). */
        try {
            $fc = \App\Support\WeatherForecast::forCentre((int) ($child->centre_id ?? 0), $day['date']->copy());
            if ($fc) {
                $body .= $this->section('🌤️ The next 5 days' . (! empty($fc['area']) ? ' in ' . e($fc['area']) : ''));
                $body .= '<table role="presentation" class="kt-panel" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:separate;'
                    . 'background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;"><tr>';
                foreach ($fc['days'] as $d) {
                    $rain = $d['rain_pct'] !== null && $d['rain_pct'] >= 20 ? '💧 ' . $d['rain_pct'] . '%' : '&nbsp;';
                    $body .= '<td align="center" width="20%" style="width:20%;padding:10px 2px;text-align:center;vertical-align:top;">'
                        . '<div style="font-size:12px;font-weight:800;color:#334155;letter-spacing:.4px;">' . e($d['dow']) . '</div>'
                        . '<div style="font-size:24px;line-height:1.3;margin:2px 0;" title="' . e($d['summary']) . '">' . $d['emoji'] . '</div>'
                        . '<div style="font-size:14px;font-weight:800;color:#0F172A;">' . $d['hi'] . '°</div>'
                        . '<div style="font-size:12px;color:#64748B;">' . $d['lo'] . '°</div>'
                        . '<div style="font-size:11px;color:#0369A1;margin-top:3px;">' . $rain . '</div></td>';
                }
                $body .= '</tr></table>'
                    . '<div style="font-size:11px;color:#94A3B8;margin:4px 0 0;">Highs and lows in °' . e($fc['unit']) . '.</div>';
                $note = \App\Support\WeatherForecast::dressNote((int) $child->agency_id, (int) $child->centre_id, $fc);
                if ($note) {
                    $body .= $note['ai']
                        ? \App\Support\AiSummaries::box('WHAT TO WEAR THIS WEEK', $note['text'])
                        : '<div class="kt-panel" style="background:#F0F9FF;border:1px solid #BAE6FD;border-radius:12px;padding:12px 14px;margin:12px 0;">'
                            . '<div style="font-size:11px;font-weight:800;color:#0369A1;letter-spacing:.6px;margin-bottom:5px;">👕 WHAT TO WEAR THIS WEEK</div>'
                            . '<div style="font-size:14px;color:#1E293B;line-height:1.55;">' . e($note['text']) . '</div></div>';
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Daily summary: forecast block failed', ['error' => $e->getMessage()]);
        }

        /* ── "How was their day?" ─────────────────────────────────────────────
           A signed, login-free link to a four-question form. Asking a parent to sign
           in at 7pm on a phone to answer four questions produces almost no responses,
           and feedback nobody leaves is worth less than the security it buys. The link
           is write-only, scoped to THIS child and THIS date, and expires in 14 days.
           Placed before the closing quote so it is the last thing they act on.
           (Anthony, 2026-08-26) */
        try {
            $fbUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'parent.feedback.form',
                now()->addDays(\App\Http\Controllers\Api\ParentFeedbackController::LINK_DAYS),
                ['child' => (int) $child->id, 'd' => $day['date']->toDateString()]
            );
            $body .= '<div class="kt-panel" style="background:#F0FDFA;border:1px solid #99F6E4;border-radius:14px;'
                . 'padding:16px 18px;margin:18px 0;text-align:center;">'
                . '<div style="font-size:15px;font-weight:800;color:#0F766E;margin-bottom:4px;">'
                . 'How was ' . $name . '\'s day?</div>'
                . '<div style="font-size:13.5px;color:#115E59;line-height:1.55;margin-bottom:12px;">'
                . 'Tell the team in under a minute — no sign-in needed. Kind words are passed '
                . 'straight to your educator.</div>'
                . EmailTemplate::button('Leave feedback', $fbUrl, '#0E7C90')
                . '</div>';
        } catch (\Throwable $e) {
            // A missing route or key must never cost the family their daily summary.
            \Illuminate\Support\Facades\Log::warning('Feedback link could not be built', [
                'child' => $child->id ?? null, 'error' => $e->getMessage(),
            ]);
        }

        // A warm daily inspirational quote (same for everyone that day, rotates daily).
        $body .= EmailTemplate::dailyQuote((int) $day['date']->format('Ymd'));

        // Get the app: the Google Play card (KiddieTrac-branded agencies only, PlayBadge::forAgency).
        $body .= \App\Support\PlayBadge::forAgency((int) $child->agency_id);

        $body .= '<p style="margin:22px 0 0;font-size:12px;color:#94A3B8;line-height:1.5;">'
            // $tz here held a DATE, so the footer read "All times are 2026-08-13
            // 00:00:00 (your centre's local time)". Name the zone the email was
            // actually rendered in.
            . 'All times are ' . e(is_string($tz) && ! str_contains($tz, ':') ? $tz : (string) \App\Support\AgencyTime::tz((int) $child->agency_id)) . ' (your centre\'s local time). '
            . 'Open the KiddieTrac app to reply, see full-size photos, or view earlier days.</p>';

        return EmailTemplate::wrap((int) $child->agency_id, $body, [
            'eyebrow' => 'DAILY SUMMARY',
            'title' => $name . '\'s day',
            'subtitle' => $day['date']->format('l, j F Y'),
            'preheader' => $name . ': ' . (count($day['awards'] ?? []) ? '🏆 award earned · ' : '') . count($day['photos']) . ' photos, ' . count($day['logs']) . ' moments logged.',
        ]);
    }

    /**
     * An avatar that survives an email client.
     *
     * A photo is used ONLY when the URL is provably a raster image. Every child
     * avatar in this system is a dicebear SVG, and Gmail and Outlook do not render
     * SVG in mail — an <img> would be a broken image for all of them. Those fall
     * back to an initial in a tinted circle, which renders everywhere.
     *
     * Stored educator photos are site-relative (/storage/avatars/...), so they are
     * made absolute; a relative src in an email resolves against nothing.
     */
    private function avatarChip(?string $name, ?string $photoUrl, int $size = 44): string
    {
        $name = trim((string) $name);
        $initial = $name !== '' ? mb_strtoupper(mb_substr($name, 0, 1)) : '?';

        $url = trim((string) $photoUrl);
        /* NO PHOTO -> THE APP'S AVATAR (2026-11-02, Anthony: "child or educator with no pic default back to the avatar
           in the emails"). The app's avatar is a DiceBear cartoon served as SVG, which mail clients will not show;
           DiceBear serves the same seed and options as PNG, so ask for that. No avatar at all -> initials below,
           exactly what the app shows. */
        if (preg_match('~^https://api\.dicebear\.com/(\d+\.x)/([a-z0-9-]+)/svg(\?.*)?$~i', $url, $dm)) {
            $q = ltrim((string) ($dm[3] ?? ''), '?');
            $url = 'https://api.dicebear.com/' . $dm[1] . '/' . $dm[2] . '/png?' . ($q !== '' ? $q . '&' : '') . 'size=' . min(256, $size * 2);
        }
        $isRaster = $url !== ''
            && ! str_contains(strtolower($url), 'svg')
            && (bool) preg_match('~(\.(png|jpe?g|webp|gif)($|\?)|pravatar|gravatar|api\.dicebear\.com/[^/]+/[^/]+/png)~i', $url);

        if ($isRaster) {
            /* A protected upload is refused without a signature now. Signed for 30
               days, because this email is read tomorrow and a short-lived link
               would simply be a broken face by then. */
            if (\App\Support\ProtectedMedia::isProtected($url)) {
                $url = (string) \App\Support\ProtectedMedia::signForEmail($url);
            } elseif (! preg_match('~^https?://~i', $url)) {
                $url = 'https://app.kiddietrac.com/' . ltrim($url, '/');
            }
            return '<img src="' . e($url) . '" alt="' . e($name) . '" width="' . $size . '" height="' . $size . '"'
                . ' style="width:' . $size . 'px;height:' . $size . 'px;border-radius:' . $size . 'px;'
                . 'object-fit:cover;display:block;border:2px solid #FFFFFF;box-shadow:0 0 0 1px #E2E8F0;">';
        }

        // Same name, same colour, every day — so a parent comes to recognise it.
        $palette = ['#1F6FB2', '#0E9F6E', '#7C3AED', '#DB6D28', '#0891B2', '#BE185D'];
        $bg = $palette[($name !== '' ? (ord(mb_substr($name, 0, 1)) + mb_strlen($name)) : 0) % count($palette)];
        return '<div style="width:' . $size . 'px;height:' . $size . 'px;border-radius:' . $size . 'px;'
            . 'background:' . $bg . ';color:#FFFFFF;font-weight:800;font-size:' . (int) round($size * 0.42) . 'px;'
            . 'line-height:' . $size . 'px;text-align:center;border:2px solid #FFFFFF;'
            . 'box-shadow:0 0 0 1px #E2E8F0;">' . e($initial) . '</div>';
    }

    /**
     * One encouraging idea for tomorrow, chosen by child and by date so that two
     * children in the same family do not get the same line on the same evening, and
     * no child sees the same line twice in three weeks.
     */
    private function tomorrowTip(int $childId, $date, string $name): string
    {
        $tips = [
            "Ask {n} to name one thing that made them laugh today — recalling it out loud helps it stick.",
            "Let {n} pour their own water at dinner. Small acts of control build real confidence.",
            "Try five minutes of drawing side by side, no instructions and no corrections.",
            "Count something ordinary together on the way in tomorrow — steps, red cars, front doors.",
            "Give {n} a two-minute warning before bath or bed. Transitions get easier with a heads-up.",
            "Ask what was hard today, not just what was fun. Both deserve room.",
            "Read the same book {n} keeps choosing. Repetition is how the words become theirs.",
            "Let {n} carry their own bag in tomorrow, even if it is slower.",
            "Name the feeling you see: \"you look frustrated\". Naming it takes some of the heat out.",
            "Put on one song and dance badly. Ten minutes of movement resets a whole evening.",
            "Ask {n} to help with one real job — sorting socks, setting a fork. Being useful matters.",
            "Skip the screen for the last half hour before bed and see how sleep goes.",
            "Ask {n} who they played with today, and remember the name for tomorrow.",
            "Let {n} choose between two outfits rather than picking for them.",
            "Talk through tomorrow at bedtime, in order. Knowing what comes next settles most worries.",
            "Praise the effort and not the outcome: \"you kept trying\" beats \"you are so clever\".",
            "Take a slightly different route in tomorrow and let {n} spot what changed.",
            "Let {n} tell you a story with no right answer and no interruptions.",
            "Build something that is allowed to fall over. Failing safely is its own lesson.",
            "Ask {n} to teach you something they learned today. Teaching it proves they have it.",
            "Sit outside for ten minutes without a plan, whatever the weather.",
            "Let {n} choose tomorrow's snack from two options you are happy with either way.",
            "Notice one thing {n} did without being asked, and say so out loud.",
            "Ask what they are looking forward to tomorrow, then follow it up in the evening.",
        ];
        $i = ($childId + (int) $date->format('z')) % count($tips);
        return str_replace('{n}', e($name), $tips[$i]);
    }

    /**
     * COMING UP + GOOD TO KNOW (2026-11-02, Anthony: "add reminders to parents emails about upcoming holidays,
     * closures, children absences due to vacation or time off and reminders of their childrens schedules a note to
     * contact their agency to adjust if required ... add a blurb about the safe arrival feature on how it works if
     * children are clock in late or no show and or missing ... as a reminder to parents to log any absences, sick days
     * etc through the parent app").
     *
     *   Coming up     - every summary, when there is something in the next 14 days: closures and holidays at the
     *                   child's centre (Closures::map, same rule as everywhere else) and the absences already reported
     *                   for THIS child (child_absences). Nothing about any other family.
     *   Good to know  - once a week, on Fridays (so it lands as the family plans the week ahead; every day would be
     *                   noise): the child's booked days (CareSchedule::week) and usual times, "contact us to change
     *                   it", how Safe Arrival works (only when the agency has it on, worded from its own settings),
     *                   and the reminder to report absences in the app.
     */
    /**
     * Refunds to this family today (2026-12-02, RefundStats). Family-wide, so every child's email carries it; a split
     * share's refund is left out - it went to that payer alone, with its receipt.
     */
    private function refundsBlock($child, Carbon $date): string
    {
        $agencyId = (int) $child->agency_id;
        [$from, $to] = \App\Support\AgencyTime::dayRange($agencyId, $date->toDateString());
        $rows = array_values(array_filter(\App\Support\RefundStats::between([(int) ($child->centre_id ?? 0)], $from, $to, 20),
            fn ($r) => $r['family_id'] === (int) $child->family_id && ! $r['split']));
        if (! $rows) return '';
        $tz = \App\Support\AgencyTime::tz($agencyId) ?: 'America/Toronto';
        $li = '';
        foreach ($rows as $r) {
            $li .= '<tr><td style="padding:4px 0;font-size:13.5px;color:#334155;line-height:1.5;">'
                . '<b>$' . number_format($r['amount'], 2) . '</b> · ' . e($r['number'])
                . ($r['invoice'] !== '' ? ' · invoice ' . e($r['invoice']) : '')
                . '<br><span style="color:#64748B;font-size:12.5px;">' . e($r['via'] === 'Recorded' ? 'Your centre is arranging the payment' : $r['via'])
                . ($r['taken_off'] ? ' · taken off your invoice' : '')
                . ' · ' . e(Carbon::parse($r['at'], 'UTC')->tz($tz)->format('g:i a')) . '</span></td></tr>';
        }

        return $this->section('↩️ Refund on your account')
            . '<div class="kt-panel" style="background:#FFFBEB;border:1px solid #FDE68A;border-radius:12px;padding:12px 15px;margin-bottom:10px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $li . '</table>'
            . '<div style="font-size:12.5px;color:#78350F;margin-top:6px;">The refund receipt was emailed to you, and it is on your statement in the app.</div>'
            . '</div>';
    }

    private function remindersBlock($child, Carbon $date): string
    {
        $agencyId = (int) $child->agency_id;
        $centreId = (int) ($child->centre_id ?? 0);
        $name = e($child->preferred_name ?: $child->first_name);
        $agencyName = e((string) (DB::table('agencies')->where('id', $agencyId)->value('name') ?: 'your centre'));
        $appName = e(\App\Support\Brand::name($agencyId));
        $out = '';

        // ── Coming up: the next 14 days, from tomorrow.
        $from = $date->copy()->addDay()->toDateString();
        $to = $date->copy()->addDays(14)->toDateString();
        $items = [];
        $seen = [];
        foreach ((\App\Support\Closures::map([$centreId], $from, $to)[$centreId] ?? []) as $d => $row) {
            if (isset($seen['c' . $row->id])) continue;   // a multi-day closure is one line
            $seen['c' . $row->id] = true;
            $isHoliday = stripos((string) $row->closure_type, 'holiday') !== false;
            $items[] = [$d, $isHoliday ? '🎉' : '🏫', ($isHoliday ? 'Holiday' : 'Centre closed') . ' · ' . \App\Support\Closures::dateLabel($row),
                e(\App\Support\Closures::reason($row)) . ' — ' . $agencyName . ' is closed, so there is no care that day.'];
        }
        $why = ['sick' => ['🤒', 'Away sick'], 'appointment' => ['🩺', 'Appointment'], 'holiday' => ['🧳', 'Vacation'],
            'family' => ['🏡', 'Family time'], 'other' => ['📝', 'Away']];
        foreach (DB::table('child_absences')->where('child_id', (int) $child->id)->whereBetween('absent_on', [$from, $to])
            ->orderBy('absent_on')->get(['absent_on', 'reason', 'note']) as $a) {
            [$ic, $label] = $why[$a->reason] ?? $why['other'];
            $items[] = [(string) $a->absent_on, $ic, $label . ' · ' . Carbon::parse($a->absent_on)->format('D j M'),
                $name . ' is marked away' . ($a->note ? ' (' . e(mb_substr((string) $a->note, 0, 80)) . ')' : '') . '. We will not expect them that day.'];
        }
        if ($items) {
            usort($items, fn ($x, $y) => strcmp($x[0], $y[0]));
            $out .= $this->section('📅 Coming up');
            $out .= '<div class="kt-panel" style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:4px 14px;">';
            foreach (array_slice($items, 0, 8) as $i => $it) {
                // The line sits on the cells, so the dark-mode .kt-panel td rule recolours it.
                $line = $i ? 'border-top:1px solid #E2E8F0;' : '';
                $out .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>'
                    . '<td width="34" style="width:34px;padding:10px 0;vertical-align:top;font-size:20px;line-height:1.2;' . $line . '">' . $it[1] . '</td>'
                    . '<td style="padding:10px 0;vertical-align:top;' . $line . '">'
                    . '<div style="font-size:14px;font-weight:800;color:#0F172A;">' . e($it[2]) . '</div>'
                    . '<div style="font-size:13px;color:#475569;line-height:1.5;margin-top:2px;">' . $it[3] . '</div></td></tr></table>';
            }
            $out .= '</div>';
        }

        // ── Good to know: once a week, on Fridays.
        if ((int) $date->isoWeekday() !== 5) return $out;

        $out .= $this->section('💛 Good to know this week');

        // Their schedule.
        $week = \App\Support\CareSchedule::week((int) $child->id);
        $labels = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'];
        $cells = '';
        foreach ($labels as $k => $lab) {
            $on = ! empty($week[$k]);
            if (! $on && in_array($k, ['sat', 'sun'], true)) continue;   // weekends only when booked
            $cells .= '<td align="center" style="padding:3px;">'
                . '<div style="width:44px;padding:7px 0;border-radius:10px;font-size:12.5px;font-weight:800;text-align:center;'
                . ($on ? 'background:#0E7C90;color:#FFFFFF;' : 'background:#E2E8F0;color:#64748B;') . '">' . $lab . '</div></td>';
        }
        $t = fn ($v) => $v ? Carbon::parse((string) $v)->format('g:i A') : null;
        $drop = $t($child->expected_dropoff_time ?? null);
        $pick = $t($child->expected_pickup_time ?? null);
        $times = $drop && $pick ? 'Usual times: drop-off ' . $drop . ', pick-up ' . $pick . '.'
            : ($drop ? 'Usual drop-off: ' . $drop . '.' : ($pick ? 'Usual pick-up: ' . $pick . '.' : ''));
        $out .= '<div class="kt-panel" style="background:#F8FAFC;border:1px solid #E2E8F0;border-radius:12px;padding:13px 15px;margin-bottom:10px;">'
            . '<div style="font-size:14px;font-weight:800;color:#0F172A;margin-bottom:6px;">🗓️ ' . $name . '\'s days with us</div>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>' . $cells . '</tr></table>'
            . ($times ? '<div style="font-size:13px;color:#475569;margin-top:8px;">' . e($times) . '</div>' : '')
            . '<div style="font-size:13px;color:#475569;line-height:1.55;margin-top:6px;">Need different days or times? '
            . 'Just reach out to ' . $agencyName . ' and we will happily adjust ' . $name . '\'s schedule for you.</div></div>';

        // Safe Arrival, worded from the agency's own settings - only when it is switched on.
        if (\App\Support\SafeArrival::enabled($agencyId)) {
            $s = \App\Support\SafeArrival::settings($agencyId);
            $grace = (int) ($s['grace_minutes'] ?? 15);
            $steps = ['If ' . $name . ' has not been signed in ' . $grace . ' minutes after ' . ($drop ? 'their usual drop-off time (' . $drop . ')' : 'their usual drop-off time')
                . ', and we have not heard from you, we send you a quick message to check that everything is okay.'];
            if (! empty($s['call_parents'])) {
                $steps[] = 'If we do not hear back within ' . (int) ($s['call_after_minutes'] ?? 10) . ' minutes, we give you a call. '
                    . 'Press 1 if ' . $name . ' is staying home, 2 if you are on the way, or 3 if you have already dropped them off.';
            }
            $steps[] = 'If we still cannot reach anyone, ' . $name . '\'s educators and the centre director are alerted straight away so they can follow up personally.';
            if (! empty($s['departure_enabled'])) {
                $steps[] = 'At the end of the day it works the same way: if ' . $name . ' has not been signed out a little after their usual pick-up time, we check in with you.';
            }
            $li = '';
            foreach ($steps as $n => $st) {
                $li .= '<tr><td width="26" style="width:26px;vertical-align:top;padding:4px 0;">'
                    . '<div style="width:20px;height:20px;border-radius:20px;background:#0E7C90;color:#FFFFFF;font-size:11.5px;font-weight:800;line-height:20px;text-align:center;">' . ($n + 1) . '</div></td>'
                    . '<td style="vertical-align:top;padding:4px 0;font-size:13.5px;color:#334155;line-height:1.55;">' . $st . '</td></tr>';
            }
            $out .= '<div class="kt-panel" style="background:#F0FDFA;border:1px solid #99F6E4;border-radius:12px;padding:13px 15px;margin-bottom:10px;">'
                . '<div style="font-size:14px;font-weight:800;color:#0F766E;">🛡️ How Safe Arrival looks out for ' . $name . '</div>'
                . '<div style="font-size:13.5px;color:#334155;line-height:1.55;margin:4px 0 6px;">Every day ' . $name . ' is booked in, we keep an eye out for their arrival. '
                . 'If they are running late or do not arrive, here is what happens:</div>'
                . '<table role="presentation" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">' . $li . '</table></div>';
        }

        // Tell us ahead of time.
        $out .= '<div class="kt-panel" style="background:#FFFBEB;border:1px solid #FDE68A;border-radius:12px;padding:13px 15px;margin-bottom:6px;">'
            . '<div style="font-size:14px;font-weight:800;color:#92400E;">📲 Staying home? Let us know in the app</div>'
            . '<div style="font-size:13.5px;color:#78350F;line-height:1.55;margin-top:4px;">Sick days, appointments, vacations or a day at home: '
            . 'report it in the ' . $appName . ' app under <b>Today → Report an absence</b>. It only takes a few seconds, your educators know not to expect '
            . $name . ', and ' . (\App\Support\SafeArrival::enabled($agencyId) ? 'Safe Arrival will not need to call you.' : 'everyone stays in the loop.') . '</div></div>';

        return $out;
    }

    private function section(string $title): string
    {
        return '<div style="font-size:13px;font-weight:800;color:#0F172A;margin:20px 0 8px;letter-spacing:.2px;">' . $title . '</div>';
    }

    /** Photos are stored as /storage/... paths; email clients need absolute URLs. */
    /**
     * Deep link to the parent's Photos & video screen in the portal. Videos can't
     * play inside an email client, so the digest points there instead; photos link
     * there too so a parent can see them full size.
     */
    private function portalPhotosUrl(): string
    {
        $base = rtrim((string) (env('PORTAL_URL') ?: 'https://app.kiddietrac.com'), '/');
        return $base . '/dashboard.html#photos';
    }

    private function abs(?string $url): string
    {
        if (!$url) return '';
        if (preg_match('#^https?://#', $url)) return $url;
        $base = rtrim((string) (env('APP_PUBLIC_URL') ?: config('app.url') ?: 'https://api.kiddietrac.com'), '/');
        return $base . '/' . ltrim($url, '/');
    }
}
