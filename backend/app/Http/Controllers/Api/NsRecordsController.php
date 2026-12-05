<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Support\AgencyTime;
use App\Support\CentreScope;
use App\Support\Jurisdictions;
use App\Support\Live;
use App\Support\NsFamilyHome;
use App\Support\NsFunding;
use App\Support\TestAgency;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * NOVA SCOTIA RECORDS (2026-12-05, Phase 3). Every open location of a Nova Scotia agency (licensed facilities and family
 * homes). Rules and wording: the CA-NS profile ('committee', 'postings', 'child_file', 'daily_record', 'home_grants').
 *
 *   Parent committee (Section G 4.5-4.7): members and positions (at least 5: 3+ parents of enrolled children, a licensee
 *     representative, a staff member or care provider; parents the majority), meetings (2+ a year; linked to an RSVP event
 *     when one was sent), the minutes of each meeting kept in `documents` (category ns_committee_minutes, private disk).
 *   Postings (Section G 4.2): what must be posted at each location, with the date it was last posted.
 *   Child files (Reg. 30, Licensee Manual A72-A74): complete before the first day; the 6-monthly development report.
 *   Infant / toddler daily record (Section G 5.1): the day's record plus the parents' comments and questions; kept 6 months.
 *   Family home grants: Infant Toddler Grant days, classification grant, retirement / benefits (estimates).
 *
 * Agency admins and centre directors (route group) - a director sees their own locations (CentreScope); custom roles by
 * the permission map. Parents: GET / POST /parent/children/{child}/ns-daily for their own infant or toddler.
 */
class NsRecordsController extends Controller
{
    use ResolvesCentreContext;

    public const MINUTES = 'ns_committee_minutes';

    private function ctx(Request $request): array
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId > 0, 422, 'Choose an agency first.');
        abort_unless(self::isNs($agencyId), 404, 'This screen is for Nova Scotia agencies.');
        $tz = AgencyTime::tz($agencyId) ?: 'America/Halifax';

        return [$agencyId, CentreScope::ids($request, $agencyId), $tz];
    }

    private static function isNs(?int $agencyId): bool
    {
        return $agencyId && Jurisdictions::codeFor($agencyId) === 'CA-NS';
    }

    private static function p(): array
    {
        return (array) Jurisdictions::profile('CA-NS');
    }

    private function locations(int $agencyId, ?array $scope)
    {
        $open = Live::centreIds($agencyId);
        if ($scope !== null) $open = array_values(array_intersect($open, $scope));

        return $open ? Live::centres(DB::table('centres'))->whereIn('centres.id', $open)->orderBy('centres.name')->get(['centres.id', 'centres.name', 'centres.license_type']) : collect();
    }

    private function location(Request $request, int $agencyId, ?array $scope, $id = null): object
    {
        $c = $this->locations($agencyId, $scope)->firstWhere('id', (int) ($id ?? $request->input('centre_id')));
        abort_unless($c, 404, 'Choose one of your locations.');

        return $c;
    }

    /** Enrolled children of a location (open enrolment in one of its rooms). */
    private function children(int $centreId, string $today)
    {
        return Live::enrolledChildren(DB::table('children'))->join('enrollments as e', 'e.child_id', '=', 'children.id')
            ->join('rooms as r', 'r.id', '=', 'e.room_id')->where('r.centre_id', $centreId)
            ->where(fn ($w) => $w->whereNull('e.end_date')->orWhere('e.end_date', '>=', $today))
            ->groupBy('children.id', 'children.first_name', 'children.last_name', 'children.date_of_birth', 'children.family_id', 'children.doctor_name', 'children.enrolled_at')
            ->orderBy('children.first_name')
            ->get(['children.id', 'children.first_name', 'children.last_name', 'children.date_of_birth', 'children.family_id', 'children.doctor_name', 'children.enrolled_at',
                DB::raw('MIN(e.start_date) as start_date')]);
    }

    private function childAt(int $agencyId, ?array $scope, int $childId, string $today): array
    {
        foreach ($this->locations($agencyId, $scope) as $c) {
            $k = $this->children((int) $c->id, $today)->firstWhere('id', $childId);
            if ($k) return [$k, $c];
        }
        abort(404, 'That child is not enrolled at one of your locations.');
    }

    public function index(Request $request): JsonResponse
    {
        if (! self::isNs((int) $this->resolveAgencyId($request))) return response()->json(['enabled' => false, 'message' => 'This screen is for Nova Scotia agencies.']);
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $p = self::p();

        return response()->json(['enabled' => true, 'today' => Carbon::now($tz)->toDateString(), 'month' => Carbon::now($tz)->subMonthNoOverflow()->format('Y-m'),
            'locations' => $this->locations($agencyId, $scope)->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'home' => in_array($c->license_type, NsFamilyHome::HOME_TYPES, true)])->values(),
            'has_homes' => NsFamilyHome::applies($agencyId), 'committee_rules' => $p['committee'] ?? null, 'daily_rule' => $p['daily_record']['rule'] ?? null]);
    }

    // ── Parent committee ──────────────────────────────────────────────

    public function committee(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->location($request, $agencyId, $scope);
        $today = Carbon::now($tz)->toDateString();
        $members = DB::table('ns_committee_members')->where('centre_id', $c->id)->whereNull('left_on')->orderByRaw("FIELD(kind,'parent','licensee','staff','provider','other')")->orderBy('name')
            ->get(['id', 'name', 'kind', 'position', 'joined_on']);
        $meetings = DB::table('ns_committee_meetings as m')->leftJoin('rsvp_events as e', 'e.id', '=', 'm.rsvp_event_id')
            ->leftJoin('documents as d', 'd.id', '=', 'm.minutes_document_id')->where('m.centre_id', $c->id)
            ->where('m.held_on', '>=', Carbon::parse($today)->subYears(2)->toDateString())->orderByDesc('m.held_on')
            ->get(['m.id', 'm.held_on', 'm.notes', 'm.rsvp_event_id', 'e.title as event_title', 'm.minutes_document_id', 'd.title as minutes_title', 'd.created_at as minutes_at']);
        $regs = DB::table('rsvp_invites')->whereIn('event_id', $meetings->pluck('rsvp_event_id')->filter()->all() ?: [0])->whereNotNull('registered_at')
            ->groupBy('event_id')->pluck(DB::raw('COUNT(*)'), 'event_id');
        $events = DB::table('rsvp_events')->where('agency_id', $agencyId)->whereNull('deleted_at')->orderByDesc('starts_at')->limit(40)->get(['id', 'title', 'starts_at']);

        return response()->json(['members' => $members, 'check' => self::composition($members->all(), $meetings->all(), $today),
            'meetings' => $meetings->map(fn ($m) => (array) $m + ['registered' => $m->rsvp_event_id ? (int) ($regs[$m->rsvp_event_id] ?? 0) : null])->values(),
            'events' => $events->map(fn ($e) => ['id' => (int) $e->id, 'title' => $e->title, 'on' => $e->starts_at ? Carbon::parse($e->starts_at, 'UTC')->setTimezone($tz)->toDateString() : null])->values()]);
    }

    /** Section G 4.5-4.7 against the current members and the meetings held. Pure. */
    public static function composition(array $members, array $meetings, string $today): array
    {
        $n = count($members);
        $by = ['parent' => 0, 'licensee' => 0, 'staff' => 0, 'provider' => 0, 'other' => 0];
        foreach ($members as $m) $by[$m->kind] = ($by[$m->kind] ?? 0) + 1;
        $yearAgo = Carbon::parse($today)->subYear()->toDateString();
        $held = array_values(array_filter($meetings, fn ($m) => $m->held_on <= $today && $m->held_on > $yearAgo));
        $latest = null;
        foreach ($meetings as $m) if ($m->held_on <= $today) { $latest = $m; break; }
        $c = [
            ['ok' => $n >= 5, 'text' => 'At least 5 members (' . $n . ')'],
            ['ok' => $by['parent'] >= 3, 'text' => 'At least 3 parents of enrolled children (' . $by['parent'] . ')'],
            ['ok' => $by['licensee'] >= 1, 'text' => 'A licensee representative, at every meeting (' . $by['licensee'] . ')'],
            ['ok' => ($by['staff'] + $by['provider']) >= 1, 'text' => 'A staff member or care provider (' . ($by['staff'] + $by['provider']) . ')'],
            ['ok' => $n > 0 && $by['parent'] * 2 > $n, 'text' => 'Parents are the majority'],
            ['ok' => count($held) >= 2, 'text' => 'At least 2 meetings in the last 12 months (' . count($held) . ')'],
            ['ok' => $latest && $latest->minutes_document_id, 'text' => $latest ? 'Minutes of the latest meeting kept and posted' : 'No meeting held yet'],
        ];

        return ['items' => $c, 'ok' => ! in_array(false, array_map(fn ($i) => (bool) $i['ok'], $c), true), 'by_kind' => $by];
    }

    public function saveMember(Request $request, ?int $id = null): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', 'in:parent,licensee,staff,provider,other'], 'position' => ['nullable', 'string', 'max:80'], 'joined_on' => ['nullable', 'date_format:Y-m-d']]);
        if ($id) {
            $row = DB::table('ns_committee_members')->where('id', $id)->where('agency_id', $agencyId)->whereNull('left_on')->first();
            abort_unless($row, 404, 'Member not found.');
            $this->location($request, $agencyId, $scope, $row->centre_id);
            DB::table('ns_committee_members')->where('id', $id)->update(['name' => $d['name'], 'kind' => $d['kind'], 'position' => $d['position'] ?? null,
                'joined_on' => $d['joined_on'] ?? $row->joined_on, 'updated_at' => now()]);
        } else {
            $c = $this->location($request, $agencyId, $scope);
            $id = DB::table('ns_committee_members')->insertGetId(['agency_id' => $agencyId, 'centre_id' => $c->id, 'name' => $d['name'], 'kind' => $d['kind'],
                'position' => $d['position'] ?? null, 'joined_on' => $d['joined_on'] ?? Carbon::now($tz)->toDateString(), 'created_by_id' => $request->user()->id,
                'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['ok' => true, 'id' => (int) $id], 201);
    }

    public function updateMember(Request $request, int $id): JsonResponse
    {
        return $this->saveMember($request, $id);
    }

    /** A member steps down: kept with the date they left (the list the Minister may ask for is the current one). */
    public function removeMember(Request $request, int $id): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $row = DB::table('ns_committee_members')->where('id', $id)->where('agency_id', $agencyId)->whereNull('left_on')->first();
        abort_unless($row, 404, 'Member not found.');
        $this->location($request, $agencyId, $scope, $row->centre_id);
        DB::table('ns_committee_members')->where('id', $id)->update(['left_on' => Carbon::now($tz)->toDateString(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function saveMeeting(Request $request): JsonResponse
    {
        [$agencyId, $scope] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'held_on' => ['required', 'date_format:Y-m-d'], 'rsvp_event_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000']]);
        $c = $this->location($request, $agencyId, $scope);
        if (! empty($d['rsvp_event_id'])) {
            abort_unless(DB::table('rsvp_events')->where('id', $d['rsvp_event_id'])->where('agency_id', $agencyId)->whereNull('deleted_at')->exists(), 422, 'Choose one of your RSVP events.');
        }
        $id = DB::table('ns_committee_meetings')->insertGetId(['agency_id' => $agencyId, 'centre_id' => $c->id, 'held_on' => $d['held_on'],
            'rsvp_event_id' => $d['rsvp_event_id'] ?? null, 'notes' => $d['notes'] ?? null, 'created_by_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'id' => (int) $id], 201);
    }

    private function meeting(Request $request, int $id): object
    {
        [$agencyId, $scope] = $this->ctx($request);
        $m = DB::table('ns_committee_meetings')->where('id', $id)->where('agency_id', $agencyId)->first();
        abort_unless($m, 404, 'Meeting not found.');
        $this->location($request, $agencyId, $scope, $m->centre_id);

        return $m;
    }

    public function removeMeeting(Request $request, int $id): JsonResponse
    {
        $m = $this->meeting($request, $id);
        abort_if($m->minutes_document_id, 422, 'This meeting has minutes on file - they are kept.');
        DB::table('ns_committee_meetings')->where('id', $id)->delete();

        return response()->json(['ok' => true]);
    }

    /** The minutes of one meeting, kept in `documents` (private disk) - a new upload replaces the link, the old file stays. */
    public function uploadMinutes(Request $request, int $id): JsonResponse
    {
        $m = $this->meeting($request, $id);
        $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:pdf,doc,docx,txt,jpg,jpeg,png,heic']]);
        $f = $request->file('file');
        $path = $f->storeAs('ns-committee/' . (int) $m->agency_id, 'minutes-' . $id . '-' . now()->format('YmdHis') . '.' . strtolower($f->getClientOriginalExtension() ?: 'pdf'), 'local');
        $docId = DB::table('documents')->insertGetId(['scope_type' => 'centre', 'scope_id' => $m->centre_id, 'category' => self::MINUTES, 'source_type' => 'ns_committee_meeting',
            'source_id' => $id, 'title' => 'Parent committee minutes — ' . Carbon::parse($m->held_on)->format('M j, Y'), 'file_url' => 'local:' . $path,
            'file_type' => $f->getClientMimeType(), 'file_size' => $f->getSize(), 'uploaded_by_id' => $request->user()->id, 'created_at' => now()]);
        DB::table('ns_committee_meetings')->where('id', $id)->update(['minutes_document_id' => $docId, 'updated_at' => now()]);

        return response()->json(['ok' => true, 'document_id' => (int) $docId], 201);
    }

    public function downloadMinutes(Request $request, int $id)
    {
        $m = $this->meeting($request, $id);
        $doc = $m->minutes_document_id ? DB::table('documents')->where('id', $m->minutes_document_id)->where('category', self::MINUTES)->where('scope_id', $m->centre_id)->first() : null;
        abort_unless($doc && str_starts_with((string) $doc->file_url, 'local:'), 404, 'No minutes on file.');
        $path = substr((string) $doc->file_url, 6);
        abort_unless(Storage::disk('local')->exists($path), 404, 'No minutes on file.');

        return Storage::disk('local')->download($path, 'parent-committee-minutes-' . $m->held_on . '.' . pathinfo($path, PATHINFO_EXTENSION));
    }

    // ── Postings ──────────────────────────────────────────────────────

    public function postings(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->location($request, $agencyId, $scope);
        $home = in_array($c->license_type, NsFamilyHome::HOME_TYPES, true);
        $saved = DB::table('ns_postings')->where('centre_id', $c->id)->get()->keyBy('item');
        $form = fn ($t) => DB::table('hcc_inspection_forms')->where('agency_id', $agencyId)->where('centre_id', $c->id)->where('form_type', $t)->where('status', 'submitted')->whereNull('deleted_at')->max('visit_date');
        $latestMeeting = DB::table('ns_committee_meetings')->where('centre_id', $c->id)->where('held_on', '<=', Carbon::now($tz)->toDateString())->orderByDesc('held_on')->first(['held_on', 'minutes_document_id']);
        $funded = NsFunding::funded((int) $c->id) || $home;
        $out = [];
        foreach ((array) (self::p()['postings']['items'] ?? []) as $key => $it) {
            if (! empty($it['homes_only']) && ! $home) continue;
            $s = $saved[$key] ?? null;
            $hint = null;
            if ($key === 'consultant_visit' && ($d = $form('ns_consultant_visit'))) $hint = 'Latest consultant visit: ' . $d;
            if ($key === 'inspection' && $home && ($d = $form('ns_inspection_report'))) $hint = 'Latest inspection on file: ' . $d;
            if ($key === 'committee') $hint = $latestMeeting ? 'Latest meeting ' . $latestMeeting->held_on . ($latestMeeting->minutes_document_id ? ' — minutes on file' : ' — no minutes on file yet') : 'No committee meeting on file yet';
            $stale = $s && $s->posted_on && in_array($key, ['consultant_visit', 'inspection', 'committee'], true)
                && (($key === 'committee' && $latestMeeting && $s->posted_on < $latestMeeting->held_on)
                    || ($key === 'consultant_visit' && ($d = $form('ns_consultant_visit')) && $s->posted_on < $d)
                    || ($key === 'inspection' && $home && ($d = $form('ns_inspection_report')) && $s->posted_on < $d));
            $out[] = ['key' => $key, 'label' => $it['label'], 'ref' => $it['ref'] ?? null, 'posted_on' => $s->posted_on ?? null, 'note' => $s->note ?? null,
                'hint' => $hint, 'applies' => $key !== 'funding_notice' || $funded,
                'state' => $key === 'funding_notice' && ! $funded ? 'na' : (! $s || ! $s->posted_on ? 'missing' : ($stale ? 'stale' : 'ok'))];
        }

        return response()->json(['location' => ['id' => (int) $c->id, 'name' => $c->name, 'home' => $home], 'items' => $out]);
    }

    public function savePosting(Request $request): JsonResponse
    {
        [$agencyId, $scope] = $this->ctx($request);
        $keys = array_keys((array) (self::p()['postings']['items'] ?? []));
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'item' => ['required', 'in:' . implode(',', $keys)], 'posted_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300']]);
        $c = $this->location($request, $agencyId, $scope);
        DB::table('ns_postings')->updateOrInsert(['centre_id' => $c->id, 'item' => $d['item']],
            ['agency_id' => $agencyId, 'posted_on' => $d['posted_on'] ?? null, 'note' => $d['note'] ?? null, 'updated_by_id' => $request->user()->id, 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    // ── Child files ───────────────────────────────────────────────────

    public function childFiles(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->location($request, $agencyId, $scope);
        $today = Carbon::now($tz)->toDateString();
        $kids = $this->children((int) $c->id, $today);
        $ids = $kids->pluck('id')->map(fn ($v) => (int) $v)->all();
        $fams = $kids->pluck('family_id')->filter()->unique()->all();
        $items = (array) (self::p()['child_file']['items'] ?? []);
        $months = (int) (self::p()['child_file']['dev_report_months'] ?? 6);
        $ticks = DB::table('ns_child_file_items')->whereIn('child_id', $ids ?: [0])->get()->groupBy('child_id');
        $guardians = DB::table('guardians')->whereIn('family_id', $fams ?: [0])->pluck('family_id')->countBy();
        $ec = DB::table('emergency_contacts')->whereIn('family_id', $fams ?: [0])->get(['family_id', 'can_pickup'])->groupBy('family_id');
        $pick = DB::table('authorized_pickups')->whereIn('child_id', $ids ?: [0])->pluck('child_id')->countBy();
        $imm = DB::table('immunizations')->whereIn('child_id', $ids ?: [0])->pluck('child_id')->countBy();
        $rc = DB::table('report_cards')->whereIn('child_id', $ids ?: [0])->whereIn('status', ['sent', 'approved', 'submitted'])
            ->groupBy('child_id')->pluck(DB::raw('MAX(COALESCE(sent_at, approved_at, submitted_at, created_at))'), 'child_id');
        $rows = [];
        foreach ($kids as $k) {
            $t = ($ticks[$k->id] ?? collect())->keyBy('item');
            $auto = [
                'application' => $k->date_of_birth && ($guardians[$k->family_id] ?? 0) > 0,
                'physician' => trim((string) $k->doctor_name) !== '',
                'emergency' => isset($ec[$k->family_id]) && $ec[$k->family_id]->count() > 0,
                'pickup' => ($pick[$k->id] ?? 0) > 0 || (isset($ec[$k->family_id]) && $ec[$k->family_id]->where('can_pickup', 1)->count() > 0),
                'immunization' => ($imm[$k->id] ?? 0) > 0,
            ];
            $list = [];
            $missing = 0;
            foreach ($items as $key => $it) {
                $tick = $t[$key] ?? null;
                $ok = ($tick && $tick->done_on) || ! empty($auto[$key]);
                if (! $ok) $missing++;
                $list[] = ['key' => $key, 'ok' => $ok, 'done_on' => $tick->done_on ?? null, 'auto' => ! empty($auto[$key])];
            }
            $lastReport = $rc[$k->id] ?? null;
            $manual = isset($t['dev_report']) ? $t['dev_report']->done_on : null;
            $cands = array_filter([$lastReport ? substr((string) $lastReport, 0, 10) : null, $manual]);
            $last = $cands ? max($cands) : null;
            $base = $last ?: ($k->start_date ?: ($k->enrolled_at ? substr((string) $k->enrolled_at, 0, 10) : null));
            $due = $base ? Carbon::parse($base)->addMonthsNoOverflow($months)->toDateString() : null;
            $rows[] = ['child_id' => (int) $k->id, 'name' => trim($k->first_name . ' ' . $k->last_name), 'start_date' => $k->start_date, 'items' => $list,
                'missing' => $missing, 'dev_report' => ['last' => $last, 'due' => $due, 'state' => ! $due ? 'missing' : ($due < $today ? 'overdue'
                    : (Carbon::parse($today)->diffInDays(Carbon::parse($due), false) <= 30 ? 'due_soon' : 'ok'))]];
        }

        return response()->json(['location' => ['id' => (int) $c->id, 'name' => $c->name], 'items' => array_map(fn ($k, $it) => ['key' => $k, 'label' => $it['label'], 'auto_from' => $it['auto_from'] ?? null], array_keys($items), $items),
            'children' => $rows, 'dev_report_months' => $months, 'today' => $today]);
    }

    public function saveChildFile(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $keys = array_merge(array_keys((array) (self::p()['child_file']['items'] ?? [])), ['dev_report']);
        $d = $request->validate(['child_id' => ['required', 'integer'], 'item' => ['required', 'in:' . implode(',', $keys)], 'done_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300']]);
        $this->childAt($agencyId, $scope, (int) $d['child_id'], Carbon::now($tz)->toDateString());
        DB::table('ns_child_file_items')->updateOrInsert(['child_id' => $d['child_id'], 'item' => $d['item']],
            ['agency_id' => $agencyId, 'done_on' => $d['done_on'] ?? null, 'note' => $d['note'] ?? null, 'by_id' => $request->user()->id, 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    // ── Infant / toddler daily record ─────────────────────────────────

    private static function underThree(?string $dob, string $date): bool
    {
        return $dob && Carbon::parse($dob)->addMonths(36)->toDateString() > $date;
    }

    private static function comments(array $childIds, string $date): array
    {
        return DB::table('ns_daily_comments as c')->leftJoin('users as u', 'u.id', '=', 'c.author_user_id')->whereIn('c.child_id', $childIds ?: [0])->where('c.on_date', $date)
            ->orderBy('c.id')->get(['c.id', 'c.child_id', 'c.author_kind', 'c.body', 'c.created_at', 'u.first_name'])->groupBy('child_id')->map(fn ($g) => $g->map(fn ($r) => [
                'id' => (int) $r->id, 'kind' => $r->author_kind, 'body' => $r->body, 'by' => $r->first_name, 'at' => $r->created_at])->values()->all())->all();
    }

    public function daily(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->location($request, $agencyId, $scope);
        $date = (string) $request->input('date', Carbon::now($tz)->toDateString());
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date), 422, 'Choose a date.');
        $today = Carbon::now($tz)->toDateString();
        $keep = Carbon::parse($today)->subMonthsNoOverflow((int) (self::p()['daily_record']['keep_months'] ?? 6))->toDateString();
        $kids = $this->children((int) $c->id, $today)->filter(fn ($k) => self::underThree($k->date_of_birth, $date))->values();
        $ids = $kids->pluck('id')->map(fn ($v) => (int) $v)->all();
        [$from, $to] = AgencyTime::dayRange($agencyId, $date);
        $counts = DB::table('daily_events')->whereIn('child_id', $ids ?: [0])->whereNull('deleted_at')->where('occurred_at', '>=', $from)->where('occurred_at', '<', $to)
            ->groupBy('child_id')->pluck(DB::raw('COUNT(*)'), 'child_id');
        $cm = self::comments($ids, $date);

        return response()->json(['date' => $date, 'kept_from' => $keep, 'children' => $kids->map(fn ($k) => ['child_id' => (int) $k->id, 'name' => trim($k->first_name . ' ' . $k->last_name),
            'entries' => (int) ($counts[$k->id] ?? 0), 'comments' => $cm[$k->id] ?? []])->values()]);
    }

    public function dailyReply(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['child_id' => ['required', 'integer'], 'date' => ['required', 'date_format:Y-m-d'], 'body' => ['required', 'string', 'max:1000']]);
        $today = Carbon::now($tz)->toDateString();
        abort_if($d['date'] > $today, 422, 'Choose today or an earlier day.');
        [$k] = $this->childAt($agencyId, $scope, (int) $d['child_id'], $today);
        abort_unless(self::underThree($k->date_of_birth, $d['date']), 422, 'Daily records are for infants and toddlers.');
        $id = DB::table('ns_daily_comments')->insertGetId(['agency_id' => $agencyId, 'child_id' => $k->id, 'on_date' => $d['date'], 'author_user_id' => $request->user()->id,
            'author_kind' => 'staff', 'body' => $d['body'], 'created_at' => now()]);

        return response()->json(['ok' => true, 'id' => (int) $id], 201);
    }

    /** The guardian's own child, in a Nova Scotia agency, under 3 on that day - or null. */
    private function parentChild(Request $request, int $childId): ?array
    {
        $k = DB::table('children as c')->join('guardians as g', 'g.family_id', '=', 'c.family_id')->where('g.user_id', $request->user()->id)
            ->where('c.id', $childId)->whereNull('c.deleted_at')->first(['c.id', 'c.date_of_birth']);
        if (! $k) return null;
        $agencyId = TestAgency::agencyOfChild($childId);
        if (! self::isNs($agencyId)) return null;

        return [$k, $agencyId, AgencyTime::tz($agencyId) ?: 'America/Halifax'];
    }

    public function parentDaily(Request $request, int $child): JsonResponse
    {
        $x = $this->parentChild($request, $child);
        if (! $x) return response()->json(['enabled' => false]);
        [$k, $agencyId, $tz] = $x;
        $date = (string) $request->input('date', Carbon::now($tz)->toDateString());
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date), 422, 'Choose a date.');
        if (! self::underThree($k->date_of_birth, $date)) return response()->json(['enabled' => false]);

        return response()->json(['enabled' => true, 'date' => $date, 'can_comment' => $date === Carbon::now($tz)->toDateString(),
            'comments' => self::comments([(int) $k->id], $date)[$k->id] ?? []]);
    }

    public function parentComment(Request $request, int $child): JsonResponse
    {
        $x = $this->parentChild($request, $child);
        abort_unless($x, 404, 'Not found.');
        [$k, $agencyId, $tz] = $x;
        $d = $request->validate(['body' => ['required', 'string', 'max:1000']]);
        $today = Carbon::now($tz)->toDateString();
        abort_unless(self::underThree($k->date_of_birth, $today), 422, 'Daily records are for infants and toddlers.');
        $id = DB::table('ns_daily_comments')->insertGetId(['agency_id' => $agencyId, 'child_id' => $k->id, 'on_date' => $today, 'author_user_id' => $request->user()->id,
            'author_kind' => 'parent', 'body' => $d['body'], 'created_at' => now()]);

        return response()->json(['ok' => true, 'id' => (int) $id], 201);
    }

    // ── Family home grants ────────────────────────────────────────────

    private function homeList(int $agencyId, ?array $scope): array
    {
        $ids = $this->locations($agencyId, $scope)->filter(fn ($c) => in_array($c->license_type, NsFamilyHome::HOME_TYPES, true))->pluck('id')->map(fn ($v) => (int) $v)->all();

        return NsFamilyHome::homes($agencyId, $ids);
    }

    public function grants(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $m = (string) $request->input('month', Carbon::now($tz)->subMonthNoOverflow()->format('Y-m'));
        abort_unless(preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $m), 422, 'Choose a month.');

        return response()->json(NsFamilyHome::grants($agencyId, $this->homeList($agencyId, $scope), $m, $tz) + ['rate_editable' => $scope === null]);
    }

    public function saveHomeGrant(Request $request): JsonResponse
    {
        [$agencyId, $scope] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'classification_grant' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'retirement' => ['nullable', 'boolean'], 'benefits' => ['nullable', 'boolean'], 'since' => ['nullable', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:500']]);
        $home = collect($this->homeList($agencyId, $scope))->firstWhere('id', (int) $d['centre_id']);
        abort_unless($home, 404, 'Choose one of your family homes.');
        DB::transaction(function () use ($home, $d) {
            $s = json_decode((string) DB::table('centres')->where('id', $home->id)->lockForUpdate()->value('settings'), true) ?: [];
            $s['ns_home_grants'] = ['classification_grant' => isset($d['classification_grant']) ? round((float) $d['classification_grant'], 2) : null,
                'retirement' => (bool) ($d['retirement'] ?? false), 'benefits' => (bool) ($d['benefits'] ?? false), 'since' => $d['since'] ?? null, 'notes' => $d['notes'] ?? null];
            DB::table('centres')->where('id', $home->id)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        });

        return response()->json(['ok' => true]);
    }

    /** The agency's Infant Toddler Grant daily rate (agency-wide: admins only). */
    public function saveRate(Request $request): JsonResponse
    {
        [$agencyId, $scope] = $this->ctx($request);
        abort_unless($scope === null, 403, 'Only an agency admin can set the agency\'s rate.');
        $d = $request->validate(['itg_rate' => ['nullable', 'numeric', 'min:0', 'max:500']]);
        DB::transaction(function () use ($agencyId, $d) {
            $s = json_decode((string) DB::table('agencies')->where('id', $agencyId)->lockForUpdate()->value('settings'), true) ?: [];
            $s['ns_home_grants'] = array_merge((array) ($s['ns_home_grants'] ?? []), ['itg_rate' => isset($d['itg_rate']) ? round((float) $d['itg_rate'], 2) : null]);
            DB::table('agencies')->where('id', $agencyId)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        });

        return response()->json(['ok' => true]);
    }
}
