<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\HrAccess;
use App\Http\Controllers\Controller;
use App\Support\AgencyTime;
use App\Support\CentreScope;
use App\Support\FileRefs;
use App\Support\HrDocs;
use App\Support\HrLeave;
use App\Support\HrLibrary;
use App\Support\Live;
use App\Support\ProtectedMedia;
use App\Support\SignatureStamp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * KIDDIETRAC HR: THE COMPANY DOCUMENT LIBRARY (2026-11-29). Rules in App\Support\HrLibrary. All routes under hr/library
 * (the HR add-on, EnforcePlanFeatures 'hr/'). Any staff role reaches it; every method decides, inside the ACTIVE agency,
 * failing closed (404 for what the caller may not see, so nothing is confirmed to exist).
 *  - managers (agency admins; directors for items of their own centres): folders, documents, versions, approvals,
 *    read & acknowledge, reviews;
 *  - everyone on staff: the published version of what their access admits, their own "to read", acknowledging;
 *  - an owner may mark their own document reviewed.
 */
final class HrLibraryController extends Controller
{
    use HrAccess;

    private const FILE_MSG = ['file.required' => 'Choose a file.', 'file.mimes' => 'Use a PDF, a photo or an Office document.', 'file.max' => 'The file can be up to 15 MB.'];

    // ── context ───────────────────────────────────────────────────────────────────────

    private function v(Request $request): array
    {
        $aid = $this->hrAgency($request);
        $me = (int) $request->user()->id;
        $admin = $this->hrIsAdmin($request);
        $mgr = $this->hrIsManager($request);
        $v = HrLibrary::viewer($aid, $me, $admin, $mgr, $mgr ? CentreScope::ids($request, $aid) : []);
        abort_unless($v['staff'] || $admin, 404, 'Not found.');

        return $v;
    }

    private function needManager(array $v): void
    {
        abort_unless($v['manager'], 403, 'Directors and admins only.');
    }

    /** A document this viewer may see (manage = may change it). */
    private function doc(array $v, int $id, bool $manage = false): object
    {
        $folders = HrLibrary::folders($v['aid']);
        $d = DB::table('hr_library_docs')->where('id', $id)->where('agency_id', $v['aid'])->first();
        abort_unless($d && HrLibrary::canSee($v, $d, $folders), 404, 'That document was not found.');
        abort_if($manage && ! HrLibrary::canManage($v, $d->centre_id), 403, $v['manager'] ? 'This document belongs to another centre: its directors or your agency admins change it.' : 'Directors and admins only.');

        return $d;
    }

    private function version(array $v, int $vid, bool $manage = true): array
    {
        $x = DB::table('hr_library_versions')->where('id', $vid)->where('agency_id', $v['aid'])->first();
        abort_unless($x, 404, 'That version was not found.');

        return [$this->doc($v, (int) $x->document_id, $manage), $x];
    }

    private function folder(array $v, int $id, bool $manage = false): object
    {
        $folders = HrLibrary::folders($v['aid']);
        $f = $folders[$id] ?? null;
        $docs = DB::table('hr_library_docs')->where('agency_id', $v['aid'])->get();
        $seen = $docs->filter(fn ($d) => HrLibrary::canSee($v, $d, $folders));
        abort_unless($f && in_array($id, HrLibrary::visibleFolders($v, $folders, $seen), true), 404, 'That folder was not found.');
        abort_if($manage && ! HrLibrary::canManage($v, $f->centre_id), 403, 'This folder belongs to another centre: its directors or your agency admins change it.');

        return $f;
    }

    private function note(array $v, string $action, string $type, int $id, array $payload = []): void
    {
        $this->hrNote($v['aid'], $action, $type, $id, $payload);
    }

    /** Validated access fields -> columns. */
    private function accessRow(Request $request, array $v, string $default = 'inherit'): array
    {
        $d = $request->validate(['access_mode' => 'nullable|in:' . implode(',', HrLibrary::MODES), 'access_roles' => 'nullable|array|max:10', 'access_roles.*' => 'string',
            'access_centres' => 'nullable|array|max:200', 'access_centres.*' => 'integer', 'access_people' => 'nullable|array|max:1000', 'access_people.*' => 'integer']);
        $mode = $d['access_mode'] ?? $default;
        $roles = array_values(array_intersect(array_keys(HrLibrary::ROLES), (array) ($d['access_roles'] ?? [])));
        $centres = array_values(array_intersect(array_map('intval', (array) ($d['access_centres'] ?? [])), $v['admin'] ? Live::centreIds($v['aid']) : (array) $v['scope']));
        $people = array_values(array_intersect(array_map('intval', (array) ($d['access_people'] ?? [])), $v['pool']));
        abort_if($mode === 'custom' && ! $roles && ! $centres && ! $people, 422, 'Choose at least one role, centre or person, or pick another option for who can see it.');

        return ['access_mode' => $mode, 'access_roles' => $mode === 'custom' && $roles ? json_encode($roles) : null,
            'access_centres' => $mode === 'custom' && $centres ? json_encode($centres) : null, 'access_people' => $mode === 'custom' && $people ? json_encode($people) : null];
    }

    /** The owning centre a manager may give an item: admins any open centre or none (agency-wide); directors one of theirs. */
    private function centreFor(array $v, $asked, $fallback = null): ?int
    {
        $open = Live::centreIds($v['aid']);
        if ($v['admin']) {
            if ($asked === null || $asked === '' || (int) $asked === 0) return null;
            abort_unless(in_array((int) $asked, $open, true), 422, 'Choose one of your centres.');

            return (int) $asked;
        }
        $mine = array_values(array_intersect((array) $v['scope'], $open));
        abort_unless($mine, 403, 'You are not placed at a centre yet, so you cannot add documents.');
        $c = ($asked !== null && $asked !== '' && (int) $asked > 0) ? (int) $asked : ($fallback !== null && in_array((int) $fallback, $mine, true) ? (int) $fallback : $mine[0]);
        abort_unless(in_array($c, $mine, true), 422, 'Choose one of your own centres.');

        return $c;
    }

    private function ownerFor(array $v, $asked): ?int
    {
        if ($asked === null || $asked === '' || (int) $asked === 0) return null;
        abort_unless(in_array((int) $asked, $v['pool'], true), 422, 'Choose an owner from your staff.');

        return (int) $asked;
    }

    private function metaRules(): array
    {
        return ['title' => 'required|string|max:200', 'description' => 'nullable|string|max:4000', 'category' => 'nullable|string|max:60',
            'tags' => 'nullable|string|max:255', 'owner_user_id' => 'nullable|integer', 'review_on' => 'nullable|date_format:Y-m-d',
            'review_every_months' => 'nullable|integer|min:1|max:60', 'centre_id' => 'nullable|integer'];
    }

    private function tags(?string $t): ?string
    {
        $list = array_values(array_unique(array_filter(array_map(fn ($x) => mb_substr(trim($x), 0, 40), explode(',', (string) $t)))));

        return $list ? mb_substr(implode(', ', $list), 0, 255) : null;
    }

    private function fileRow(array $v, $file): array
    {
        $p = HrDocs::put($v['aid'], $file);
        $rel = ProtectedMedia::relative($p['file_path']);
        if ($rel) FileRefs::record($rel, $v['aid'], $v['uid'], 'upload');

        return $p;
    }

    private function refresh(int $docId): void
    {
        $latest = DB::table('hr_library_versions')->where('document_id', $docId)->orderByDesc('version_no')->first();
        $d = DB::table('hr_library_docs')->where('id', $docId)->first();
        $status = $latest ? ($latest->status === 'superseded' ? ($d->published_version_id ? 'published' : 'draft') : $latest->status) : 'draft';
        DB::table('hr_library_docs')->where('id', $docId)->update(['latest_version_id' => $latest->id ?? null, 'status' => $status, 'updated_at' => now()]);
    }

    // ── reading ───────────────────────────────────────────────────────────────────────

    /** GET /hr/library ?q= &archived=1 &summary=1 — the tree and documents this caller may see. */
    public function index(Request $request): JsonResponse
    {
        $v = $this->v($request);
        $aid = $v['aid'];
        $folders = HrLibrary::folders($aid);
        $all = DB::table('hr_library_docs')->where('agency_id', $aid)->orderBy('title')->get();
        $seen = $all->filter(fn ($d) => HrLibrary::canSee($v, $d, $folders))->values();
        $today = AgencyTime::today($aid);
        $live = $seen->filter(fn ($d) => ! $d->archived_at);
        $summary = null;
        if ($v['manager']) {
            $mine = $live->filter(fn ($d) => HrLibrary::canManage($v, $d->centre_id));
            $summary = ['to_approve' => $mine->where('status', 'submitted')->count(), 'returned' => $mine->where('status', 'returned')->count(),
                'drafts' => $mine->where('status', 'draft')->count(),
                'review_overdue' => $mine->filter(fn ($d) => $d->published_version_id && HrLibrary::reviewState($d->review_on, $today) === 'overdue')->count(),
                'review_soon' => $mine->filter(fn ($d) => $d->published_version_id && HrLibrary::reviewState($d->review_on, $today) === 'soon')->count(),
                'published' => $mine->filter(fn ($d) => (bool) $d->published_version_id)->count()];
        }
        if ($request->boolean('summary')) {
            abort_unless($v['manager'], 403, 'Directors and admins only.');
            $att = $live->filter(fn ($d) => HrLibrary::canManage($v, $d->centre_id) && ($d->status === 'submitted' || ($d->published_version_id && in_array(HrLibrary::reviewState($d->review_on, $today), ['overdue', 'soon'], true))))
                ->sortBy(fn ($d) => ($d->status === 'submitted' ? '0' : '1') . (string) $d->review_on)->take(8);

            return response()->json(['summary' => $summary, 'attention' => HrLibrary::shapeMany($v, $att, $folders)]);
        }
        $list = $v['manager'] && $request->boolean('archived') ? $seen : $live;
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if ($q !== '') {
            $list = $list->filter(function ($d) use ($q, $aid) {
                $hay = mb_strtolower(implode(' ', [$d->title, $d->description, $d->tags, $d->category, HrLibrary::ref($aid, $d->doc_no)]));
                foreach (preg_split('/\s+/u', $q) as $w) if ($w !== '' && mb_strpos($hay, $w) === false) return false;

                return true;
            });
        }
        $fids = HrLibrary::visibleFolders($v, $folders, $seen, ! $v['manager']);
        $centres = HrLibrary::centreNames($aid);
        $counts = [];
        foreach ($live as $d) $counts[(int) $d->folder_id] = ($counts[(int) $d->folder_id] ?? 0) + 1;
        $fout = [];
        foreach ($fids as $fid) {
            $f = $folders[$fid];
            $row = ['id' => (int) $f->id, 'parent_id' => $f->parent_id && in_array((int) $f->parent_id, $fids, true) ? (int) $f->parent_id : null, 'name' => $f->name,
                'count' => $counts[(int) $f->id] ?? 0];
            if ($v['manager']) {
                $own = HrLibrary::spec($f);
                $row += ['centre_id' => $f->centre_id ? (int) $f->centre_id : null, 'centre' => $f->centre_id ? ($centres[(int) $f->centre_id] ?? null) : null,
                    'can_manage' => HrLibrary::canManage($v, $f->centre_id), 'access' => ['mode' => $own['mode'], 'roles' => $own['roles'], 'centres' => $own['centres'], 'people' => $own['people']],
                    'access_label' => HrLibrary::label(HrLibrary::effective($f, false, $folders), $folders, $centres)];
            }
            $fout[] = $row;
        }
        usort($fout, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        $res = ['folders' => $fout, 'documents' => HrLibrary::shapeMany($v, $list, $folders), 'searched' => $q !== '',
            'can' => ['manage' => $v['manager'], 'admin' => $v['admin'], 'agency_wide' => $v['admin']], 'summary' => $summary, 'today' => $today];
        if ($v['manager']) {
            $mine = $v['admin'] ? array_keys($centres) : array_values(array_intersect((array) $v['scope'], array_keys($centres)));
            $res['choices'] = ['roles' => HrLibrary::ROLES, 'categories' => HrLibrary::CATEGORIES, 'statuses' => HrLibrary::STATUSES,
                'centres' => collect($centres)->filter(fn ($n, $id) => in_array((int) $id, $mine, true))->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values(),
                'staff' => DB::table('users')->whereIn('id', $v['pool'] ?: [0])->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name'])
                    ->map(fn ($u) => ['id' => (int) $u->id, 'name' => $this->hrName($u)])->values()];
        }

        return response()->json($res);
    }

    /** GET /hr/library/{id} — one document: its versions (managers; staff: the published one), acknowledgements per version and its history (managers). */
    public function show(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $d = $this->doc($v, $id);
        $folders = HrLibrary::folders($v['aid']);
        $manage = HrLibrary::canManage($v, $d->centre_id);
        $vers = DB::table('hr_library_versions')->where('document_id', $id)->orderByDesc('version_no')->get();
        if (! $manage) $vers = $vers->where('id', (int) $d->published_version_id)->values();
        $names = HrLibrary::names(array_merge($vers->pluck('uploaded_by_id')->all(), $vers->pluck('submitted_by_id')->all(), $vers->pluck('returned_by_id')->all(), $vers->pluck('approved_by_id')->all()));
        $byId = $vers->keyBy('id')->all();
        $out = ['document' => HrLibrary::shapeMany($v, [$d], $folders)[0],
            'versions' => $vers->map(fn ($x) => HrLibrary::versionShape($v['aid'], $x, $names, $d->published_version_id ? (int) $d->published_version_id : null, $byId))->values()];
        $f = $folders[(int) $d->folder_id] ?? null;
        $path = [];
        for ($g = 0; $f && $g < 40; $g++) { array_unshift($path, $f->name); $f = $f->parent_id ? ($folders[(int) $f->parent_id] ?? null) : null; }
        $out['path'] = $v['manager'] ? $path : [];
        if ($manage) {
            $acks = DB::table('hr_library_acks')->where('document_id', $id)->whereIn('user_id', $v['staff_ids'] ?: [0])
                ->selectRaw('version_id, COUNT(*) asked, SUM(read_at IS NOT NULL) opened, SUM(acknowledged_at IS NOT NULL) done')->groupBy('version_id')->get()->keyBy('version_id');
            $out['acks'] = $vers->filter(fn ($x) => isset($acks[$x->id]))->map(fn ($x) => ['version_id' => (int) $x->id, 'no' => (int) $x->version_no,
                'asked' => (int) $acks[$x->id]->asked, 'opened' => (int) $acks[$x->id]->opened, 'done' => (int) $acks[$x->id]->done])->values();
            $hist = DB::table('audit_logs')->where('agency_id', $v['aid'])->where('entity_type', 'hr_library_doc')->where('entity_id', $id)->orderByDesc('id')->limit(100)->get(['user_id', 'action', 'payload', 'created_at']);
            $hn = HrLibrary::names($hist->pluck('user_id')->all());
            $out['history'] = $hist->map(fn ($h) => ['at' => $h->created_at, 'who' => $h->user_id ? ($hn[(int) $h->user_id] ?? null) : null, 'action' => $h->action,
                'version' => (json_decode((string) $h->payload, true) ?: [])['version'] ?? null])->values();
        }

        return response()->json($out);
    }

    /** GET /hr/library/mine — my documents to read and acknowledge, documents waiting for my approval, reviews due on documents I own. */
    public function mine(Request $request): JsonResponse
    {
        $v = $this->v($request);
        $aid = $v['aid'];
        $folders = HrLibrary::folders($aid);
        $today = AgencyTime::today($aid);
        $asks = DB::table('hr_library_acks as a')->join('hr_library_docs as d', 'd.id', '=', 'a.document_id')->where('a.agency_id', $aid)->where('a.user_id', $v['uid'])
            ->whereNull('a.acknowledged_at')->whereColumn('a.version_id', 'd.published_version_id')->whereNull('d.archived_at')->select('d.*', 'a.due_on as ack_due', 'a.read_at as ack_read')->get();
        $toRead = $asks->filter(fn ($d) => HrLibrary::canSee($v, $d, $folders))->map(fn ($d) => ['id' => (int) $d->id, 'ref' => HrLibrary::ref($aid, $d->doc_no), 'title' => $d->title,
            'due_on' => $d->ack_due, 'read_at' => $d->ack_read, 'overdue' => $d->ack_due && $d->ack_due < $today])->values();
        $docs = DB::table('hr_library_docs')->where('agency_id', $aid)->whereNull('archived_at')->get();
        $approve = $v['manager'] ? $docs->filter(fn ($d) => $d->status === 'submitted' && HrLibrary::canManage($v, $d->centre_id) && isset($folders[(int) $d->folder_id]))
            ->map(fn ($d) => ['id' => (int) $d->id, 'ref' => HrLibrary::ref($aid, $d->doc_no), 'title' => $d->title])->values() : collect();
        $reviews = $docs->filter(fn ($d) => (int) $d->owner_user_id === $v['uid'] && $d->published_version_id && in_array(HrLibrary::reviewState($d->review_on, $today), ['soon', 'overdue'], true)
            && HrLibrary::canSee($v, $d, $folders))->map(fn ($d) => ['id' => (int) $d->id, 'ref' => HrLibrary::ref($aid, $d->doc_no), 'title' => $d->title, 'review_on' => $d->review_on,
            'overdue' => HrLibrary::reviewState($d->review_on, $today) === 'overdue', 'manage' => HrLibrary::canManage($v, $d->centre_id)])->values();

        return response()->json(['to_read' => $toRead, 'to_approve' => $approve, 'reviews' => $reviews]);
    }

    /** GET /hr/library/versions/{vid}/open — a short-lived signed link. Staff: the published version only. Records "opened" on my request to read. */
    public function open(Request $request, int $vid): JsonResponse
    {
        $v = $this->v($request);
        $x = DB::table('hr_library_versions')->where('id', $vid)->where('agency_id', $v['aid'])->first();
        abort_unless($x, 404, 'That version was not found.');
        $d = $this->doc($v, (int) $x->document_id);
        $manage = HrLibrary::canManage($v, $d->centre_id);
        abort_unless($manage || ((int) $d->published_version_id === $vid && ! $d->archived_at), 404, 'That version was not found.');
        DB::table('hr_library_acks')->where('version_id', $vid)->where('user_id', $v['uid'])->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['url' => ProtectedMedia::sign($x->file_path, $x->file_name), 'name' => $x->file_name, 'mime' => $x->file_mime,
            'title' => $d->title . ' (v' . $x->version_no . ')', 'previewable' => HrLibrary::previewable($x->file_mime)]);
    }

    // ── documents ─────────────────────────────────────────────────────────────────────

    /** POST /hr/library — a new document (version 1, a draft) in a folder the caller can see. */
    public function store(Request $request): JsonResponse
    {
        $v = $this->v($request);
        $this->needManager($v);
        $d = $request->validate(['file' => 'required|' . HrDocs::FILE_RULE, 'folder_id' => 'required|integer', 'change_note' => 'nullable|string|max:500'] + $this->metaRules(), self::FILE_MSG);
        $f = $this->folder($v, (int) $d['folder_id']);
        $centre = $this->centreFor($v, $d['centre_id'] ?? null, $f->centre_id);
        $access = $this->accessRow($request, $v);
        $owner = $this->ownerFor($v, $d['owner_user_id'] ?? ($v['staff'] ? $v['uid'] : null));
        $p = $this->fileRow($v, $request->file('file'));
        $id = DB::transaction(function () use ($v, $d, $f, $centre, $access, $owner, $p) {
            $id = (int) DB::table('hr_library_docs')->insertGetId($access + ['agency_id' => $v['aid'], 'doc_no' => HrLibrary::nextNo($v['aid']), 'folder_id' => (int) $f->id,
                'centre_id' => $centre, 'title' => trim($d['title']), 'description' => $d['description'] ?? null, 'category' => $d['category'] ?? null, 'tags' => $this->tags($d['tags'] ?? null),
                'owner_user_id' => $owner, 'review_on' => $d['review_on'] ?? null, 'review_every_months' => $d['review_every_months'] ?? null, 'status' => 'draft',
                'created_by_id' => $v['uid'], 'created_at' => now(), 'updated_at' => now()]);
            $vid = (int) DB::table('hr_library_versions')->insertGetId($p + ['document_id' => $id, 'agency_id' => $v['aid'], 'version_no' => 1,
                'change_note' => $d['change_note'] ?? 'First version', 'status' => 'draft', 'uploaded_by_id' => $v['uid'], 'created_at' => now(), 'updated_at' => now()]);
            DB::table('hr_library_docs')->where('id', $id)->update(['latest_version_id' => $vid]);

            return $id;
        });
        $this->note($v, 'hr.library.created', 'hr_library_doc', $id, ['version' => 1, 'folder_id' => (int) $f->id]);

        return response()->json(['ok' => true, 'id' => $id], 201);
    }

    /** PUT /hr/library/{id} — title, description, category, tags, owner, review date, owning centre, who can see it. */
    public function update(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        $d = $request->validate($this->metaRules());
        $row = $this->accessRow($request, $v, (string) $doc->access_mode) + ['title' => trim($d['title']), 'description' => $d['description'] ?? null, 'category' => $d['category'] ?? null,
            'tags' => $this->tags($d['tags'] ?? null), 'owner_user_id' => $this->ownerFor($v, $d['owner_user_id'] ?? null), 'review_on' => $d['review_on'] ?? null,
            'review_every_months' => $d['review_every_months'] ?? null, 'updated_at' => now()];
        if ($request->has('centre_id')) $row['centre_id'] = $this->centreFor($v, $d['centre_id'] ?? null, $doc->centre_id);
        DB::table('hr_library_docs')->where('id', $id)->update($row);
        $this->note($v, 'hr.library.updated', 'hr_library_doc', $id, ['access' => $row['access_mode']]);

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/{id}/versions — upload a new version (a draft); every earlier version is kept. */
    public function upload(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        abort_if((bool) $doc->archived_at, 422, 'Restore this document before adding a version.');
        $d = $request->validate(['file' => 'required|' . HrDocs::FILE_RULE, 'change_note' => 'required|string|max:500'],
            self::FILE_MSG + ['change_note.required' => 'Say what changed in this version.']);
        $p = $this->fileRow($v, $request->file('file'));
        $no = $this->addVersion($v, $doc, $p, trim($d['change_note']), null);
        $this->note($v, 'hr.library.version_added', 'hr_library_doc', $id, ['version' => $no]);

        return response()->json(['ok' => true, 'version' => $no], 201);
    }

    private function addVersion(array $v, object $doc, array $p, string $note, ?int $restoredFrom): int
    {
        return DB::transaction(function () use ($v, $doc, $p, $note, $restoredFrom) {
            DB::table('hr_library_docs')->where('id', $doc->id)->lockForUpdate()->first();
            // A draft, returned or waiting version this one replaces is kept, marked superseded.
            DB::table('hr_library_versions')->where('document_id', $doc->id)->whereIn('status', ['draft', 'submitted', 'returned'])->update(['status' => 'superseded', 'updated_at' => now()]);
            $no = (int) DB::table('hr_library_versions')->where('document_id', $doc->id)->max('version_no') + 1;
            DB::table('hr_library_versions')->insert($p + ['document_id' => (int) $doc->id, 'agency_id' => $v['aid'], 'version_no' => $no, 'change_note' => mb_substr($note, 0, 500),
                'restored_from_id' => $restoredFrom, 'status' => 'draft', 'uploaded_by_id' => $v['uid'], 'created_at' => now(), 'updated_at' => now()]);
            $this->refresh((int) $doc->id);

            return $no;
        });
    }

    /** POST /hr/library/versions/{vid}/restore — an earlier version becomes the newest version again (a draft, same file). */
    public function restore(Request $request, int $vid): JsonResponse
    {
        $v = $this->v($request);
        [$doc, $x] = $this->version($v, $vid);
        abort_if((bool) $doc->archived_at, 422, 'Restore this document before adding a version.');
        $no = $this->addVersion($v, $doc, ['file_path' => $x->file_path, 'file_name' => $x->file_name, 'file_mime' => $x->file_mime, 'file_size' => (int) $x->file_size],
            'Restored from version ' . $x->version_no, (int) $x->id);
        $this->note($v, 'hr.library.version_restored', 'hr_library_doc', (int) $doc->id, ['version' => $no, 'from' => (int) $x->version_no]);

        return response()->json(['ok' => true, 'version' => $no], 201);
    }

    /** POST /hr/library/versions/{vid}/submit — send the newest version for approval. */
    public function submit(Request $request, int $vid): JsonResponse
    {
        $v = $this->v($request);
        [$doc, $x] = $this->version($v, $vid);
        abort_unless((int) $doc->latest_version_id === $vid && in_array($x->status, ['draft', 'returned'], true), 422, 'Only the newest draft can be sent for approval.');
        abort_if((bool) $doc->archived_at, 422, 'Restore this document first.');
        DB::table('hr_library_versions')->where('id', $vid)->update(['status' => 'submitted', 'submitted_at' => now(), 'submitted_by_id' => $v['uid'], 'updated_at' => now()]);
        $this->refresh((int) $doc->id);
        $this->note($v, 'hr.library.submitted', 'hr_library_doc', (int) $doc->id, ['version' => (int) $x->version_no]);
        $to = array_values(array_diff(HrLibrary::approvers($v['aid'], $doc), [$v['uid']]));
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        HrLibrary::notify($v['aid'], $to, HrLibrary::TYPE_TEAM, "\u{1F4C2} To approve: " . $doc->title . ' (v' . $x->version_no . ')',
            'A new version is waiting for your approval before staff see it.', 'hr-documents', (int) $doc->id,
            ['subject' => 'To approve: ' . $doc->title, 'heading' => 'A document is waiting for approval',
             'lines' => ['Version ' . (int) $x->version_no . ' of <b>' . $e($doc->title) . '</b> was sent for approval. Staff keep seeing the published version until it is approved.'],
             'where' => 'HR > Documents & letters']);

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/versions/{vid}/approve {reack} — approve and publish (stamped). Staff see this version from now on. */
    public function approve(Request $request, int $vid): JsonResponse
    {
        $v = $this->v($request);
        [$doc, $x] = $this->version($v, $vid);
        abort_unless((int) $doc->latest_version_id === $vid && in_array($x->status, ['draft', 'submitted'], true), 422, 'Only the newest draft or the version waiting for approval can be published.');
        abort_if((bool) $doc->archived_at, 422, 'Restore this document first.');
        $reack = $request->boolean('reack');
        $stamp = SignatureStamp::capture($request);
        $moved = 0;
        $again = [];
        DB::transaction(function () use ($v, $doc, $x, $vid, $reack, $stamp, &$moved, &$again) {
            DB::table('hr_library_versions')->where('document_id', $doc->id)->where('status', 'published')->update(['status' => 'superseded', 'updated_at' => now()]);
            DB::table('hr_library_versions')->where('id', $vid)->update(['status' => 'published', 'approved_at' => now(), 'approved_by_id' => $v['uid'],
                'approved_ip' => $stamp['ip'], 'approved_location' => $stamp['location'] !== null ? mb_substr($stamp['location'], 0, 160) : null,
                'submitted_at' => $x->submitted_at ?? now(), 'submitted_by_id' => $x->submitted_by_id ?? $v['uid'], 'published_at' => now(), 'reack_required' => $reack, 'updated_at' => now()]);
            DB::table('hr_library_docs')->where('id', $doc->id)->update(['published_version_id' => $vid, 'updated_at' => now()]);
            $this->refresh((int) $doc->id);
            $earlier = DB::table('hr_library_acks')->where('document_id', $doc->id)->where('version_id', '!=', $vid)->get();
            if ($reack) {
                foreach ($earlier->pluck('user_id')->unique() as $uid) {
                    $due = $earlier->where('user_id', $uid)->whereNull('acknowledged_at')->max('due_on');
                    if (DB::table('hr_library_acks')->insertOrIgnore(['agency_id' => $v['aid'], 'document_id' => (int) $doc->id, 'version_id' => $vid, 'user_id' => (int) $uid,
                        'requested_by_id' => $v['uid'], 'requested_at' => now(), 'due_on' => $due])) $again[] = (int) $uid;
                }
            } else {
                // Still outstanding on an earlier version: they now read this one.
                foreach ($earlier->whereNull('acknowledged_at') as $a) {
                    if (DB::table('hr_library_acks')->where('version_id', $vid)->where('user_id', $a->user_id)->exists()) continue;
                    $moved += DB::table('hr_library_acks')->where('id', $a->id)->update(['version_id' => $vid, 'read_at' => null]);
                }
            }
        });
        $this->note($v, 'hr.library.approved', 'hr_library_doc', (int) $doc->id, ['version' => (int) $x->version_no, 'reack' => $reack]);
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $sub = (int) ($x->submitted_by_id ?? 0);
        if ($sub && $sub !== $v['uid']) {
            HrLibrary::notify($v['aid'], [$sub], HrLibrary::TYPE_TEAM, "\u{2705} Published: " . $doc->title . ' (v' . $x->version_no . ')', 'Your version was approved. Staff now see it.', 'hr-documents', (int) $doc->id);
        }
        if ($again) {
            $this->askToRead($v, $doc, $again, true);
        }

        return response()->json(['ok' => true, 'reack' => count($again), 'moved' => $moved]);
    }

    /** POST /hr/library/versions/{vid}/return {reason} — send a waiting version back with a reason. */
    public function returnVersion(Request $request, int $vid): JsonResponse
    {
        $v = $this->v($request);
        [$doc, $x] = $this->version($v, $vid);
        $d = $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Say what needs to change.']);
        abort_unless($x->status === 'submitted', 422, 'Only a version waiting for approval can be returned.');
        DB::table('hr_library_versions')->where('id', $vid)->update(['status' => 'returned', 'returned_at' => now(), 'returned_by_id' => $v['uid'], 'return_reason' => trim($d['reason']), 'updated_at' => now()]);
        $this->refresh((int) $doc->id);
        $this->note($v, 'hr.library.returned', 'hr_library_doc', (int) $doc->id, ['version' => (int) $x->version_no]);
        $sub = (int) ($x->submitted_by_id ?: $x->uploaded_by_id);
        if ($sub && $sub !== $v['uid']) {
            $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            HrLibrary::notify($v['aid'], [$sub], HrLibrary::TYPE_TEAM, "\u{21A9}\u{FE0F} Returned: " . $doc->title . ' (v' . $x->version_no . ')', trim($d['reason']), 'hr-documents', (int) $doc->id,
                ['subject' => 'Returned: ' . $doc->title, 'heading' => 'A document was sent back',
                 'lines' => ['Version ' . (int) $x->version_no . ' of <b>' . $e($doc->title) . '</b> was returned with this note:', '<i>' . $e(trim($d['reason'])) . '</i>'],
                 'where' => 'HR > Documents & letters']);
        }

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/{id}/archive — off everyone's list; versions, files and acknowledgements are kept. */
    public function archive(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        abort_if((bool) $doc->archived_at, 422, 'This document is already archived.');
        DB::table('hr_library_docs')->where('id', $id)->update(['archived_at' => now(), 'archived_by_id' => $v['uid'], 'status' => 'archived', 'updated_at' => now()]);
        $this->note($v, 'hr.library.archived', 'hr_library_doc', $id, []);

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/{id}/unarchive */
    public function unarchive(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        abort_unless((bool) $doc->archived_at, 422, 'This document is not archived.');
        DB::table('hr_library_docs')->where('id', $id)->update(['archived_at' => null, 'archived_by_id' => null, 'updated_at' => now()]);
        $this->refresh($id);
        $this->note($v, 'hr.library.unarchived', 'hr_library_doc', $id, []);

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/{id}/move {folder_id} */
    public function move(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        $d = $request->validate(['folder_id' => 'required|integer']);
        $f = $this->folder($v, (int) $d['folder_id']);
        DB::table('hr_library_docs')->where('id', $id)->update(['folder_id' => (int) $f->id, 'updated_at' => now()]);
        $this->note($v, 'hr.library.moved', 'hr_library_doc', $id, ['from' => (int) $doc->folder_id, 'to' => (int) $f->id]);

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/{id}/reviewed {next_review_on} — the owner or a manager confirms it was reviewed. */
    public function reviewed(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id);
        abort_unless(HrLibrary::canManage($v, $doc->centre_id) || (int) $doc->owner_user_id === $v['uid'], 403, 'Only its owner or a manager can mark it reviewed.');
        abort_unless($doc->published_version_id && ! $doc->archived_at, 422, 'Only a published document is reviewed.');
        $d = $request->validate(['next_review_on' => 'nullable|date_format:Y-m-d']);
        $today = AgencyTime::today($v['aid']);
        $next = $d['next_review_on'] ?? ($doc->review_every_months ? Carbon::parse($today)->addMonthsNoOverflow((int) $doc->review_every_months)->toDateString() : null);
        abort_if($next !== null && $next <= $today, 422, 'Choose a next review date after today.');
        DB::table('hr_library_docs')->where('id', $id)->update(['last_reviewed_at' => now(), 'last_reviewed_by_id' => $v['uid'], 'review_on' => $next, 'updated_at' => now()]);
        $this->note($v, 'hr.library.reviewed', 'hr_library_doc', $id, ['next' => $next]);

        return response()->json(['ok' => true, 'review_on' => $next]);
    }

    // ── read & acknowledge ────────────────────────────────────────────────────────────

    /** POST /hr/library/{id}/send {all, roles[], centres[], people[], due_on} — ask people to read and acknowledge the published version. */
    public function send(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        abort_unless($doc->published_version_id && ! $doc->archived_at, 422, 'Publish the document before sending it to staff.');
        $d = $request->validate(['all' => 'nullable|boolean', 'roles' => 'nullable|array', 'roles.*' => 'string', 'centres' => 'nullable|array', 'centres.*' => 'integer',
            'people' => 'nullable|array|max:1000', 'people.*' => 'integer', 'due_on' => 'nullable|date_format:Y-m-d']);
        abort_if(! empty($d['due_on']) && $d['due_on'] < AgencyTime::today($v['aid']), 422, 'The date to read it by has passed.');
        $pool = $v['pool'];
        $facts = HrLibrary::facts($v['aid'], $pool);
        $roles = array_values(array_intersect(array_keys(HrLibrary::ROLES), (array) ($d['roles'] ?? [])));
        $centres = array_map('intval', (array) ($d['centres'] ?? []));
        $people = array_map('intval', (array) ($d['people'] ?? []));
        $all = (bool) ($d['all'] ?? false);
        abort_if(! $all && ! $roles && ! $centres && ! $people, 422, 'Choose who should read it.');
        $chosen = array_values(array_filter($pool, function ($uid) use ($facts, $all, $roles, $centres, $people) {
            if ($all || in_array($uid, $people, true)) return true;
            if (! $roles && ! $centres) return false;
            $f = $facts[$uid] ?? ['roles' => [], 'centres' => []];

            return (! $roles || array_intersect($roles, $f['roles'])) && (! $centres || array_intersect($centres, $f['centres']));
        }));
        $folders = HrLibrary::folders($v['aid']);
        $staffSet = array_flip($v['staff_ids']);
        $can = array_values(array_filter($chosen, fn ($uid) => HrLibrary::personCanSee($uid, $doc, $folders, $facts, $staffSet)));
        $vid = (int) $doc->published_version_id;
        $new = [];
        foreach ($can as $uid) {
            if (DB::table('hr_library_acks')->insertOrIgnore(['agency_id' => $v['aid'], 'document_id' => $id, 'version_id' => $vid, 'user_id' => $uid,
                'requested_by_id' => $v['uid'], 'requested_at' => now(), 'due_on' => $d['due_on'] ?? null])) $new[] = $uid;
        }
        if ($new) $this->askToRead($v, $doc, $new, false, $d['due_on'] ?? null);
        $this->note($v, 'hr.library.sent', 'hr_library_doc', $id, ['asked' => count($new), 'version' => (int) DB::table('hr_library_versions')->where('id', $vid)->value('version_no')]);

        return response()->json(['ok' => true, 'asked' => count($new), 'already' => count($can) - count($new), 'no_access' => count($chosen) - count($can)]);
    }

    private function askToRead(array $v, object $doc, array $uids, bool $again, ?string $due = null): array
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $by = $due ? ' by ' . Carbon::parse($due)->format('M j, Y') : '';

        return HrLibrary::notify($v['aid'], $uids, HrLibrary::TYPE_READ, "\u{1F4C2} " . ($again ? 'Updated, please read again: ' : 'Please read: ') . $doc->title,
            'Open it in My HR and confirm you have read and understood it' . $by . '.', 'my-hr?go=library', (int) $doc->id,
            ['subject' => ($again ? 'Updated, please read again: ' : 'Please read: ') . $doc->title, 'heading' => $again ? 'A document you read has changed' : 'A document to read',
             'lines' => [($again ? 'A new version of <b>' . $e($doc->title) . '</b> was published.' : 'Your agency asks you to read <b>' . $e($doc->title) . '</b>.')
                 . ' Open it and tick "I have read and understood"' . $e($by) . '.'],
             'where' => 'My HR > Company documents']);
    }

    /** GET /hr/library/{id}/acks ?version= — who was asked, who opened it, who acknowledged (stamped), per version. */
    public function acks(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        $vers = DB::table('hr_library_versions')->where('document_id', $id)->orderByDesc('version_no')->get(['id', 'version_no', 'status']);
        $vid = (int) ($request->query('version') ?: $doc->published_version_id);
        abort_unless($vers->contains('id', $vid) || ! $vid, 404, 'That version was not found.');
        $rows = DB::table('hr_library_acks')->where('document_id', $id)->where('version_id', $vid)->whereIn('user_id', $v['pool'] ?: [0])->get();
        $names = HrLibrary::names($rows->pluck('user_id')->all());
        $people = $rows->map(function ($a) use ($names, $v) {
            $l = $a->acknowledged_at && ($a->ack_ip !== null || $a->ack_location !== null) ? SignatureStamp::lines($a->acknowledged_at, $a->ack_ip, $a->ack_location, $v['aid']) : [];

            return ['user_id' => (int) $a->user_id, 'name' => $names[(int) $a->user_id] ?? '', 'requested_at' => $a->requested_at, 'due_on' => $a->due_on, 'read_at' => $a->read_at,
                'acknowledged_at' => $a->acknowledged_at, 'stamp' => $l ? ['ip' => $l['ip'], 'location' => $l['location']] : null, 'reminded_at' => $a->reminded_at, 'remind_count' => (int) $a->remind_count];
        })->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $asked = DB::table('hr_library_acks')->where('document_id', $id)->whereIn('user_id', $v['pool'] ?: [0])->selectRaw('version_id, COUNT(*) n')->groupBy('version_id')->pluck('n', 'version_id');

        return response()->json(['version_id' => $vid, 'live_version_id' => (int) $doc->published_version_id,
            'versions' => $vers->map(fn ($x) => ['id' => (int) $x->id, 'no' => (int) $x->version_no, 'status' => $x->status, 'asked' => (int) ($asked[$x->id] ?? 0)])->values(), 'people' => $people]);
    }

    /** POST /hr/library/{id}/remind — a reminder to everyone still outstanding on the published version (not twice in 12 hours). */
    public function remind(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id, true);
        abort_unless($doc->published_version_id && ! $doc->archived_at, 422, 'Only a published document can be chased.');
        $cut = now()->subHours(HrLibrary::REMIND_GAP_HOURS);
        $rows = DB::table('hr_library_acks')->where('document_id', $id)->where('version_id', (int) $doc->published_version_id)->whereNull('acknowledged_at')
            ->whereIn('user_id', $v['pool'] ?: [0])->where(fn ($w) => $w->whereNull('reminded_at')->orWhere('reminded_at', '<', $cut))->get();
        $uids = $rows->pluck('user_id')->map(fn ($x) => (int) $x)->all();
        if ($uids) {
            $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            HrLibrary::notify($v['aid'], $uids, HrLibrary::TYPE_READ, "\u{1F4C2} Reminder, please read: " . $doc->title, 'Open it in My HR and confirm you have read and understood it.', 'my-hr?go=library', $id,
                ['subject' => 'Reminder, please read: ' . $doc->title, 'heading' => 'A reminder to read a document',
                 'lines' => ['Your agency is still waiting for you to read <b>' . $e($doc->title) . '</b> and tick "I have read and understood".'], 'where' => 'My HR > Company documents']);
            DB::table('hr_library_acks')->whereIn('id', $rows->pluck('id')->all())->update(['reminded_at' => now(), 'remind_count' => DB::raw('remind_count + 1')]);
        }
        $this->note($v, 'hr.library.reminded', 'hr_library_doc', $id, ['count' => count($uids)]);

        return response()->json(['ok' => true, 'reminded' => count($uids)]);
    }

    /** POST /hr/library/{id}/acknowledge — "I have read and understood" (stamped), after opening the published version. */
    public function acknowledge(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $doc = $this->doc($v, $id);
        $a = DB::table('hr_library_acks')->where('document_id', $id)->where('user_id', $v['uid'])->where('version_id', (int) $doc->published_version_id)->first();
        abort_unless($a, 422, 'Nobody asked you to acknowledge this document.');
        abort_if((bool) $a->acknowledged_at, 422, 'You have already acknowledged this version.');
        abort_unless((bool) $a->read_at, 422, 'Open the document and read it first.');
        $s = SignatureStamp::capture($request);
        DB::table('hr_library_acks')->where('id', $a->id)->update(['acknowledged_at' => now(), 'ack_ip' => $s['ip'], 'ack_location' => $s['location'] !== null ? mb_substr($s['location'], 0, 160) : null]);
        $this->note($v, 'hr.library.acknowledged', 'hr_library_doc', $id, ['version' => (int) DB::table('hr_library_versions')->where('id', (int) $doc->published_version_id)->value('version_no')]);

        return response()->json(['ok' => true]);
    }

    // ── folders ───────────────────────────────────────────────────────────────────────

    /** POST /hr/library/folders {name, parent_id, centre_id, access} */
    public function createFolder(Request $request): JsonResponse
    {
        $v = $this->v($request);
        $this->needManager($v);
        $d = $request->validate(['name' => 'required|string|max:120', 'parent_id' => 'nullable|integer', 'centre_id' => 'nullable|integer']);
        $parent = ! empty($d['parent_id']) ? $this->folder($v, (int) $d['parent_id']) : null;
        $centre = $this->centreFor($v, $d['centre_id'] ?? null, $parent->centre_id ?? null);
        $row = $this->accessRow($request, $v, $parent ? 'inherit' : 'managers');
        $id = (int) DB::table('hr_library_folders')->insertGetId($row + ['agency_id' => $v['aid'], 'parent_id' => $parent ? (int) $parent->id : null, 'centre_id' => $centre,
            'name' => trim($d['name']), 'created_by_id' => $v['uid'], 'created_at' => now(), 'updated_at' => now()]);
        $this->note($v, 'hr.library.folder_created', 'hr_library_folder', $id, ['parent_id' => $parent->id ?? null, 'access' => $row['access_mode']]);

        return response()->json(['ok' => true, 'id' => $id], 201);
    }

    /** PUT /hr/library/folders/{id} {name, centre_id, access} */
    public function updateFolder(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $f = $this->folder($v, $id, true);
        $d = $request->validate(['name' => 'required|string|max:120', 'centre_id' => 'nullable|integer']);
        $row = $this->accessRow($request, $v, (string) $f->access_mode) + ['name' => trim($d['name']), 'updated_at' => now()];
        if ($request->has('centre_id')) $row['centre_id'] = $this->centreFor($v, $d['centre_id'] ?? null, $f->centre_id);
        DB::table('hr_library_folders')->where('id', $id)->update($row);
        $this->note($v, 'hr.library.folder_updated', 'hr_library_folder', $id, ['access' => $row['access_mode']]);

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/folders/{id}/move {parent_id|null} — never into itself or a folder inside it. */
    public function moveFolder(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $f = $this->folder($v, $id, true);
        $d = $request->validate(['parent_id' => 'nullable|integer']);
        $to = ! empty($d['parent_id']) ? $this->folder($v, (int) $d['parent_id']) : null;
        abort_if(! $to && $f->parent_id === null, 422, 'It is already at the top.');
        if ($to) {
            $folders = HrLibrary::folders($v['aid']);
            for ($c = $to, $g = 0; $c && $g < 40; $g++) {
                abort_if((int) $c->id === $id, 422, 'A folder cannot go inside itself.');
                $c = $c->parent_id ? ($folders[(int) $c->parent_id] ?? null) : null;
            }
        }
        DB::table('hr_library_folders')->where('id', $id)->update(['parent_id' => $to ? (int) $to->id : null, 'updated_at' => now()]);
        $this->note($v, 'hr.library.folder_moved', 'hr_library_folder', $id, ['from' => $f->parent_id, 'to' => $to->id ?? null]);

        return response()->json(['ok' => true]);
    }

    /** POST /hr/library/folders/{id}/delete — only an empty folder (no folders and no documents, archived ones included). */
    public function deleteFolder(Request $request, int $id): JsonResponse
    {
        $v = $this->v($request);
        $this->folder($v, $id, true);
        abort_if(DB::table('hr_library_folders')->where('parent_id', $id)->whereNull('deleted_at')->exists(), 422, 'Move or delete the folders inside it first.');
        $n = DB::table('hr_library_docs')->where('folder_id', $id)->count();
        abort_if($n > 0, 422, 'This folder still holds ' . $n . ' document' . ($n === 1 ? '' : 's') . ' (archived ones included). Move them first.');
        DB::table('hr_library_folders')->where('id', $id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->note($v, 'hr.library.folder_deleted', 'hr_library_folder', $id, []);

        return response()->json(['ok' => true]);
    }
}
