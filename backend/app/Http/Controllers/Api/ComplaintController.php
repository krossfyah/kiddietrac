<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Support\AgencyTime;
use App\Support\CentreScope;
use App\Support\Jurisdictions;
use App\Support\Live;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * COMPLAINTS LOG (2026-12-04) — any agency; required in Alberta, where a family day home agency documents every complaint
 * and sends the month's Complaint Record to the ministry (FDH Program Standard 2), and follows each one up by a home visit
 * or interview, telling the complainant (and the parent, when the complainant is someone else) the outcome.
 *
 * Agency admins and centre directors (route group), custom roles by 'complaints.manage'. Always the ACTIVE agency;
 * a centre director sees and writes only their own centres' complaints (CentreScope; agency-wide rows are the admins').
 * The list and the pickers show open centres and children still with us (Live); the monthly record is history and
 * reads every complaint received that month within the caller's scope. Nothing is ever deleted.
 *
 *   GET   /director/complaints                    list + counts + pickers
 *   POST  /director/complaints                    record one
 *   GET   /director/complaints/{id}               one, with its timeline
 *   PATCH /director/complaints/{id}               change it (investigation, outcome, close)
 *   POST  /director/complaints/{id}/notes         add a step to the timeline
 *   GET   /director/complaints/monthly-record     ?month=YYYY-MM&format=pdf|csv
 */
class ComplaintController extends Controller
{
    use ResolvesCentreContext;

    public const HOW = ['phone' => 'Phone', 'email' => 'Email', 'in_person' => 'In person', 'letter' => 'Letter', 'online' => 'Online form', 'other' => 'Other'];
    public const WHO = ['parent' => 'Parent / guardian', 'staff' => 'Staff / educator', 'neighbour' => 'Neighbour', 'public' => 'Member of the public',
        'licensing' => 'Licensing / ministry', 'anonymous' => 'Anonymous', 'other' => 'Other'];
    public const CATEGORY = ['supervision' => 'Supervision', 'safety' => 'Safety or injury', 'health' => 'Health and hygiene', 'care' => 'Care and program',
        'conduct' => 'Staff or educator conduct', 'numbers' => 'Too many children / ratios', 'premises' => 'Home or premises', 'food' => 'Food and nutrition',
        'fees' => 'Fees and billing', 'communication' => 'Communication', 'discrimination' => 'Discrimination', 'other' => 'Other'];
    public const METHOD = ['home_visit' => 'Home visit', 'interview' => 'Interview', 'phone' => 'Phone call', 'records' => 'Review of records', 'other' => 'Other'];
    public const OUTCOME = ['substantiated' => 'Substantiated', 'partly' => 'Partly substantiated', 'not_substantiated' => 'Not substantiated',
        'withdrawn' => 'Withdrawn', 'referred' => 'Referred elsewhere'];
    public const STATUS = ['open' => 'Open', 'investigating' => 'Investigating', 'resolved' => 'Outcome reached', 'closed' => 'Closed'];

    /** [agencyId, scope (null = agency-wide), tz]; refuses with no active agency. */
    private function ctx(Request $request): array
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId > 0, 422, 'Choose an agency first.');

        return [$agencyId, CentreScope::ids($request, $agencyId), AgencyTime::tz($agencyId) ?: 'America/Toronto'];
    }

    /** One complaint the caller may see, or 404 (another agency's id, or a centre outside their scope). */
    private function find(Request $request, int $id): array
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = DB::table('complaints')->where('id', $id)->where('agency_id', $agencyId)->first();
        abort_unless($c && CentreScope::canRead($scope, $c->centre_id), 404);

        return [$c, $agencyId, $scope, $tz];
    }

    private static function ref(int $agencyId, $no): ?string
    {
        return $no ? \App\Support\RefCode::prefix($agencyId) . '-CMP-' . str_pad((string) $no, 4, '0', STR_PAD_LEFT) : null;
    }

    /** The next complaint number for the agency: agency_ref_counters kind 'K' (type is CHAR(1); C/F/S/P are RefCode's). */
    private static function nextNo(int $agencyId): int
    {
        DB::statement('INSERT IGNORE INTO agency_ref_counters (agency_id, type, last_no) VALUES (?, ?, 0)', [$agencyId, 'K']);
        DB::update('UPDATE agency_ref_counters SET last_no = LAST_INSERT_ID(last_no + 1) WHERE agency_id = ? AND type = ?', [$agencyId, 'K']);

        return (int) DB::selectOne('SELECT LAST_INSERT_ID() AS n')->n;
    }

    /** What is still to do on a complaint, in plain words. */
    private static function toDo(object $c): array
    {
        if ($c->status === 'closed') return [];
        $out = [];
        if (! $c->investigated_at) $out[] = 'Follow up (home visit or interview)';
        if (! $c->outcome) $out[] = 'Record the outcome';
        if ($c->outcome && ! $c->complainant_told_at && $c->complainant_type !== 'anonymous') $out[] = 'Tell the complainant the outcome';
        if ($c->outcome && $c->child_id && $c->complainant_type !== 'parent' && ! $c->parent_told_at) $out[] = 'Tell the parent the outcome';
        if (! $out) $out[] = 'Close it';

        return $out;
    }

    private function shape(object $c, int $agencyId, string $tz, array $names): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v, 'UTC')->setTimezone($tz)->toIso8601String() : null;

        return [
            'id' => (int) $c->id, 'ref' => self::ref($agencyId, $c->ref_no), 'centre_id' => $c->centre_id ? (int) $c->centre_id : null,
            'centre_name' => $c->centre_id ? ($names['centres'][(int) $c->centre_id] ?? null) : null,
            'child_id' => $c->child_id ? (int) $c->child_id : null, 'child_name' => $c->child_id ? ($names['children'][(int) $c->child_id] ?? null) : null,
            'received_at' => $iso($c->received_at), 'received_by' => $c->received_by_id ? ($names['users'][(int) $c->received_by_id] ?? null) : null,
            'how_received' => $c->how_received, 'complainant_type' => $c->complainant_type, 'complainant_name' => $c->complainant_name,
            'complainant_contact' => $c->complainant_contact, 'category' => $c->category, 'summary' => $c->summary, 'status' => $c->status,
            'investigation_method' => $c->investigation_method, 'investigated_at' => $iso($c->investigated_at),
            'investigated_by' => $c->investigated_by_id ? ($names['users'][(int) $c->investigated_by_id] ?? null) : null,
            'investigation_notes' => $c->investigation_notes, 'outcome' => $c->outcome, 'outcome_notes' => $c->outcome_notes,
            'action_taken' => $c->action_taken, 'referred_to' => $c->referred_to,
            'complainant_told_at' => $iso($c->complainant_told_at), 'parent_told_at' => $iso($c->parent_told_at),
            'closed_at' => $iso($c->closed_at), 'to_do' => self::toDo($c),
            'days_open' => $c->closed_at ? null : (int) Carbon::parse($c->received_at, 'UTC')->diffInDays(now()),
        ];
    }

    private static function names(iterable $rows): array
    {
        $cen = []; $kid = []; $usr = [];
        foreach ($rows as $r) {
            if ($r->centre_id) $cen[] = (int) $r->centre_id;
            if ($r->child_id) $kid[] = (int) $r->child_id;
            foreach (['received_by_id', 'investigated_by_id'] as $k) if (! empty($r->$k)) $usr[] = (int) $r->$k;
        }
        $full = fn ($q) => $q->selectRaw("id, TRIM(CONCAT(COALESCE(first_name,''),' ',COALESCE(last_name,''))) n")->pluck('n', 'id')->all();

        return ['centres' => $cen ? DB::table('centres')->whereIn('id', array_unique($cen))->pluck('name', 'id')->all() : [],
            'children' => $kid ? $full(DB::table('children')->whereIn('id', array_unique($kid))) : [],
            'users' => $usr ? $full(DB::table('users')->whereIn('id', array_unique($usr))) : []];
    }

    /** The centres the caller may file under (open ones) and the children still with us there. */
    private function pickers(int $agencyId, ?array $scope): array
    {
        $cq = Live::centres(DB::table('centres'))->where('agency_id', $agencyId);
        if ($scope !== null) $cq->whereIn('id', $scope ?: [0]);
        $centres = $cq->orderBy('name')->get(['id', 'name']);
        $kq = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')->whereIn('f.centre_id', $centres->pluck('id')->all() ?: [0]);
        Live::children($kq, 'ch');
        $kids = $kq->orderBy('ch.first_name')->limit(2000)
            ->get(['ch.id', 'ch.first_name', 'ch.last_name', 'f.centre_id'])
            ->map(fn ($k) => ['id' => (int) $k->id, 'name' => trim($k->first_name . ' ' . $k->last_name), 'centre_id' => (int) $k->centre_id])->all();

        return ['centres' => $centres->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->all(), 'children' => $kids];
    }

    private static function options(int $agencyId): array
    {
        $p = Jurisdictions::forAgency($agencyId);
        // The ministry's monthly record applies to family day home agencies only (profile complaints.only = licence types).
        $only = (array) ($p['complaints']['only'] ?? []);
        $monthly = ! empty($p['complaints']['monthly_record'])
            && (! $only || DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->whereIn('license_type', $only)->exists());

        return ['how' => self::HOW, 'who' => self::WHO, 'category' => self::CATEGORY, 'method' => self::METHOD, 'outcome' => self::OUTCOME,
            'status' => self::STATUS, 'monthly_record' => $monthly,
            'record_label' => $p['complaints']['record_label'] ?? 'Complaints record', 'submit_to' => $p['complaints']['submit_to'] ?? null];
    }

    public function index(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $q = DB::table('complaints')->where('agency_id', $agencyId);
        // Open centres only (Live); agency-wide rows (no centre) only for agency-wide callers.
        $open = Live::centreIds($agencyId);
        $allowed = $scope === null ? $open : array_values(array_intersect($open, array_map('intval', $scope)));
        $q->where(function ($w) use ($allowed, $scope) {
            $w->whereIn('centre_id', $allowed ?: [0]);
            if ($scope === null) $w->orWhereNull('centre_id');
        });
        $status = (string) $request->query('status', '');
        if ($status === 'active') $q->where('status', '!=', 'closed');
        elseif (isset(self::STATUS[$status])) $q->where('status', $status);
        if ($request->filled('centre_id')) $q->where('centre_id', (int) $request->query('centre_id'));
        $rows = $q->orderByDesc('received_at')->orderByDesc('id')->limit(500)->get();
        $names = self::names($rows);
        $list = $rows->map(fn ($c) => $this->shape($c, $agencyId, $tz, $names))->all();

        $all = DB::table('complaints')->where('agency_id', $agencyId)->where(function ($w) use ($allowed, $scope) {
            $w->whereIn('centre_id', $allowed ?: [0]);
            if ($scope === null) $w->orWhereNull('centre_id');
        });
        $monthStart = Carbon::now($tz)->startOfMonth()->utc();
        $counts = ['open' => (clone $all)->where('status', '!=', 'closed')->count(),
            'not_followed_up' => (clone $all)->where('status', '!=', 'closed')->whereNull('investigated_at')->count(),
            'this_month' => (clone $all)->where('received_at', '>=', $monthStart)->count(),
            'total' => (clone $all)->count()];

        return response()->json(['complaints' => $list, 'counts' => $counts, 'options' => self::options($agencyId),
            'today' => Carbon::now($tz)->toDateString(), 'now_local' => Carbon::now($tz)->format('Y-m-d\TH:i'), 'agency_wide' => $scope === null]
            + $this->pickers($agencyId, $scope));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        [$c, $agencyId, $scope, $tz] = $this->find($request, $id);

        return response()->json($this->full($c, $agencyId, $scope, $tz));
    }

    private function full(object $c, int $agencyId, ?array $scope, string $tz): array
    {
        $events = DB::table('complaint_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->where('e.complaint_id', $c->id)
            ->orderBy('e.created_at')->orderBy('e.id')->get(['e.kind', 'e.body', 'e.created_at', 'u.first_name', 'u.last_name'])
            ->map(fn ($e) => ['kind' => $e->kind, 'body' => $e->body, 'by' => trim(($e->first_name ?? '') . ' ' . ($e->last_name ?? '')) ?: 'System',
                'at' => Carbon::parse($e->created_at, 'UTC')->setTimezone($tz)->toIso8601String()])->all();

        return ['complaint' => $this->shape($c, $agencyId, $tz, self::names([$c])), 'events' => $events,
            'can_write' => CentreScope::canWrite($scope, $c->centre_id), 'options' => self::options($agencyId)] + $this->pickers($agencyId, $scope);
    }

    private function rules(bool $creating): array
    {
        $r = $creating ? 'required' : 'sometimes';

        return [
            'received_at' => [$r, 'date_format:Y-m-d\TH:i'],
            'centre_id' => ['nullable', 'integer'],
            'child_id' => ['nullable', 'integer'],
            'how_received' => ['nullable', 'in:' . implode(',', array_keys(self::HOW))],
            'complainant_type' => [$r, 'in:' . implode(',', array_keys(self::WHO))],
            'complainant_name' => ['nullable', 'string', 'max:160'],
            'complainant_contact' => ['nullable', 'string', 'max:190'],
            'category' => [$r, 'in:' . implode(',', array_keys(self::CATEGORY))],
            'summary' => [$r, 'string', 'min:5', 'max:5000'],
            'status' => ['sometimes', 'in:' . implode(',', array_keys(self::STATUS))],
            'investigation_method' => ['nullable', 'in:' . implode(',', array_keys(self::METHOD))],
            'investigated_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'investigation_notes' => ['nullable', 'string', 'max:5000'],
            'outcome' => ['nullable', 'in:' . implode(',', array_keys(self::OUTCOME))],
            'outcome_notes' => ['nullable', 'string', 'max:5000'],
            'action_taken' => ['nullable', 'string', 'max:5000'],
            'referred_to' => ['nullable', 'string', 'max:160'],
            'complainant_told_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'parent_told_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ];
    }

    /** Validated input -> columns: local times to UTC (never in the future), centre + child checked against the scope. */
    private function columns(array $d, int $agencyId, ?array $scope, string $tz, ?object $existing): array|JsonResponse
    {
        $out = [];
        $nowLocal = Carbon::now($tz)->addMinutes(5);
        foreach (['received_at', 'investigated_at', 'complainant_told_at', 'parent_told_at'] as $k) {
            if (! array_key_exists($k, $d)) continue;
            if ($d[$k] === null || $d[$k] === '') { if ($k !== 'received_at') $out[$k] = null; continue; }
            $t = Carbon::createFromFormat('Y-m-d\TH:i', $d[$k], $tz);
            if ($t->gt($nowLocal)) return response()->json(['message' => 'A date can\'t be in the future.', 'errors' => [$k => ['In the future.']]], 422);
            $out[$k] = $t->copy()->utc();
        }
        foreach (['how_received', 'complainant_type', 'complainant_name', 'complainant_contact', 'category', 'summary', 'status', 'investigation_method',
            'investigation_notes', 'outcome', 'outcome_notes', 'action_taken', 'referred_to'] as $k) {
            if (array_key_exists($k, $d)) $out[$k] = is_string($d[$k]) ? (trim($d[$k]) === '' ? null : trim($d[$k])) : $d[$k];
        }
        if (array_key_exists('centre_id', $d) || ! $existing) {
            $cid = ! empty($d['centre_id']) ? (int) $d['centre_id'] : null;
            if ($cid && ! (Live::centreOpen($cid) && (int) DB::table('centres')->where('id', $cid)->value('agency_id') === $agencyId)) {
                return response()->json(['message' => 'Pick one of your open locations.'], 422);
            }
            if (! CentreScope::canWrite($scope, $cid)) return response()->json(['message' => 'Pick one of your own locations.'], 422);
            $out['centre_id'] = $cid;
        }
        // Moving a complaint to another location keeps its child only if the child is at that location.
        if (! array_key_exists('child_id', $d) && $existing && $existing->child_id && array_key_exists('centre_id', $out)
            && (int) $out['centre_id'] !== (int) $existing->centre_id) {
            $d['child_id'] = $existing->child_id;
        }
        if (array_key_exists('child_id', $d)) {
            $kid = ! empty($d['child_id']) ? (int) $d['child_id'] : null;
            if ($kid) {
                $centre = $out['centre_id'] ?? ($existing->centre_id ?? null);
                $kc = (int) DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')->where('ch.id', $kid)->value('f.centre_id');
                if (! $centre || $kc !== (int) $centre) return response()->json(['message' => 'That child is not at the location picked.'], 422);
            }
            $out['child_id'] = $kid;
        }
        if (isset($out['summary']) && $out['summary'] === null) return response()->json(['message' => 'Say what the complaint is about.'], 422);

        return $out;
    }

    private function event(int $complaintId, int $userId, string $kind, string $body): void
    {
        DB::table('complaint_events')->insert(['complaint_id' => $complaintId, 'user_id' => $userId, 'kind' => $kind, 'body' => mb_substr($body, 0, 4000), 'created_at' => now()]);
    }

    public function store(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate($this->rules(true));
        $cols = $this->columns($d, $agencyId, $scope, $tz, null);
        if ($cols instanceof JsonResponse) return $cols;
        $uid = (int) $request->user()->id;
        $cols += ['agency_id' => $agencyId, 'ref_no' => self::nextNo($agencyId), 'received_by_id' => $uid, 'created_by_id' => $uid,
            'status' => $cols['status'] ?? 'open', 'created_at' => now(), 'updated_at' => now()];
        if (! empty($cols['investigated_at']) && empty($cols['investigated_by_id'])) $cols['investigated_by_id'] = $uid;
        $id = DB::table('complaints')->insertGetId($cols);
        $this->event($id, $uid, 'created', 'Complaint recorded (' . (self::CATEGORY[$cols['category']] ?? $cols['category']) . ').');
        $c = DB::table('complaints')->where('id', $id)->first();

        return response()->json($this->full($c, $agencyId, $scope, $tz) + ['message' => 'Complaint recorded.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        [$c, $agencyId, $scope, $tz] = $this->find($request, $id);
        abort_unless(CentreScope::canWrite($scope, $c->centre_id), 403, 'Only an agency admin can change an agency-wide complaint.');
        $d = $request->validate($this->rules(false));
        $cols = $this->columns($d, $agencyId, $scope, $tz, $c);
        if ($cols instanceof JsonResponse) return $cols;
        $uid = (int) $request->user()->id;
        if (array_key_exists('investigated_at', $cols) && $cols['investigated_at'] && ! $c->investigated_by_id) $cols['investigated_by_id'] = $uid;
        // Status follows the facts unless set: an outcome makes it 'resolved'; a follow-up makes an open one 'investigating'.
        if (! array_key_exists('status', $cols) && $c->status !== 'closed') {
            if (! empty($cols['outcome']) || (! array_key_exists('outcome', $cols) && $c->outcome)) $cols['status'] = 'resolved';
            elseif (! empty($cols['investigated_at']) || $c->investigated_at) $cols['status'] = 'investigating';
        }
        if (($cols['status'] ?? null) === 'closed' && $c->status !== 'closed') {
            if (! ($cols['outcome'] ?? $c->outcome)) return response()->json(['message' => 'Record the outcome before closing it.'], 422);
            $cols['closed_at'] = now();
            $cols['closed_by_id'] = $uid;
        } elseif (isset($cols['status']) && $cols['status'] !== 'closed' && $c->status === 'closed') {
            $cols['closed_at'] = null;
            $cols['closed_by_id'] = null;
        }
        $changed = [];
        $labels = ['received_at' => 'Received', 'centre_id' => 'Location', 'child_id' => 'Child', 'how_received' => 'How received', 'complainant_type' => 'Who complained',
            'complainant_name' => 'Complainant', 'complainant_contact' => 'Contact', 'category' => 'Category', 'summary' => 'Complaint', 'status' => 'Status',
            'investigation_method' => 'Follow-up method', 'investigated_at' => 'Followed up', 'investigation_notes' => 'Follow-up notes', 'outcome' => 'Outcome',
            'outcome_notes' => 'Outcome notes', 'action_taken' => 'Action taken', 'referred_to' => 'Referred to', 'complainant_told_at' => 'Complainant told',
            'parent_told_at' => 'Parent told'];
        foreach ($cols as $k => $v) {
            $old = $c->$k ?? null;
            $same = ($old instanceof \DateTimeInterface || $v instanceof \DateTimeInterface || in_array($k, ['received_at', 'investigated_at', 'complainant_told_at', 'parent_told_at', 'closed_at'], true))
                ? (($old ? Carbon::parse($old, 'UTC')->format('Y-m-d H:i') : null) === ($v ? Carbon::parse($v, 'UTC')->format('Y-m-d H:i') : null))
                : ((string) $old === (string) $v);
            if (! $same && isset($labels[$k])) $changed[] = $k === 'status' ? 'Status: ' . (self::STATUS[$v] ?? $v) : ($k === 'outcome' && $v ? 'Outcome: ' . (self::OUTCOME[$v] ?? $v) : $labels[$k]);
        }
        $cols['updated_at'] = now();
        DB::table('complaints')->where('id', $c->id)->update($cols);
        if ($changed) $this->event((int) $c->id, $uid, 'updated', 'Changed: ' . implode(', ', array_unique($changed)) . '.');
        $c = DB::table('complaints')->where('id', $c->id)->first();

        return response()->json($this->full($c, $agencyId, $scope, $tz) + ['message' => 'Saved.']);
    }

    public function addNote(Request $request, int $id): JsonResponse
    {
        [$c, $agencyId, $scope, $tz] = $this->find($request, $id);
        abort_unless(CentreScope::canWrite($scope, $c->centre_id), 403, 'Only an agency admin can change an agency-wide complaint.');
        $d = $request->validate(['body' => ['required', 'string', 'min:2', 'max:4000']]);
        $this->event((int) $c->id, (int) $request->user()->id, 'note', trim($d['body']));
        DB::table('complaints')->where('id', $c->id)->update(['updated_at' => now()]);

        return response()->json($this->full($c, $agencyId, $scope, $tz) + ['message' => 'Step added.']);
    }

    /** The month's complaints as our own Complaint Record (PDF) or a spreadsheet (CSV). History: closed locations included. */
    public function monthlyRecord(Request $request)
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['month' => ['required', 'date_format:Y-m'], 'format' => ['nullable', 'in:pdf,csv']]);
        $from = Carbon::createFromFormat('Y-m-d H:i:s', $d['month'] . '-01 00:00:00', $tz);
        $to = $from->copy()->addMonth();
        $q = DB::table('complaints')->where('agency_id', $agencyId)->where('received_at', '>=', $from->copy()->utc())->where('received_at', '<', $to->copy()->utc());
        if ($scope !== null) $q->whereIn('centre_id', $scope ?: [0]);
        $rows = $q->orderBy('received_at')->orderBy('id')->get();
        $names = self::names($rows);
        $list = $rows->map(fn ($c) => $this->shape($c, $agencyId, $tz, $names))->all();
        $opt = self::options($agencyId);
        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $title = $opt['monthly_record'] ? $opt['record_label'] : 'Complaints record';
        $fmt = fn ($iso) => $iso ? Carbon::parse($iso)->setTimezone($tz)->format('j M Y, g:i A') : '';
        $file = preg_replace('/[^A-Za-z0-9]+/', '-', $title) . '-' . $d['month'];

        if (($d['format'] ?? 'pdf') === 'csv') {
            $h = fopen('php://temp', 'w+');
            fputcsv($h, ['Reference', 'Received', 'Location', 'Child', 'Who complained', 'Complainant', 'How', 'Category', 'Complaint', 'Followed up', 'Follow-up method',
                'Follow-up notes', 'Outcome', 'Outcome notes', 'Action taken', 'Referred to', 'Complainant told', 'Parent told', 'Status']);
            if (! count($list)) fputcsv($h, ['No complaints this month']);   // a nil month is still a record
            foreach ($list as $c) {
                fputcsv($h, [$c['ref'], $fmt($c['received_at']), $c['centre_name'] ?? 'Agency-wide', $c['child_name'], self::WHO[$c['complainant_type']] ?? $c['complainant_type'],
                    $c['complainant_name'], self::HOW[$c['how_received']] ?? $c['how_received'], self::CATEGORY[$c['category']] ?? $c['category'], $c['summary'],
                    $fmt($c['investigated_at']), self::METHOD[$c['investigation_method']] ?? $c['investigation_method'], $c['investigation_notes'],
                    self::OUTCOME[$c['outcome']] ?? $c['outcome'], $c['outcome_notes'], $c['action_taken'], $c['referred_to'], $fmt($c['complainant_told_at']),
                    $fmt($c['parent_told_at']), self::STATUS[$c['status']] ?? $c['status']]);
            }
            rewind($h);
            $csv = stream_get_contents($h);
            fclose($h);

            return response("\u{FEFF}" . $csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $file . '.csv"']);
        }

        $logo = $agency->brand_logo_url ?? ($agency->logo_url ?? null);
        if ($logo && ! preg_match('~^https?://~i', (string) $logo)) $logo = 'https://app.kiddietrac.com/' . ltrim((string) $logo, '/');
        $html = view('pdf.complaint-record', ['list' => $list, 'agency' => $agency, 'logo' => $logo, 'title' => $title, 'opt' => $opt,
            'monthLabel' => $from->format('F Y'), 'fmt' => $fmt, 'tz' => $tz, 'scoped' => $scope !== null,
            'labels' => ['who' => self::WHO, 'how' => self::HOW, 'category' => self::CATEGORY, 'method' => self::METHOD, 'outcome' => self::OUTCOME, 'status' => self::STATUS]])->render();
        $dompdf = new \App\Support\KtDompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'landscape');
        $dompdf->render();

        return response($dompdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . $file . '.pdf"']);
    }
}
