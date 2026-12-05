<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA INCIDENT STEPS (2026-12-05, Anthony: centres first). Only for agencies whose jurisdiction is CA-NS; the
 * rules are the CA-NS profile's 'incident' block (App\Support\Jurisdictions). Alberta keeps its own class
 * (App\Support\AlbertaIncidents), untouched. Each incident has one category, kept in incident_ns:
 *
 *  NOTABLE SITUATION (Reg. s.30A; the default): medical help and the parents told at once; a summary report signed by
 *    each staff member involved, with a place for the parent's signature (or a note that they declined), filed in each
 *    affected child's file. One incident = one child here, so the summary report is per child, other children's names
 *    kept out (NovaScotiaIncidents::mask).
 *  SERIOUS INCIDENT (s.30B, 5 kinds): as above, plus the licensee told within 24 hours, the Department advised within
 *    24 hours (a family home: the agency, within 24 hours of learning of it - agency_aware_at), and the summary report
 *    in the child's file within 7 days.
 *  SUSPECTED ABUSE by staff or a care provider (s.30 and the Department's abuse protocol): NOT the serious-incident
 *    steps - a report to child protection (Department of Community Services, or Mi'kmaw Family and Children's Services)
 *    at once. Whether the Department must also be told is recorded but not timed (the protocol could not be read).
 *
 * "Immediately" steps carry no due time: they are open until recorded, and the deadline job rings once. Every time
 * shown is in the agency's timezone; the clock starts when it happened (occurred_at, a wall-clock time).
 */
final class NovaScotiaIncidents
{
    public const CATEGORIES = ['notable', 'serious', 'abuse'];

    public static function applies(?int $agencyId): bool
    {
        return $agencyId && Jurisdictions::codeFor($agencyId) === 'CA-NS';
    }

    public static function config(): array
    {
        return (array) (Jurisdictions::profile('CA-NS')['incident'] ?? []);
    }

    public static function record(int $incidentId): ?object
    {
        return DB::table('incident_ns')->where('incident_id', $incidentId)->first();
    }

    /** The category: what was recorded, else 'serious' for an incident filed as serious, else 'notable'. */
    public static function category(object $incident, ?object $rec): string
    {
        if ($rec && in_array($rec->category, self::CATEGORIES, true)) return $rec->category;

        return (! empty($incident->is_serious_occurrence) || ($incident->incident_type ?? '') === 'serious_occurrence') ? 'serious' : 'notable';
    }

    public static function isFamilyHome(object $incident): bool
    {
        $c = AlbertaIncidents::centreOf($incident);

        return $c && DB::table('centres')->where('id', $c)->value('license_type') === 'ns_fh_home';
    }

    /** Signatures of staff involved: the person who filed it, then everyone who signed here. */
    public static function staffSignatures(object $incident, string $tz): array
    {
        $out = [];
        if (! empty($incident->recorder_signed_at)) {
            $out[] = ['name' => $incident->recorder_signed_name ?: 'The person who filed it', 'at' => Carbon::parse($incident->recorder_signed_at)->setTimezone($tz)->toIso8601String(),
                'role' => 'Filed the report', 'user_id' => (int) $incident->recorded_by_id];
        }
        foreach (DB::table('incident_staff_signatures')->where('incident_id', $incident->id)->orderBy('signed_at')->get() as $s) {
            $out[] = ['name' => $s->signed_name, 'at' => Carbon::parse($s->signed_at)->setTimezone($tz)->toIso8601String(), 'role' => 'Staff involved', 'user_id' => (int) $s->user_id];
        }

        return $out;
    }

    /** The parent's signature on the report (their acknowledgment with a drawn signature), if any. */
    public static function parentSigned(object $incident, string $tz): ?string
    {
        $at = DB::table('incident_acknowledgments')->where('incident_id', $incident->id)->whereNotNull('signature_data')->min('signed_at');

        return $at ? Carbon::parse($at)->setTimezone($tz)->toIso8601String() : null;
    }

    /** The Nova Scotia block for one incident, or null when the agency is not Nova Scotia. ISO times with the agency's offset. */
    public static function summary(object $incident, ?int $agencyId = null): ?array
    {
        $agencyId = $agencyId ?: AlbertaIncidents::agencyOf($incident);
        if (! self::applies($agencyId)) return null;
        $cfg = self::config();
        $tz = AgencyTime::tz($agencyId) ?: 'America/Halifax';
        $rec = self::record((int) $incident->id);
        $cat = self::category($incident, $rec);
        $home = self::isFamilyHome($incident);
        $now = now();
        $iso = fn ($v) => $v ? Carbon::parse($v)->setTimezone($tz)->toIso8601String() : null;
        $state = fn ($done, $due) => $done ? 'done' : ($due && $now->gt($due) ? 'overdue' : 'due');
        $occurred = AlbertaIncidents::occurredAt($incident, $tz);
        $types = (array) ($cfg['serious_types'] ?? []);
        $type = $rec->serious_type ?? null;

        $out = ['applies' => true, 'category' => $cat, 'category_recorded' => (bool) $rec, 'categories' => (array) ($cfg['categories'] ?? []),
            'serious_type' => $type, 'serious_label' => $type ? ($types[$type] ?? $type) : null, 'serious_types' => $types,
            'referral_agencies' => (array) ($cfg['referral_agencies'] ?? []), 'report_to' => $cfg['report_to'] ?? null,
            'family_home' => $home, 'tz' => $tz, 'confirm' => $cat === 'abuse' ? ($cfg['confirm'] ?? null) : null,
            'staff_signatures' => self::staffSignatures($incident, $tz), 'steps' => []];

        $parentsDone = $incident->parent_notified_at ?? ($rec->parents_notified_at ?? null);
        $out['steps'][] = ['key' => 'parents', 'label' => 'Parents told', 'rule' => 'Immediately - get any medical help needed first',
            'due' => null, 'immediate' => true, 'done' => $iso($rec->parents_notified_at ?? $parentsDone), 'state' => $parentsDone ? 'done' : 'due'];

        if ($cat === 'abuse') {
            $agencies = (array) ($cfg['referral_agencies'] ?? []);
            $out['steps'][] = ['key' => 'referral', 'label' => 'Reported to child protection',
                'rule' => 'Immediately - the duty to report under the Children and Family Services Act, and the Department\'s abuse protocol',
                'due' => null, 'immediate' => true, 'done' => $iso($rec->referral_at ?? null), 'state' => ! empty($rec->referral_at) ? 'done' : 'due',
                'agency' => $rec->referral_agency ?? null, 'agency_label' => ! empty($rec->referral_agency) ? ($agencies[$rec->referral_agency] ?? $rec->referral_agency) : null,
                'reference' => $rec->referral_reference ?? null];
            $out['steps'][] = ['key' => 'protocol_department', 'label' => 'Department told, as the abuse protocol says', 'rule' => 'Follow the protocol - confirm the timing with your Early Childhood Development office',
                'due' => null, 'optional' => true, 'done' => $iso($rec->protocol_department_at ?? null), 'state' => ! empty($rec->protocol_department_at) ? 'done' : 'due'];
        }

        if ($cat === 'serious') {
            $lHours = (int) ($cfg['licensee_hours'] ?? 24);
            $dHours = (int) ($cfg['department_hours'] ?? 24);
            $licDue = $occurred->copy()->addHours($lHours);
            $depFrom = ($home && ! empty($rec->agency_aware_at)) ? Carbon::parse($rec->agency_aware_at)->setTimezone($tz) : $occurred;
            $depDue = $depFrom->copy()->addHours($dHours);
            $out['steps'][] = ['key' => 'licensee', 'label' => 'Licensee told', 'rule' => 'Within ' . $lHours . ' hours',
                'due' => $iso($licDue), 'done' => $iso($rec->licensee_notified_at ?? null), 'state' => $state($rec->licensee_notified_at ?? null, $licDue)];
            $out['steps'][] = ['key' => 'department', 'label' => 'Department advised', 'rule' => $home
                    ? 'The agency, within ' . $dHours . ' hours of learning of it'
                    : 'Within ' . $dHours . ' hours - your regional Early Childhood Development office',
                'due' => $iso($depDue), 'done' => $iso($rec->department_advised_at ?? null), 'state' => $state($rec->department_advised_at ?? null, $depDue),
                'method' => $rec->department_method ?? null, 'reference' => $rec->department_reference ?? null,
                'aware_at' => $home ? $iso($rec->agency_aware_at ?? null) : null];
        }

        if ($cat !== 'abuse') {
            $sigs = count($out['staff_signatures']);
            $out['steps'][] = ['key' => 'staff_signed', 'label' => 'Signed by each staff member involved',
                'rule' => 'Everyone involved signs the summary report (' . $sigs . ' signed so far)', 'due' => null,
                'done' => $iso($rec->staff_signed_at ?? null), 'state' => ! empty($rec->staff_signed_at) ? 'done' : 'due', 'count' => $sigs];
            $pSigned = self::parentSigned($incident, $tz);
            $declined = $rec->parent_declined_at ?? null;
            $out['steps'][] = ['key' => 'parent_signed', 'label' => 'Parent signed the report', 'rule' => 'The parent signs to say they have seen it - or note that they would not',
                'due' => null, 'done' => $pSigned ?: $iso($declined), 'state' => ($pSigned || $declined) ? 'done' : 'due',
                'declined' => ! $pSigned && $declined, 'declined_reason' => $rec->parent_declined_reason ?? null];
            $sumDue = $cat === 'serious' ? $occurred->copy()->startOfDay()->addDays((int) ($cfg['summary_days'] ?? 7))->endOfDay() : null;
            $out['steps'][] = ['key' => 'summary_filed', 'label' => 'Summary report placed in the child\'s file',
                'rule' => $cat === 'serious' ? 'Within ' . (int) ($cfg['summary_days'] ?? 7) . ' days' : 'As soon as reasonably possible',
                'due' => $iso($sumDue), 'done' => $iso($rec->summary_filed_at ?? null), 'state' => $state($rec->summary_filed_at ?? null, $sumDue)];
        }
        $req = array_filter($out['steps'], fn ($s) => empty($s['optional']));
        $out['open'] = count(array_filter($req, fn ($s) => $s['state'] !== 'done'));
        $out['overdue'] = count(array_filter($req, fn ($s) => $s['state'] === 'overdue'));

        return $out;
    }

    /**
     * Other children's names out of a text for this child's copy: every enrolled child of the same location (first, last,
     * preferred and full names), except this child, becomes "another child". Whole words, any case.
     */
    public static function mask(?string $text, object $incident): ?string
    {
        if ($text === null || $text === '') return $text;
        static $cache = [];
        $centre = AlbertaIncidents::centreOf($incident);
        $key = $centre . ':' . $incident->child_id;
        if (! isset($cache[$key])) {
            $names = [];
            $rows = DB::table('children as c')->join('families as f', 'f.id', '=', 'c.family_id')->where('f.centre_id', $centre ?: 0)
                ->where('c.id', '<>', (int) $incident->child_id)->get(['c.first_name', 'c.last_name', 'c.preferred_name']);
            $mine = DB::table('children')->where('id', $incident->child_id)->first(['first_name', 'last_name', 'preferred_name']);
            $own = array_map('mb_strtolower', array_filter([$mine->first_name ?? null, $mine->last_name ?? null, $mine->preferred_name ?? null]));
            foreach ($rows as $r) {
                foreach ([trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')), trim(($r->preferred_name ?? '') . ' ' . ($r->last_name ?? '')),
                    $r->first_name, $r->preferred_name, $r->last_name] as $nm) {
                    $nm = trim((string) $nm);
                    if (mb_strlen($nm) < 2 || in_array(mb_strtolower($nm), $own, true)) continue;
                    $names[$nm] = mb_strlen($nm);
                }
            }
            arsort($names);   // longest first: "Mia Chen" before "Mia"
            $cache[$key] = array_keys($names);
        }
        foreach (array_chunk($cache[$key], 200) as $chunk) {
            $re = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(fn ($n) => preg_quote($n, '/'), $chunk)) . ')(?![\p{L}\p{N}])/iu';
            $text = preg_replace($re, 'another child', $text) ?? $text;
        }

        return $text;
    }

    /** The admin bell's feed: one line per open timed step (serious incidents) and per open "immediately" step. */
    public static function feed(\Illuminate\Http\Request $request, bool $unscoped, array $agencyIds): array
    {
        if ($unscoped) return [];
        $out = [];
        foreach (array_unique(array_map('intval', array_filter($agencyIds))) as $aid) {
            if (! self::applies($aid)) continue;
            $s = StaffSubmissionsFeed::centreScope($request, $aid);
            $open = Live::centreIds($aid);
            $centres = $s === null ? $open : array_values(array_intersect(array_map('intval', $s), $open));
            foreach (self::openIncidentIds($centres) as $id) {
                $inc = \App\Models\Incident::find($id);
                $sum = $inc ? self::summary($inc, $aid) : null;
                if (! $sum || $sum['category'] === 'notable') continue;   // notable situations: no clock, no bell
                $kid = DB::table('children')->where('id', $inc->child_id)->value('first_name') ?: 'a child';
                foreach ($sum['steps'] as $st) {
                    if ($st['state'] === 'done' || ! empty($st['optional']) || (empty($st['due']) && empty($st['immediate']))) continue;
                    $what = $sum['category'] === 'abuse' ? 'Suspected abuse' : ($sum['serious_label'] ?: 'Serious incident');
                    $out[] = ['type' => 'incident_deadline', 'icon' => "\u{23F0}",
                        'text' => ($st['state'] === 'overdue' ? 'Overdue — ' : 'Due — ') . $st['label'] . ' (' . $what . ', ' . $kid . ')',
                        'when' => Carbon::parse($st['state'] === 'overdue' ? $st['due'] : now())->utc()->format('Y-m-d H:i:s'),
                        'link' => '#incident-detail?id=' . $id, 'avatar' => null, 'device' => null];
                }
            }
        }

        return $out;
    }

    /** Recent incidents at these locations that are serious or suspected abuse (as filed, or as recorded), children still with us. */
    public static function openIncidentIds(array $centres): array
    {
        $q = DB::table('incidents as i')->join('children as ch', 'ch.id', '=', 'i.child_id')->join('families as f', 'f.id', '=', 'ch.family_id')
            ->leftJoin('incident_ns as n', 'n.incident_id', '=', 'i.id')
            ->whereIn('f.centre_id', $centres ?: [0])->where('i.created_at', '>=', now()->subDays(60))
            ->where(fn ($w) => $w->whereIn('n.category', ['serious', 'abuse'])
                ->orWhere(fn ($x) => $x->whereNull('n.id')->where(fn ($y) => $y->where('i.is_serious_occurrence', 1)->orWhere('i.incident_type', 'serious_occurrence'))));
        Live::children($q, 'ch');

        return $q->orderByDesc('i.id')->limit(40)->pluck('i.id')->map(fn ($v) => (int) $v)->all();
    }
}
