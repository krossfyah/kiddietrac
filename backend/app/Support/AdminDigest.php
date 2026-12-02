<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * What a director or admin needs to act on, gathered in one pass.
 *
 * Every section is a THING SOMEBODY HAS TO DO, not a statistic. A digest that reports
 * "42 check-ins today" is read once and skipped forever; one that says "3 late pick-ups
 * are waiting on your decision" gets opened. Sections with nothing outstanding are
 * omitted entirely rather than printed as a row of zeroes — an empty section trains
 * people to skim past the full ones.
 *
 * Each section is wrapped: a digest is a scheduled email nobody is watching, so one
 * missing column must cost that section and not the whole message. Failures are logged
 * so a silently absent section can still be traced.
 */
final class AdminDigest
{
    /** @return array<string,mixed> */
    public static function gather(int $agencyId, string $from, string $to, array $opts = []): array
    {
        // Open centres only (App\Support\Live, 2026-10-09): a closed provider has nothing to report.
        $centreIds = \App\Support\Live::centreIds($agencyId);
        /* A CENTRE DIRECTOR'S DIGEST COVERS THEIR CENTRES (2026-10-09). This was built
           once per agency and the same email went to every admin and every director, so a
           director read every centre's late pickups, time off, tickets and fee plans.
           $opts['centres'] narrows it; 'scoped' then also drops the agency-wide rows
           (requests not tied to a centre, support tickets, fee plans, the agency scorecard). */
        $scoped = array_key_exists('centres', $opts);
        if ($scoped) {
            $only = array_flip(array_map('intval', (array) $opts['centres']));
            $centreIds = array_values(array_filter($centreIds, fn ($id) => isset($only[(int) $id])));
        }
        if (! $centreIds) {
            return [];
        }
        $ctx = ['agency' => $agencyId, 'centres' => $centreIds, 'from' => $from, 'to' => $to,
            'scoped' => $scoped, 'weekly' => ! empty($opts['weekly'])];

        $out = [];
        foreach ([
            'late' => 'latePickups', 'timeoff' => 'timeOff', 'tasks' => 'tasks',
            'tours' => 'tours', 'incidents' => 'incidents', 'immunisations' => 'immunisations',
            'immunRecords' => 'immunisationRecordsPending',
            'tickets' => 'tickets', 'invoicing' => 'invoicing', 'welcome' => 'welcome',
            'week' => 'weekAhead', 'reportCards' => 'reportCards', 'forms' => 'forms',
            'emergency' => 'emergencyContacts',
            'openDays' => 'openDays', 'scorecard' => 'scorecard',
            'educators' => 'educators', 'newFamilies' => 'newFamilies',
            'onboarding' => 'onboarding', 'tempGuardians' => 'tempGuardians',
            'parentIssues' => 'parentIssues', 'refunds' => 'refunds',
        ] as $key => $method) {
            try {
                $v = self::$method($ctx);
                if ($v) { $out[$key] = $v; }
            } catch (\Throwable $e) {
                Log::warning('AdminDigest section failed', ['section' => $key, 'error' => $e->getMessage()]);
            }
        }
        return $out;
    }

    // ── Sections ────────────────────────────────────────────────────────────

    private static function latePickups(array $c): ?array
    {
        if (! Schema::hasTable('late_events')) return null;
        $pending = DB::table('late_events as l')
            ->join('children as ch', 'ch.id', '=', 'l.child_id')
            ->tap(fn ($q) => \App\Support\Live::children($q, 'ch'))
            ->whereIn('l.centre_id', $c['centres'])->where('l.status', 'pending')
            ->orderByDesc('l.occurred_on')->limit(8)
            ->get(['l.kind', 'l.minutes', 'l.occurred_on', 'ch.first_name', 'ch.last_name']);
        if ($pending->isEmpty()) return null;

        return [
            'count' => DB::table('late_events')->whereIn('centre_id', $c['centres'])->where('status', 'pending')->count(),
            'rows' => $pending->map(fn ($r) => [
                'who' => trim($r->first_name . ' ' . $r->last_name),
                'what' => $r->kind === 'departure' ? 'Late pick-up' : 'Late arrival',
                'detail' => $r->minutes . ' min · ' . substr((string) $r->occurred_on, 0, 10),
            ])->all(),
        ];
    }

    private static function timeOff(array $c): ?array
    {
        if (! Schema::hasTable('time_off_requests')) return null;
        $rows = DB::table('time_off_requests as t')->join('users as u', 'u.id', '=', 't.user_id')
            ->where(fn ($q) => empty($c['scoped'])
                ? $q->where('t.agency_id', $c['agency'])->orWhereIn('t.centre_id', $c['centres'])
                : $q->whereIn('t.centre_id', $c['centres']))
            ->where('t.status', 'pending')->orderBy('t.start_at')->limit(8)
            ->get(['t.request_type', 't.start_at', 't.end_at', 'u.first_name', 'u.last_name']);
        if ($rows->isEmpty()) return null;

        return ['count' => $rows->count(), 'rows' => $rows->map(fn ($r) => [
            'who' => trim($r->first_name . ' ' . $r->last_name),
            'what' => ucfirst(str_replace('_', ' ', (string) $r->request_type)),
            'detail' => substr((string) $r->start_at, 0, 10) . ' → ' . substr((string) $r->end_at, 0, 10),
        ])->all()];
    }

    private static function tasks(array $c): ?array
    {
        if (! Schema::hasTable('tasks')) return null;
        $q = DB::table('tasks as t')->leftJoin('users as u', 'u.id', '=', 't.assigned_to')
            ->where(fn ($x) => empty($c['scoped'])
                ? $x->where('t.agency_id', $c['agency'])->orWhereIn('t.centre_id', $c['centres'])
                : $x->whereIn('t.centre_id', $c['centres']));
        if (Schema::hasColumn('tasks', 'status')) { $q->where('t.status', '!=', 'done'); }
        if (Schema::hasColumn('tasks', 'is_private')) { $q->where('t.is_private', 0); }   // someone's own to-do is theirs alone

        $rows = $q->orderBy('t.due_date')->limit(8)
            ->get(['t.title', 't.due_date', 'u.first_name', 'u.last_name']);
        if ($rows->isEmpty()) return null;

        $today = Carbon::parse($c['to'])->toDateString();
        return ['count' => $rows->count(), 'rows' => $rows->map(fn ($r) => [
            'who' => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: 'Unassigned',
            'what' => (string) $r->title,
            // An overdue task is the one that needs saying out loud.
            'detail' => $r->due_date
                ? (substr((string) $r->due_date, 0, 10) < $today ? '⚠ overdue — due ' : 'due ') . substr((string) $r->due_date, 0, 10)
                : 'no due date',
        ])->all()];
    }

    private static function tours(array $c): ?array
    {
        if (! Schema::hasTable('tour_bookings')) return null;
        $cols = Schema::getColumnListing('tour_bookings');
        $dateCol = in_array('scheduled_at', $cols) ? 'scheduled_at' : (in_array('tour_at', $cols) ? 'tour_at' : 'created_at');
        $nameCol = in_array('parent_name', $cols) ? 'parent_name' : (in_array('name', $cols) ? 'name' : null);

        $q = DB::table('tour_bookings');
        if (in_array('centre_id', $cols)) { $q->whereIn('centre_id', $c['centres']); }
        elseif (in_array('agency_id', $cols) && empty($c['scoped'])) { $q->where('agency_id', $c['agency']); }
        else { return null; }   // a director's digest: bookings that name no centre are not theirs
        $rows = $q->whereDate($dateCol, '>=', $c['from'])->orderBy($dateCol)->limit(6)->get();
        if ($rows->isEmpty()) return null;

        return ['count' => $rows->count(), 'rows' => $rows->map(fn ($r) => [
            'who' => $nameCol ? (string) ($r->{$nameCol} ?: 'A family') : 'A family',
            'what' => 'Tour booked',
            'detail' => substr((string) $r->{$dateCol}, 0, 16),
        ])->all()];
    }

    private static function incidents(array $c): ?array
    {
        if (! Schema::hasTable('incidents')) return null;
        $rows = DB::table('incidents as i')->join('children as ch', 'ch.id', '=', 'i.child_id')
            ->join('families as f', 'f.id', '=', 'ch.family_id')->whereIn('f.centre_id', $c['centres'])
            ->tap(fn ($q) => \App\Support\Live::children($q, 'ch'))
            // Agency-day instants, not UTC dates — see AgencyTime::spanRange.
            ->where('i.occurred_at', '>=', \App\Support\AgencyTime::spanRange($c['agency'], $c['from'], $c['to'])[0])
            ->where('i.occurred_at', '<', \App\Support\AgencyTime::spanRange($c['agency'], $c['from'], $c['to'])[1])
            ->orderByDesc('i.occurred_at')->limit(6)
            ->get(['i.incident_type', 'i.severity', 'i.occurred_at', 'ch.first_name', 'ch.last_name']);
        if ($rows->isEmpty()) return null;

        return ['count' => $rows->count(), 'rows' => $rows->map(fn ($r) => [
            'who' => trim($r->first_name . ' ' . $r->last_name),
            'what' => ucfirst((string) ($r->incident_type ?: 'Incident')),
            'detail' => ucfirst((string) ($r->severity ?: '')) . ' · ' . substr((string) $r->occurred_at, 0, 10),
        ])->all()];
    }

    /** Immunizations are reported by ABSENCE — the children with no record are the risk. */
    /**
     * Families with nobody to call.
     *
     * An emergency contact is the record you need on the one day nobody has time to look
     * for it, and 39 of 41 families at one agency had none (2026-08-30). The emergency
     * card already says "Not recorded" honestly; this is what tells somebody to fix it.
     *
     * Counts families with ZERO contacts — not families whose contacts are incomplete,
     * which would be a different and much noisier question.
     */
    private static function emergencyContacts(array $c): ?array
    {
        if (! Schema::hasTable('emergency_contacts')) return null;

        $base = fn () => \App\Support\Live::families(DB::table('families as f'), 'f')
            ->whereIn('f.centre_id', $c['centres'])
            ->whereNull('f.deleted_at')
            ->whereNull('f.suspended_at')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('emergency_contacts as ec')
                  ->whereColumn('ec.family_id', 'f.id');
            });

        $rows = $base()->orderBy('f.family_name')->limit(8)->get(['f.family_name']);
        if ($rows->isEmpty()) return null;

        return [
            'count' => $base()->count(),
            'rows' => $rows->map(fn ($r) => [
                'who' => (string) ($r->family_name ?: 'Family'),
                'what' => 'No emergency contact',
                'detail' => 'nobody to call',
            ])->all(),
        ];
    }

    private static function immunisations(array $c): ?array
    {
        if (! Schema::hasTable('immunizations')) return null;
        $have = DB::table('immunizations')->distinct()->pluck('child_id')->all();

        /* A CHILD WHOSE CARD IS ON FILE BUT UNREAD HAS NO ROWS HERE EITHER, and this
           section used to tell the director there was "nothing on file" for them - which
           is wrong, and sends somebody to chase a family that already did their part.
           Those children belong in immunisationRecordsPending below, so take them out of
           this list and leave it meaning what it says: nobody has sent anything. */
        $filed = Schema::hasTable('documents')
            ? DB::table('documents')->where('scope_type', 'child')
                ->where('category', 'immunization')->distinct()->pluck('scope_id')->all()
            : [];
        $have = array_values(array_unique(array_merge($have, $filed)));
        $missing = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
            ->whereIn('f.centre_id', $c['centres'])->where('ch.enrollment_status', 'enrolled')
            ->whereNull('ch.deleted_at')
            ->when($have, fn ($q) => $q->whereNotIn('ch.id', $have))
            ->orderBy('ch.first_name')->limit(8)
            ->get(['ch.first_name', 'ch.last_name']);
        if ($missing->isEmpty()) return null;

        return [
            'count' => DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
                ->whereIn('f.centre_id', $c['centres'])->where('ch.enrollment_status', 'enrolled')
                ->whereNull('ch.deleted_at')->when($have, fn ($q) => $q->whereNotIn('ch.id', $have))->count(),
            'rows' => $missing->map(fn ($r) => [
                'who' => trim($r->first_name . ' ' . $r->last_name),
                'what' => 'No immunization record',
                'detail' => 'nothing on file',
            ])->all(),
        ];
    }

    /**
     * UPLOADED, NOT YET READ.
     *
     * A parent photographs the card and sends it in; the document lands on the child's
     * record and the compliance picture still shows nothing, because a photograph is not
     * a dose. Somebody at the centre has to read it, and nothing was telling them to -
     * the record simply sat there looking like a job finished.
     *
     * Newest first, because a card that arrived this morning is the one somebody is
     * waiting on. Where the uploader ticked what they believed it shows, say so: that is
     * a reading to confirm rather than a blank start.
     */
    private static function immunisationRecordsPending(array $c): ?array
    {
        if (! Schema::hasTable('documents') || ! Schema::hasTable('immunizations')) {
            return null;
        }

        $childIds = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
            ->whereIn('f.centre_id', $c['centres'])
            ->where('ch.enrollment_status', 'enrolled')
            ->whereNull('ch.deleted_at')
            ->pluck('ch.id')->all();
        if (! $childIds) {
            return null;
        }

        $docs = DB::table('documents as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by_id')
            ->leftJoin('children as ch', 'ch.id', '=', 'd.scope_id')
            ->where('d.scope_type', 'child')
            ->whereIn('d.scope_id', $childIds)
            ->where('d.category', 'immunization')
            ->orderByDesc('d.id')
            ->get(['d.id', 'd.scope_id', 'd.file_url', 'd.created_at',
                'u.first_name as up_first', 'u.last_name as up_last',
                'ch.first_name as ch_first', 'ch.last_name as ch_last', 'ch.preferred_name as ch_pref']);
        if ($docs->isEmpty()) {
            return null;
        }

        /* READ means a dose carries this card's path - the same join the records list
           uses. Counting rows on the CHILD would hide a second card that nobody has
           opened yet just because an earlier one was transcribed. */
        $transcribed = DB::table('immunizations')
            ->whereIn('child_id', $childIds)
            ->whereNotNull('proof_document_url')
            ->pluck('proof_document_url')->unique()->flip();

        $pending = $docs->filter(fn ($d) => ! $transcribed->has($d->file_url))->values();
        if ($pending->isEmpty()) {
            return null;
        }

        $claims = Schema::hasTable('immunization_record_claims')
            ? DB::table('immunization_record_claims')
                ->whereIn('document_id', $pending->pluck('id')->all())
                ->whereNull('confirmed_at')
                ->select('document_id', DB::raw('count(*) as n'))
                ->groupBy('document_id')->pluck('n', 'document_id')
            : collect();

        return [
            'count' => $pending->count(),
            'rows' => $pending->take(8)->map(function ($d) use ($claims) {
                $n = (int) ($claims[$d->id] ?? 0);
                $who = trim((($d->ch_pref ?: $d->ch_first) . ' ' . $d->ch_last));
                $by = trim(($d->up_first ?? '') . ' ' . ($d->up_last ?? ''));

                return [
                    'who' => $who !== '' ? $who : 'A child',
                    'what' => 'Record on file, details not filled in',
                    'detail' => ($by !== '' ? 'sent by ' . $by : 'uploaded')
                        . ' ' . Carbon::parse($d->created_at)->diffForHumans()
                        . ($n ? ' · ' . $n . ' tick' . ($n === 1 ? '' : 's') . ' to confirm' : ''),
                ];
            })->all(),
        ];
    }

    private static function tickets(array $c): ?array
    {
        if (! Schema::hasTable('support_tickets') || ! empty($c['scoped'])) return null;   // agency-level
        $rows = DB::table('support_tickets')->where('agency_id', $c['agency'])
            ->whereNull('resolved_at')->orderByDesc('created_at')->limit(6)
            ->get(['subject', 'category', 'priority', 'created_at']);
        if ($rows->isEmpty()) return null;

        return ['count' => $rows->count(), 'rows' => $rows->map(fn ($r) => [
            'who' => ucfirst((string) ($r->category ?: 'Support')),
            'what' => (string) $r->subject,
            'detail' => ucfirst((string) ($r->priority ?: 'normal')) . ' · raised ' . substr((string) $r->created_at, 0, 10),
        ])->all()];
    }

    /** Who is due to be billed, grouped by how often their plan bills. */
    private static function invoicing(array $c): ?array
    {
        if (! Schema::hasTable('fee_plans') || ! empty($c['scoped'])) return null;   // agency-level
        $plans = DB::table('fee_plans')->where('agency_id', $c['agency'])
            ->when(Schema::hasColumn('fee_plans', 'active'), fn ($q) => $q->where('active', 1))
            ->get(['name', 'amount', 'frequency']);
        if ($plans->isEmpty()) return null;

        $byFreq = [];
        foreach ($plans as $p) {
            $f = strtolower((string) ($p->frequency ?: 'monthly'));
            $byFreq[$f] = ($byFreq[$f] ?? 0) + 1;
        }
        /* Families with an enrolled child and NOTHING billed for this month or later, in KiddieTrac OR the partner's
           billing (iLearn, external_invoices) - App\Support\BilledFamilies (2026-11-25). This counted only
           KiddieTrac invoices CREATED inside the digest window (today, for the daily digest), so every iLearn
           family read "no invoice raised" every morning, and the advice was a bulk run that would bill them twice. */
        $unbilled = [];
        $partner = null;
        if (Schema::hasTable('invoices')) {
            $tz = \App\Support\AgencyTime::tz((int) $c['agency']) ?: 'America/Toronto';
            $since = \Illuminate\Support\Carbon::parse($c['to'], $tz)->startOfMonth()->toDateString();
            $r = \App\Support\BilledFamilies::unbilledSince($c['centres'], $since);
            $unbilled = $r['families'];
            $partner = $r['partner_agency'];
        }
        return ['plans' => $byFreq, 'unbilled_families' => count($unbilled),
            'unbilled_names' => array_slice(array_values(array_map('strval', $unbilled)), 0, 8),
            'partner_billing' => $partner,   // the partner's name ("iLearn") when the agency is billed there too, else null
            'month' => \Illuminate\Support\Carbon::parse($c['to'])->format('F')];
    }

    /** Families on file that nobody has invited yet — the welcome-package reminder. */
    /**
     * Families who joined inside the period.
     *
     * Deliberately counts by created_at rather than by enrolment start: this section
     * answers "what happened while I was not looking", and a family entered today for a
     * September start is exactly the thing the office needs to see today.
     *
     * Excludes families already gone — a record created and de-enrolled inside the same
     * window is not an arrival, and reporting it as one sends somebody to look for a
     * family who is not there.
     */
    private static function newFamilies(array $c): ?array
    {
        $rows = DB::table('families as f')
            ->leftJoin('centres as ce', 'ce.id', '=', 'f.centre_id')
            ->whereIn('f.centre_id', $c['centres'])
            ->whereNull('f.deleted_at')
            ->whereBetween('f.created_at', [$c['from'] . ' 00:00:00', $c['to'] . ' 23:59:59'])
            ->orderBy('f.created_at')
            ->limit(12)
            ->get(['f.id', 'f.family_name', 'ce.name as centre_name']);
        if ($rows->isEmpty()) return null;

        $kids = DB::table('children')
            ->whereIn('family_id', $rows->pluck('id'))->whereNull('deleted_at')
            ->select('family_id', DB::raw('COUNT(*) as n'))
            ->groupBy('family_id')->pluck('n', 'family_id');

        return ['count' => $rows->count(), 'rows' => $rows->map(function ($r) use ($kids) {
            $n = (int) ($kids[$r->id] ?? 0);
            return [
                'who' => (string) ($r->family_name ?: 'Family'),
                'what' => $r->centre_name ?: 'No provider set',
                'detail' => $n === 1 ? '1 child' : $n . ' children',
            ];
        })->all()];
    }

    /** Temporary (forms-only) parents not on a family yet — App\Support\TempGuardians.
        Agency-wide, so the admin digest only (a centre director's is scoped). */
    private static function tempGuardians(array $c): ?array
    {
        if (! empty($c['scoped'])) return null;
        $all = \App\Support\TempGuardians::list((int) $c['agency'], null, 200);
        if (! $all) return null;

        return ['count' => count($all), 'rows' => array_map(fn ($r) => [
            'who' => $r['name'],
            'what' => $r['email'] . ($r['forms_assigned'] ? ' · ' . $r['forms_signed'] . '/' . $r['forms_assigned'] . ' forms signed' : ''),
            'detail' => $r['removes_on']
                ? 'unused · removed ' . \Carbon\Carbon::parse($r['removes_on'])->format('M j') . ' unless added to a family'
                : 'since ' . \Carbon\Carbon::parse($r['created_at'])->format('M j') . ' · add their family',
        ], array_slice($all, 0, 8))];
    }

    /** Refunds issued in the period at these centres (RefundStats, 2026-12-02). A director's is their centres only. */
    private static function refunds(array $c): ?array
    {
        [$from, $to] = \App\Support\AgencyTime::spanRange($c['agency'], $c['from'], $c['to']);
        $rows = \App\Support\RefundStats::between($c['centres'], $from, $to, 50);
        if (! $rows) return null;
        $tz = \App\Support\AgencyTime::tz((int) $c['agency']) ?: 'America/Toronto';
        $total = array_sum(array_column($rows, 'amount'));

        return ['count' => count($rows), 'total' => round($total, 2), 'rows' => array_map(fn ($r) => [
            'who' => $r['family'] !== '' ? $r['family'] : 'Family',
            'what' => '$' . number_format($r['amount'], 2) . ' · ' . $r['number'] . ($r['invoice'] !== '' ? ' · invoice ' . $r['invoice'] : ''),
            'detail' => $r['via'] . ($r['taken_off'] ? ' · taken off the invoice' : '')
                . ($r['by'] !== '' ? ' · approved by ' . $r['by'] : '')
                . ' · ' . Carbon::parse($r['at'], 'UTC')->tz($tz)->format('M j, g:i a'),
        ], array_slice($rows, 0, 10))];
    }

    /** Issues parents reported that are still open or in progress (ParentIssueController). */
    private static function parentIssues(array $c): ?array
    {
        if (! Schema::hasTable('parent_issues')) return null;
        $rows = DB::table('parent_issues as i')->join('families as f', 'f.id', '=', 'i.family_id')
            ->whereIn('i.centre_id', $c['centres'])->whereIn('i.status', ['open', 'in_progress'])
            ->orderBy('i.created_at')->limit(8)
            ->get(['i.category', 'i.subcategory', 'i.status', 'i.created_at', 'f.family_name']);
        if ($rows->isEmpty()) return null;
        $total = DB::table('parent_issues')->whereIn('centre_id', $c['centres'])->whereIn('status', ['open', 'in_progress'])->count();
        $labels = \App\Http\Controllers\Api\ParentIssueController::CATEGORIES;

        return ['count' => $total, 'rows' => $rows->map(fn ($r) => [
            'who' => (string) ($r->family_name ?: 'Family'),
            'what' => ($labels[$r->category][0] ?? $r->category) . ($r->subcategory ? ' · ' . $r->subcategory : ''),
            'detail' => ($r->status === 'open' ? 'open' : 'in progress') . ' · since ' . Carbon::parse($r->created_at)->format('M j'),
        ])->all()];
    }

    private static function welcome(array $c): ?array
    {
        $rows = DB::table('families as f')
            ->leftJoin('guardians as g', 'g.family_id', '=', 'f.id')
            ->whereIn('f.centre_id', $c['centres'])->whereNull('f.deleted_at')->whereNull('f.suspended_at')
            ->whereNull('g.id')
            ->distinct()->orderBy('f.family_name')->limit(8)
            ->get(['f.family_name', 'f.primary_email']);
        if ($rows->isEmpty()) return null;

        return ['count' => $rows->count(), 'rows' => $rows->map(fn ($r) => [
            'who' => (string) ($r->family_name ?: 'Family'),
            'what' => 'No guardian account yet',
            'detail' => $r->primary_email ? 'invite ' . $r->primary_email : 'no email on file',
        ])->all()];
    }

    /** Closures, approved leave and birthdays landing in the next seven days. */
    private static function weekAhead(array $c): ?array
    {
        $start = Carbon::parse($c['to']);
        $end = $start->copy()->addDays(7);
        $rows = [];

        if (Schema::hasTable('centre_closures')) {
            foreach (DB::table('centre_closures')->whereIn('centre_id', $c['centres'])
                ->whereDate('closure_date', '>=', $start->toDateString())
                ->whereDate('closure_date', '<=', $end->toDateString())
                ->orderBy('closure_date')->limit(4)->get(['closure_date', 'reason']) as $r) {
                $rows[] = ['who' => 'Closed', 'what' => (string) ($r->reason ?: 'Closure'), 'detail' => substr((string) $r->closure_date, 0, 10)];
            }
        }
        if (Schema::hasTable('time_off_requests')) {
            foreach (DB::table('time_off_requests as t')->join('users as u', 'u.id', '=', 't.user_id')
                ->where(fn ($q) => empty($c['scoped'])
                    ? $q->where('t.agency_id', $c['agency'])->orWhereIn('t.centre_id', $c['centres'])
                    : $q->whereIn('t.centre_id', $c['centres']))
                ->where('t.status', 'approved')
                ->whereDate('t.start_at', '<=', $end->toDateString())
                ->whereDate('t.end_at', '>=', $start->toDateString())
                ->limit(4)->get(['u.first_name', 'u.last_name', 't.start_at', 't.end_at']) as $r) {
                $rows[] = ['who' => trim($r->first_name . ' ' . $r->last_name), 'what' => 'Away',
                    'detail' => substr((string) $r->start_at, 0, 10) . ' → ' . substr((string) $r->end_at, 0, 10)];
            }
        }
        $mmdd = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) { $mmdd[] = $d->format('m-d'); }
        foreach (DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
            ->whereIn('f.centre_id', $c['centres'])->whereNull('ch.deleted_at')->whereNotNull('ch.date_of_birth')
            // Enrolled children only - a withdrawn child's birthday is not this week's business.
            ->tap(fn ($q) => \App\Support\Live::enrolledChildren($q, 'ch'))
            ->whereRaw("DATE_FORMAT(ch.date_of_birth, '%m-%d') IN ('" . implode("','", $mmdd) . "')")
            ->limit(6)->get(['ch.first_name', 'ch.last_name', 'ch.date_of_birth']) as $r) {
            $rows[] = ['who' => trim($r->first_name . ' ' . $r->last_name), 'what' => '🎂 Birthday',
                'detail' => Carbon::parse($r->date_of_birth)->format('j M')];
        }
        return $rows ? ['count' => count($rows), 'rows' => array_slice($rows, 0, 10)] : null;
    }

    /** Children leaving soon whose report card has not been written. */
    private static function reportCards(array $c): ?array
    {
        if (! Schema::hasColumn('children', 'withdrawn_at')) return null;
        $done = Schema::hasTable('report_cards') ? DB::table('report_cards')->distinct()->pluck('child_id')->all() : [];
        $soon = Carbon::parse($c['to'])->addDays(30)->toDateString();

        $rows = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
            ->whereIn('f.centre_id', $c['centres'])->whereNull('ch.deleted_at')
            ->whereNotNull('ch.withdrawn_at')->whereDate('ch.withdrawn_at', '<=', $soon)
            ->whereDate('ch.withdrawn_at', '>=', $c['from'])
            ->when($done, fn ($q) => $q->whereNotIn('ch.id', $done))
            ->orderBy('ch.withdrawn_at')->limit(6)
            ->get(['ch.first_name', 'ch.last_name', 'ch.withdrawn_at']);
        if ($rows->isEmpty()) return null;

        return ['count' => $rows->count(), 'rows' => $rows->map(fn ($r) => [
            'who' => trim($r->first_name . ' ' . $r->last_name),
            'what' => 'Report card not written',
            'detail' => 'leaving ' . substr((string) $r->withdrawn_at, 0, 10),
        ])->all()];
    }

    /** Completed forms in the window, and who completed them. */
    private static function forms(array $c): ?array
    {
        $people = [];
        $total = 0;
        if (Schema::hasTable('managed_form_signoffs')) {
            $cols = Schema::getColumnListing('managed_form_signoffs');
            $userCol = in_array('user_id', $cols) ? 'user_id' : (in_array('signed_by_id', $cols) ? 'signed_by_id' : null);
            $dateCol = in_array('signed_at', $cols) ? 'signed_at' : 'created_at';
            if ($userCol) {
                foreach (DB::table('managed_form_signoffs as s')->leftJoin('users as u', 'u.id', '=', 's.' . $userCol)
                    ->whereDate('s.' . $dateCol, '>=', $c['from'])->whereDate('s.' . $dateCol, '<=', $c['to'])
                    ->get(['u.first_name', 'u.last_name']) as $r) {
                    $n = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: 'Unknown';
                    $people[$n] = ($people[$n] ?? 0) + 1;
                    $total++;
                }
            }
        }
        if (Schema::hasTable('custom_form_responses')) {
            $cols = Schema::getColumnListing('custom_form_responses');
            $dateCol = in_array('submitted_at', $cols) ? 'submitted_at' : 'created_at';
            $total += DB::table('custom_form_responses')
                ->whereDate($dateCol, '>=', $c['from'])->whereDate($dateCol, '<=', $c['to'])->count();
        }
        if (! $total) return null;
        arsort($people);
        return ['count' => $total, 'people' => array_slice($people, 0, 6, true)];
    }

    /** Educators scoring low, with something actionable rather than just a number. */
    /**
     * Days nobody closed: children still signed in, and staff never clocked out.
     *
     * The most perishable item in the digest. An hour after the fact somebody remembers
     * when the child left; a day later it is a guess, and by then the automatic sign-off
     * has stamped a time no one witnessed and the attendance record is fiction.
     */
    private static function openDays(array $c): ?array
    {
        $rows = [];

        // Children whose LAST event in the window was a check-in. The last event decides
        // it — a child who left and came back has both, and counting check-outs alone
        // would call them absent.
        $events = DB::table('check_events as e')
            ->join('children as ch', 'ch.id', '=', 'e.child_id')
            ->join('families as f', 'f.id', '=', 'ch.family_id')
            ->join('centres as ce', 'ce.id', '=', 'f.centre_id')
            ->whereIn('f.centre_id', $c['centres'])
            ->where('e.occurred_at', '>=', \App\Support\AgencyTime::spanRange($c['agency'], $c['from'], $c['to'])[0])
            ->where('e.occurred_at', '<', \App\Support\AgencyTime::spanRange($c['agency'], $c['from'], $c['to'])[1])
            ->whereNull('ch.deleted_at')
            ->tap(fn ($q) => \App\Support\Live::children($q, 'ch'))
            ->orderBy('e.occurred_at')
            ->get(['e.child_id', 'e.event_type', 'e.occurred_at', 'ch.first_name', 'ch.last_name', 'ce.name as centre']);

        $last = [];
        foreach ($events as $ev) {
            $last[$ev->child_id] = $ev;
        }
        $stillIn = array_filter($last, fn ($e) => $e->event_type === 'check_in');

        foreach (array_slice($stillIn, 0, 8) as $e) {
            $rows[] = [
                'who' => trim($e->first_name . ' ' . ($e->last_name ?? '')),
                'what' => 'signed in but never signed out',
                'detail' => $e->centre,
            ];
        }

        // Staff whose punch was closed for them, or is still open.
        $punches = DB::table('time_punches as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->whereIn('p.centre_id', $c['centres'])
            ->where('p.punched_in_at', '>=', \App\Support\AgencyTime::spanRange($c['agency'], $c['from'], $c['to'])[0])
            ->where('p.punched_in_at', '<', \App\Support\AgencyTime::spanRange($c['agency'], $c['from'], $c['to'])[1])
            ->where(function ($q) {
                $q->whereNull('p.punched_out_at')->orWhere('p.source', 'auto');
            })
            ->limit(8)
            ->get(['u.first_name', 'u.last_name', 'p.punched_out_at', 'p.source']);

        foreach ($punches as $p) {
            $rows[] = [
                'who' => trim($p->first_name . ' ' . ($p->last_name ?? '')),
                'what' => $p->punched_out_at ? 'was clocked out automatically' : 'is still clocked in',
                'detail' => $p->punched_out_at ? 'hours may be wrong' : 'no clock-out yet',
            ];
        }

        if (! $rows) {
            return null;
        }

        return ['rows' => $rows, 'count' => count($stillIn) + $punches->count()];
    }

    /**
     * How each educator is doing, from what they actually did.
     *
     * Three parts, each shown in the email, because a director has to be able to say why
     * somebody scored what they did:
     *   recording (60) — observations and care moments, relative to the busiest educator
     *   clock-outs (20) — punches they closed themselves rather than the system closing
     *   sign-outs  (20) — children at their centre whose day was closed properly
     *
     * Relative rather than absolute: a fair target depends on room size and age group,
     * and the useful question is who is furthest from what this agency manages in practice.
     */
    private static function scorecard(array $c): ?array
    {
        $educators = DB::table('role_assignments as ra')
            ->join('users as u', 'u.id', '=', 'ra.user_id')
            ->where('ra.active', true)->where('ra.agency_id', $c['agency'])
            ->when(! empty($c['scoped']), fn ($q) => $q->whereIn('ra.centre_id', $c['centres']))
            ->whereIn('ra.role', ['educator', 'home_visitor'])
            ->whereNull('u.deleted_at')
            ->distinct()
            ->get(['u.id', 'u.first_name', 'u.last_name', 'ra.centre_id']);
        if ($educators->isEmpty()) {
            return null;
        }

        $from = $c['from'];
        $to = $c['to'];
        /* Resolved ONCE for the whole scorecard: these columns are instants and this
           method loops over every educator, so an inline call per bound would be two
           extra queries per person. */
        [$spanFrom, $spanTo] = \App\Support\AgencyTime::spanRange($c['agency'], $from, $to);
        $stats = [];

        foreach ($educators as $u) {
            $obs = DB::table('observations')->where('recorded_by_id', $u->id)
                ->where('observed_at', '>=', $spanFrom)->where('observed_at', '<', $spanTo)->count();

            $care = 0;
            if (Schema::hasTable('daily_care_logs')) {
                $care += DB::table('daily_care_logs')->where('recorded_by_id', $u->id)
                    ->where('occurred_at', '>=', $spanFrom)->where('occurred_at', '<', $spanTo)->count();
            }
            $care += DB::table('daily_events')->where('recorded_by_id', $u->id)
                ->where('occurred_at', '>=', $spanFrom)->where('occurred_at', '<', $spanTo)->count();

            $punches = DB::table('time_punches')->where('user_id', $u->id)
                ->where('punched_in_at', '>=', $spanFrom)->where('punched_in_at', '<', $spanTo)->count();
            $clean = DB::table('time_punches')->where('user_id', $u->id)
                ->where('punched_in_at', '>=', $spanFrom)->where('punched_in_at', '<', $spanTo)
                ->whereNotNull('punched_out_at')->where(fn ($q) => $q->where('source', '!=', 'auto')->orWhereNull('source'))
                ->count();

            $stats[$u->id] = [
                'who' => trim($u->first_name . ' ' . ($u->last_name ?? '')),
                'activity' => $obs + $care,
                'obs' => $obs,
                'care' => $care,
                'punches' => $punches,
                'clean' => $clean,
                'centre' => $u->centre_id,
            ];
        }

        // Nobody recorded anything and nobody clocked in: there is no signal, and inventing
        // a league table out of zeroes would be worse than saying nothing.
        $best = max(array_map(fn ($s) => $s['activity'], $stats)) ?: 0;
        if ($best === 0) {
            return null;
        }

        // Sign-out completion per centre: days a PERSON closed, against every day opened.
        // Shared by everyone at that centre, which is why the email calls it a centre
        // figure rather than presenting it as one educator's own.
        $signOut = [];
        foreach (array_unique(array_filter(array_column($stats, 'centre'))) as $centreId) {
            $opened = DB::table('check_events as e')
                ->join('children as ch', 'ch.id', '=', 'e.child_id')
                ->join('families as f', 'f.id', '=', 'ch.family_id')
                ->where('f.centre_id', $centreId)->where('e.event_type', 'check_in')
                ->where('e.occurred_at', '>=', $spanFrom)->where('e.occurred_at', '<', $spanTo)
                ->count();
            $byHand = DB::table('check_events as e')
                ->join('children as ch', 'ch.id', '=', 'e.child_id')
                ->join('families as f', 'f.id', '=', 'ch.family_id')
                ->where('f.centre_id', $centreId)->where('e.event_type', 'check_out')
                ->where('e.occurred_at', '>=', $spanFrom)->where('e.occurred_at', '<', $spanTo)
                ->where(function ($q) {
                    $q->whereNull('e.notes')->orWhere('e.notes', 'not like', '%Auto sign-off%');
                })
                ->count();
            // Nothing opened is not a failure — a centre closed for the period scores full.
            $signOut[$centreId] = $opened > 0 ? min(1, $byHand / $opened) : 1.0;
        }

        $rows = [];
        foreach ($stats as $s) {
            $recording = (int) round(min(1, $s['activity'] / $best) * 60);
            $clocking = $s['punches'] > 0 ? (int) round($s['clean'] / $s['punches'] * 20) : 20;
            // No punches at all is not a failing — a home visitor may never clock in — so
            // the clock-out share is treated as met rather than zero.
            $signRate = $signOut[$s['centre']] ?? 1.0;
            $signing = (int) round($signRate * 20);
            $score = $recording + $clocking + $signing;

            $rows[] = [
                'who' => $s['who'],
                'score' => min(100, $score),
                'detail' => $s['obs'] . ' obs, ' . $s['care'] . ' logs'
                    . ($s['punches'] ? ', ' . $s['clean'] . '/' . $s['punches'] . ' clock-outs' : '')
                    . ', ' . round($signRate * 100) . '% signed out',
                'tip' => self::scoreTip($score, $s + ['sign_rate' => $signRate]),
            ];
        }

        usort($rows, fn ($a, $b) => $a['score'] <=> $b['score']);

        return ['rows' => $rows, 'count' => count($rows)];
    }

    /** Advice matched to what is actually low, not the same paragraph under every name. */
    private static function scoreTip(int $score, array $s): string
    {
        if ($s['punches'] > 0 && $s['clean'] / $s['punches'] < 0.7) {
            return 'Mostly a clock-out habit — hours are being closed by the system, which makes timesheets unreliable.';
        }
        if (($s['sign_rate'] ?? 1) < 0.7) {
            return 'Children at this centre are often left signed in — attendance and ratio records are built from those times.';
        }
        if ($score >= 85) {
            return 'Doing well. Worth saying so at the next check-in.';
        }
        if ($s['obs'] === 0) {
            return 'No observations this period. One per child per week is the single biggest lift, and families notice them.';
        }
        if ($score < 55) {
            return 'Little of the day is being recorded. Care logs take seconds at the time and minutes at the end.';
        }

        return 'Close to the mark — a short note on each care log turns a tick into something a parent can read.';
    }

    /**
     * NEW PROVIDERS STILL SETTING UP (weekly only, 2026-10-09).
     *
     * Anthony: "add in weekly admin/director email to remind about new provider not
     * completing their profile/onboarding and any actions for admin/director to complete".
     *
     * Who: each open centre that is still 'onboarding' or was added in the last
     * NEW_DAYS, and each educator added to one of our centres in that window. For each,
     * two lists — what the PROVIDER still has to do, and what the OFFICE has to do —
     * and only items that are actually outstanding. A provider with nothing left drops
     * out, so the section empties itself as people finish.
     */
    public const NEW_DAYS = 30;

    private static function onboarding(array $c): ?array
    {
        if (empty($c['weekly'])) return null;
        $since = Carbon::parse($c['to'])->subDays(self::NEW_DAYS)->toDateTimeString();
        $today = Carbon::parse($c['to'])->toDateString();

        $centres = DB::table('centres')->whereIn('id', $c['centres'])
            ->where(fn ($q) => $q->where('status', 'onboarding')->orWhere('created_at', '>=', $since))
            ->get(['id', 'name', 'status', 'license_number', 'supervisor_first_name', 'supervisor_last_name', 'address_line1', 'created_at'])
            ->keyBy('id');
        // Educators new to one of our centres — the provider of a home childcare, or staff at a centre.
        $people = DB::table('role_assignments as ra')->join('users as u', 'u.id', '=', 'ra.user_id')
            ->whereIn('ra.centre_id', $c['centres'])->where('ra.active', 1)->where('ra.role', 'educator')
            ->whereNull('u.deleted_at')->whereNotIn('u.status', ['deactivated', 'suspended'])
            // Not a supervisor placed in rooms for access (Not on the staff rota), nor a
            // floater who is on three or more centres — neither is a new provider.
            ->where('u.rota_exempt', false)
            ->whereRaw('(select count(distinct ra2.centre_id) from role_assignments ra2 where ra2.user_id = u.id and ra2.active = 1 and ra2.role = ?) < 3', ['educator'])
            ->where(fn ($q) => $q->where('u.created_at', '>=', $since)->orWhereIn('ra.centre_id', $centres->keys()->all()))
            ->get(['u.id', 'u.first_name', 'u.last_name', 'u.status', 'u.onboarded_at', 'u.last_login_at', 'u.photo_url',
                'u.phone', 'u.created_at', 'ra.centre_id']);
        if ($centres->isEmpty() && $people->isEmpty()) return null;

        $ids = $people->pluck('id')->unique()->all();
        $signed = $ids ? DB::table('signed_documents')->whereIn('signer_user_id', $ids)->distinct()->pluck('signer_user_id')->flip() : collect();
        $checks = $ids ? DB::table('background_checks')->whereIn('user_id', $ids)->where('agency_id', $c['agency'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $today))
            ->distinct()->pluck('user_id')->flip() : collect();
        $firstAid = $ids ? DB::table('staff_certifications')->whereIn('user_id', $ids)
            ->where(fn ($q) => $q->whereNull('active')->orWhere('active', 1))
            ->whereIn('cert_type', ['First_Aid', 'CPR', 'First Aid', 'first_aid'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $today))
            ->distinct()->pluck('user_id')->flip() : collect();
        // One-time forms sent to them and never completed (recurring daily forms are not onboarding).
        $formsOwed = [];
        if ($ids && Schema::hasTable('managed_form_recipients')) {
            foreach (DB::table('managed_form_recipients as r')->join('managed_forms as f', 'f.id', '=', 'r.managed_form_id')
                ->whereIn('r.user_id', $ids)->where('f.active', 1)->where(fn ($q) => $q->whereNull('f.reusable')->orWhere('f.reusable', 0))
                ->whereNotExists(fn ($q) => $q->from('managed_form_signoffs as s')->whereColumn('s.managed_form_id', 'r.managed_form_id')->whereColumn('s.user_id', 'r.user_id'))
                ->get(['r.user_id', 'f.title']) as $f) {
                $formsOwed[(int) $f->user_id][] = (string) $f->title;
            }
        }
        $rooms = DB::table('rooms')->whereIn('centre_id', $c['centres'])->where(fn ($q) => $q->whereNull('active')->orWhere('active', 1))
            ->select('centre_id', DB::raw('count(*) n'))->groupBy('centre_id')->pluck('n', 'centre_id');
        $visitors = DB::table('role_assignments')->whereIn('centre_id', $c['centres'])->where('active', 1)->where('role', 'home_visitor')
            ->distinct()->pluck('centre_id')->flip();
        $kids = DB::table('enrollments as e')->join('rooms as r', 'r.id', '=', 'e.room_id')->join('children as ch', 'ch.id', '=', 'e.child_id')
            ->tap(fn ($q) => \App\Support\Live::enrolments($q, 'e', $today))
            ->tap(fn ($q) => \App\Support\Live::enrolledChildren($q, 'ch'))
            ->whereIn('r.centre_id', $c['centres'])->select('r.centre_id', DB::raw('count(distinct ch.id) n'))->groupBy('r.centre_id')->pluck('n', 'r.centre_id');

        $fmt = fn ($d) => $d ? Carbon::parse($d)->format('j M') : '';
        $cards = [];
        // Office actions per centre, once per centre.
        $officeFor = function ($ctr) use ($rooms, $visitors, $kids) {
            $o = [];
            if (($ctr->status ?? '') === 'onboarding') $o[] = 'Set the centre to Active once setup is complete';
            if (trim((string) $ctr->license_number) === '') $o[] = 'Add the licence / agreement number';
            if (trim((string) $ctr->supervisor_first_name . (string) $ctr->supervisor_last_name) === '') $o[] = 'Fill in the provider (owner) name';
            if (trim((string) $ctr->address_line1) === '') $o[] = 'Add the home address';
            if (empty($rooms[$ctr->id])) $o[] = 'Set up a room';
            if (! isset($visitors[$ctr->id])) $o[] = 'Assign a home visitor';
            if (empty($kids[$ctr->id])) $o[] = 'No children placed yet';
            return $o;
        };
        $seenCentre = [];
        $seenPerson = [];
        foreach ($people->sortByDesc('created_at') as $p) {
            if (isset($seenPerson[$p->id])) continue;   // one card per person
            $seenPerson[$p->id] = true;
            $mine = []; $office = [];
            if (in_array($p->status, ['invited', 'not_invited'], true) || ! $p->last_login_at) {
                $mine[] = 'Accept the invitation and sign in (added ' . $fmt($p->created_at) . ')';
            } elseif (! $p->onboarded_at) {
                $mine[] = 'Finish the onboarding steps in the portal';
            }
            if (! $p->photo_url) $mine[] = 'Add a profile photo';
            if (! $p->phone) $mine[] = 'Add a phone number';
            if (! isset($signed[$p->id])) $mine[] = 'Sign the provider agreement';
            if (! empty($formsOwed[$p->id])) {
                $n = count($formsOwed[$p->id]);
                $mine[] = 'Complete ' . $n . ' form' . ($n === 1 ? '' : 's') . ': ' . implode(', ', array_slice($formsOwed[$p->id], 0, 3)) . ($n > 3 ? '…' : '');
            }
            if (! isset($checks[$p->id])) $office[] = 'Record a current vulnerable sector check';
            if (! isset($firstAid[$p->id])) $office[] = 'Record a current First Aid / CPR certificate';
            $ctr = $centres[$p->centre_id] ?? null;
            if ($ctr && ! isset($seenCentre[$ctr->id])) { $office = array_merge($office, $officeFor($ctr)); $seenCentre[$ctr->id] = true; }
            if (! $mine && ! $office) continue;
            $cards[] = [
                'who' => trim($p->first_name . ' ' . $p->last_name),
                'where' => $ctr ? (string) $ctr->name : (string) DB::table('centres')->where('id', $p->centre_id)->value('name'),
                'since' => 'added ' . $fmt($p->created_at),
                'provider' => $mine, 'office' => $office,
            ];
        }
        // A new centre with nobody on it yet still has office work.
        foreach ($centres as $ctr) {
            if (isset($seenCentre[$ctr->id])) continue;
            $office = array_merge(['Add the provider and send their invitation'], $officeFor($ctr));
            $cards[] = ['who' => (string) $ctr->name, 'where' => 'No provider account yet', 'since' => 'added ' . $fmt($ctr->created_at),
                'provider' => [], 'office' => $office];
        }
        if (! $cards) return null;

        return ['count' => count($cards), 'cards' => array_slice($cards, 0, 12)];
    }

    private static function educators(array $c): ?array
    {
        if (! Schema::hasTable('engagement_scores')) return null;
        $cols = Schema::getColumnListing('engagement_scores');
        $scoreCol = in_array('score', $cols) ? 'score' : (in_array('value', $cols) ? 'value' : null);
        $userCol = in_array('user_id', $cols) ? 'user_id' : (in_array('educator_id', $cols) ? 'educator_id' : null);
        if (! $scoreCol || ! $userCol) return null;

        $rows = DB::table('engagement_scores as e')->join('users as u', 'u.id', '=', 'e.' . $userCol)
            ->whereDate('e.created_at', '>=', Carbon::parse($c['from'])->subDays(30)->toDateString())
            ->groupBy('u.id', 'u.first_name', 'u.last_name')
            ->selectRaw('u.first_name, u.last_name, AVG(e.' . $scoreCol . ') avg_score, COUNT(*) n')
            ->orderBy('avg_score')->limit(4)->get();
        if ($rows->isEmpty()) return null;

        // Tips are matched to the score band, so the advice changes with the problem
        // rather than being the same paragraph under every name.
        $tip = function (float $s): string {
            if ($s < 40) return 'Start with one observation per child per week — the score is mostly driven by how much of the day gets recorded.';
            if ($s < 60) return 'Photos and daily logs lift this fastest: families notice them, and they take seconds at the time rather than minutes at the end.';
            if ($s < 75) return 'Close to the mark. Adding a short note to each care log turns a tick into something a parent can read.';
            return 'Doing well — worth saying so at the next check-in.';
        };
        return ['rows' => $rows->map(fn ($r) => [
            'who' => trim($r->first_name . ' ' . $r->last_name),
            'score' => round((float) $r->avg_score),
            'tip' => $tip((float) $r->avg_score),
        ])->all()];
    }
}
