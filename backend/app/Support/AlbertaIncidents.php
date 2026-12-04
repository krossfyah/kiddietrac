<?php

namespace App\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ALBERTA REPORTABLE INCIDENTS (2026-12-04, Anthony: family day homes first).
 *
 * Only for agencies whose jurisdiction is CA-AB. An incident marked with one of the profile's
 * reportable types (Jurisdictions CA-AB incident.reportable_types, FDH Standards 8 / 10A) must be:
 *   1. reported to Child Care Connect immediately on learning of it (phone/email); within 24 hours
 *      if that is not possible  -> incidents.reported_to_ministry_at (+ method, reference, who);
 *   2. followed by the written Incident Report within 2 working days -> incidents.ministry_written_at.
 * If the ministry asks the agency to investigate (a day home):
 *   3. inspect within 2-5 working days of the request -> investigation_inspected_at;
 *   4. final written report within 12 working days of the incident -> investigation_final_at.
 * For the high-risk types (incident.onsite_notice.types):
 *   5. an on-site notice families can see within 1 business day -> onsite_notice_at (+ status posted / not_needed).
 * Working days skip weekends and Alberta general holidays (observed dates). The clock for 1 and 2
 * starts when the program learned of it: the time it happened (the program is told immediately).
 * Every time shown is in the agency's timezone.
 */
final class AlbertaIncidents
{
    /** Alberta general holidays (Employment Standards Code s.25): StatHolidays keys. Boxing Day / Heritage Day are optional there. */
    private const AB_HOLIDAYS = ['new-year', 'family-day', 'good-friday', 'victoria-day', 'canada-day', 'labour-day',
        'thanksgiving-ca', 'remembrance-day', 'christmas'];

    public static function applies(?int $agencyId): bool
    {
        return $agencyId && Jurisdictions::codeFor($agencyId) === 'CA-AB';
    }

    public static function config(): array
    {
        return (array) (Jurisdictions::profile('CA-AB')['incident'] ?? []);
    }

    public static function types(): array
    {
        return (array) (self::config()['reportable_types'] ?? []);
    }

    /** The agency an incident belongs to (child -> family -> centre -> agency; room as fallback). */
    public static function agencyOf(object $incident): ?int
    {
        $centre = DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')
            ->where('c.id', $incident->child_id)->value('f.centre_id');
        if (! $centre && ! empty($incident->room_id)) $centre = DB::table('rooms')->where('id', $incident->room_id)->value('centre_id');
        $a = $centre ? DB::table('centres')->where('id', $centre)->value('agency_id') : null;

        return $a ? (int) $a : null;
    }

    public static function centreOf(object $incident): ?int
    {
        $centre = DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')
            ->where('c.id', $incident->child_id)->value('f.centre_id');
        if (! $centre && ! empty($incident->room_id)) $centre = DB::table('rooms')->where('id', $incident->room_id)->value('centre_id');

        return $centre ? (int) $centre : null;
    }

    /** True when $day (Y-m-d) is a working day in Alberta. */
    public static function isWorkingDay(string $day): bool
    {
        $d = Carbon::parse($day);
        if ($d->isWeekend()) return false;
        static $hol = [];
        $y = (int) $d->year;
        if (! isset($hol[$y])) {
            $hol[$y] = [];
            foreach (StatHolidays::forYear($y, 'CA', ['remembrance-day']) as $h) {
                if (in_array($h['key'], self::AB_HOLIDAYS, true)) $hol[$y][$h['observed'] ?? $h['date']] = true;
            }
        }

        return ! isset($hol[$y][$d->toDateString()]);
    }

    /** The end of the Nth working day after $from (agency tz): 23:59:59 local, returned as a Carbon in that tz. */
    public static function workingDaysAfter(CarbonInterface $from, int $days, string $tz): Carbon
    {
        $d = Carbon::parse($from)->setTimezone($tz)->startOfDay();
        $n = 0;
        while ($n < $days) {
            $d->addDay();
            if (self::isWorkingDay($d->toDateString())) $n++;
        }

        return $d->endOfDay();
    }

    /**
     * The Alberta block for one incident: the type, each step with its due time / done time / state, the contact.
     * null when the agency is not Alberta. Times are ISO-8601 with the agency's offset.
     */
    public static function summary(object $incident, ?int $agencyId = null): ?array
    {
        $agencyId = $agencyId ?: self::agencyOf($incident);
        if (! self::applies($agencyId)) return null;
        $cfg = self::config();
        $tz = AgencyTime::tz($agencyId) ?: 'America/Edmonton';
        $type = $incident->ab_reportable_type ?? null;
        $types = self::types();
        $out = ['applies' => true, 'reportable_type' => $type, 'reportable_label' => $type ? ($types[$type] ?? $type) : null,
            'types' => $types, 'contact' => $cfg['contact'] ?? null, 'report_to' => $cfg['report_to'] ?? null,
            'police_or_cis' => $type && in_array($type, (array) ($cfg['police_or_cis_types'] ?? []), true),
            'steps' => [], 'tz' => $tz];
        if (! $type) return $out;

        $now = now();
        $iso = fn ($v) => $v ? Carbon::parse($v)->setTimezone($tz)->toIso8601String() : null;
        $state = fn ($done, $due) => $done ? 'done' : ($due && $now->gt($due) ? 'overdue' : 'due');
        $occurred = self::occurredAt($incident, $tz);

        $initialDue = $occurred->copy()->addHours((int) ($cfg['initial_hours'] ?? 24));
        $writtenDue = self::workingDaysAfter($occurred, (int) ($cfg['written_working_days'] ?? 2), $tz);
        $out['steps'][] = ['key' => 'initial', 'label' => 'Reported to ' . ($cfg['report_to'] ?? 'the ministry') . ' (phone or email)',
            'rule' => 'Immediately on learning of it — within 24 hours if that is not possible',
            'due' => $iso($initialDue), 'done' => $iso($incident->reported_to_ministry_at ?? null),
            'state' => $state($incident->reported_to_ministry_at ?? null, $initialDue),
            'method' => $incident->ministry_report_method ?? null, 'reference' => $incident->ministry_reference ?? null];
        $out['steps'][] = ['key' => 'written', 'label' => 'Written incident report sent',
            'rule' => 'Within ' . (int) ($cfg['written_working_days'] ?? 2) . ' working days',
            'due' => $iso($writtenDue), 'done' => $iso($incident->ministry_written_at ?? null),
            'state' => $state($incident->ministry_written_at ?? null, $writtenDue)];

        /* ON-SITE NOTICE (2026-12-04): for the high-risk types, a notice families can see within 1 business day. Built for
           day homes too (Anthony); 'not_needed' when licensing says it does not apply — that settles the step. */
        $on = (array) ($cfg['onsite_notice'] ?? []);
        if ($on && in_array($type, (array) ($on['types'] ?? []), true)) {
            $onDue = self::workingDaysAfter($occurred, (int) ($on['working_days'] ?? 1), $tz);
            $onStatus = $incident->onsite_notice_status ?? null;
            $out['steps'][] = ['key' => 'onsite_notice', 'label' => $on['label'] ?? 'On-site notice to families posted',
                'rule' => $on['rule'] ?? null, 'note' => $on['note'] ?? null,
                'due' => $iso($onDue), 'done' => $iso($incident->onsite_notice_at ?? null),
                'state' => $state($incident->onsite_notice_at ?? null, $onDue), 'status' => $onStatus,
                'not_needed' => $onStatus === 'not_needed'];
            $out['onsite_notice'] = true;
        }

        $inv = (array) ($cfg['investigation'] ?? []);
        if (! empty($incident->investigation_requested_at)) {
            $req = Carbon::parse($incident->investigation_requested_at);
            $inspectDue = self::workingDaysAfter($req, (int) ($inv['inspect_working_days_max'] ?? 5), $tz);
            $finalDue = self::workingDaysAfter($occurred, (int) ($inv['final_working_days'] ?? 12), $tz);
            $out['steps'][] = ['key' => 'investigation_requested', 'label' => 'Ministry asked the agency to investigate',
                'rule' => null, 'due' => null, 'done' => $iso($req), 'state' => 'done'];
            $out['steps'][] = ['key' => 'investigation_inspected', 'label' => 'Home inspected',
                'rule' => 'Within ' . (int) ($inv['inspect_working_days_min'] ?? 2) . '–' . (int) ($inv['inspect_working_days_max'] ?? 5) . ' working days of the request',
                'due' => $iso($inspectDue), 'done' => $iso($incident->investigation_inspected_at ?? null),
                'state' => $state($incident->investigation_inspected_at ?? null, $inspectDue)];
            $out['steps'][] = ['key' => 'investigation_final', 'label' => 'Final investigation report sent',
                'rule' => 'Within ' . (int) ($inv['final_working_days'] ?? 12) . ' working days of the incident',
                'due' => $iso($finalDue), 'done' => $iso($incident->investigation_final_at ?? null),
                'state' => $state($incident->investigation_final_at ?? null, $finalDue)];
        }
        $out['open'] = count(array_filter($out['steps'], fn ($s) => $s['state'] !== 'done'));
        $out['overdue'] = count(array_filter($out['steps'], fn ($s) => $s['state'] === 'overdue'));

        return $out;
    }

    /**
     * occurred_at is a WALL-CLOCK time in the agency's zone (the form's datetime-local, shown by fmtWall), not a UTC
     * instant — so it is read as local time in $tz. created_at (a real UTC instant) only when it is missing.
     */
    public static function occurredAt(object $incident, string $tz): Carbon
    {
        $raw = $incident->occurred_at ?? null;
        if ($raw instanceof CarbonInterface) $raw = $raw->format('Y-m-d H:i:s');
        if ($raw) return Carbon::parse((string) $raw, $tz);

        return Carbon::parse($incident->created_at ?? now())->setTimezone($tz);
    }

    /**
     * The admin bell's activity feed (AgencyController::activityFeed): one line per open Child Care Connect step, for the
     * caller's own centres in an Alberta agency (StaffSubmissionsFeed::centreScope, open centres, children still with us).
     * 'when' is the due time once overdue, otherwise now (an open step stays at the top until it is recorded);
     * nothing for the all-agencies view.
     */
    public static function feed(\Illuminate\Http\Request $request, bool $unscoped, array $agencyIds): array
    {
        if ($unscoped) return [];
        $out = [];
        foreach (array_unique(array_map('intval', array_filter($agencyIds))) as $aid) {
            if (! self::applies($aid)) continue;
            $s = StaffSubmissionsFeed::centreScope($request, $aid);
            $open = Live::centreIds($aid);
            $centres = $s === null ? $open : array_values(array_intersect(array_map('intval', $s), $open));
            $q = DB::table('incidents as i')->join('children as ch', 'ch.id', '=', 'i.child_id')->join('families as f', 'f.id', '=', 'ch.family_id')
                ->whereIn('f.centre_id', $centres ?: [0])->whereNotNull('i.ab_reportable_type')->where('i.created_at', '>=', now()->subDays(60));
            Live::children($q, 'ch');
            foreach ($q->orderByDesc('i.id')->limit(20)->get(['i.id', 'ch.first_name', 'ch.preferred_name']) as $r) {
                $inc = \App\Models\Incident::find($r->id);
                $sum = $inc ? self::summary($inc, $aid) : null;
                foreach (($sum['steps'] ?? []) as $st) {
                    if ($st['state'] === 'done' || empty($st['due'])) continue;
                    $kid = trim((string) ($r->preferred_name ?: $r->first_name)) ?: 'a child';
                    $out[] = ['type' => 'incident_deadline', 'icon' => "\u{23F0}",
                        'text' => ($st['state'] === 'overdue' ? 'Overdue — ' : 'Due — ') . $st['label'] . ' (' . $sum['reportable_label'] . ', ' . $kid . ')',
                        'when' => Carbon::parse($st['state'] === 'overdue' ? $st['due'] : now())->utc()->format('Y-m-d H:i:s'),
                        'link' => '#incident-detail?id=' . $r->id, 'avatar' => null, 'device' => null];
                }
            }
        }

        return $out;
    }

    /** Active directors of the incident's centre + active admins of its agency: who the deadline bell goes to. */
    public static function recipients(int $agencyId, ?int $centreId): array
    {
        return DB::table('role_assignments')->where('active', true)
            ->where(function ($q) use ($agencyId, $centreId) {
                $q->where(fn ($d) => $d->where('role', 'centre_director')->where('centre_id', $centreId ?: -1))
                  ->orWhere(fn ($a) => $a->where('role', 'agency_admin')->where('agency_id', $agencyId));
            })
            ->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
    }
}
