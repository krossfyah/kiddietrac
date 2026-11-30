<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * KIDDIETRAC HR: THE COMPANY DOCUMENT LIBRARY (2026-11-29, Anthony: "documents and letters section should be a full
 * controlled file repository for company documents"). HR > Documents & letters > Company documents; staff read it in
 * My HR. Part of the HR add-on (routes under hr/). Server: App\Http\Controllers\Api\HrLibraryController.
 *
 * FOLDERS + DOCUMENTS. Folders nest (parent_id). A document has a title, description, category, tags, an owner (one of
 * the agency's staff, never an outsider), a next review date, and every version ever uploaded (hr_library_versions,
 * never deleted; "restore" makes a NEW version pointing at the old file). Files: HrDocs::put (ProtectedMedia
 * hr-documents/<agency>/, FileRefs knows the agency from the path); a signed link only reaches someone allowed to open it.
 *
 * LIFECYCLE (per version): draft -> submitted -> published (approved) | returned (with a reason) ; the version a newer
 * one replaces becomes superseded. The document's status is its latest version's; archived_at takes it off everyone's
 * list (managers can still find and restore it). Staff only ever see the PUBLISHED version; drafts reach managers only.
 * The approval is stamped (who, when, IP, approximate place: SignatureStamp::capture) and audited.
 *
 * WHO MANAGES (create, edit, upload, submit, approve, send, archive): agency admins everything in the agency; a centre
 * director what belongs to one of their own centres (centre_id in CentreScope). Agency-wide items (centre_id NULL) are
 * the admins'. Approvers = the same people, so directors approve documents of their centres. Approving your own upload
 * is allowed (a small agency may have one admin) and the stamp says who did both.
 *
 * WHO SEES (access): all | managers | custom (roles AND/OR centres, or named people) | inherit (the folder above,
 * up to the root; a root folder that inherits = managers only). Custom: a person matches when they hold one of the
 * roles (if any are chosen) AND are placed at one of the centres (if any are chosen), or are named. Always inside the
 * ACTIVE agency's staff (HrLeave::staffIds: no super admin, integration or reseller account, nobody who has left).
 * Managers also see what they manage. Staff see a folder only when a document they may read is inside it.
 *
 * READ & ACKNOWLEDGE: a manager sends a published document to people (role / centre / named); each gets a bell (always
 * on: like their own training) and a "To read" item in My HR + the HR to-do. Opening it records read_at; ticking
 * "I have read and understood" records acknowledged_at + stamp. A new version can require everyone asked before to
 * acknowledge again; otherwise the ones still outstanding simply move to the new version.
 *
 * REVIEWS (hr:library-reviews, daily 07:50 Toronto): the owner (or, if they left, the centre's managers) gets a bell +
 * email 14 days before the review date, on the day, and once a week while it is overdue. StaffNotifyPrefs topic
 * staff_documents (bell type hr_document). Test agencies send nothing.
 */
final class HrLibrary
{
    public const ROLES = ['agency_admin' => 'Agency admins', 'centre_director' => 'Centre directors', 'educator' => 'Educators', 'home_visitor' => 'Home visitors'];

    public const MODES = ['inherit', 'all', 'managers', 'custom'];

    public const STATUSES = ['draft' => 'Draft', 'submitted' => 'Waiting for approval', 'returned' => 'Returned', 'published' => 'Published', 'archived' => 'Archived'];

    public const CATEGORIES = ['Policy', 'Procedure', 'Handbook', 'Form', 'Template', 'Training', 'Health and safety', 'Other'];

    /** Bell types: TEAM = approvals, returns, reviews (topic staff_documents); READ = "please read" (always on). */
    public const TYPE_TEAM = 'hr_document';

    public const TYPE_READ = 'hr_document_read';

    public const TOPIC = 'staff_documents';

    public const SOON_DAYS = 14;

    public const REMIND_GAP_HOURS = 12;

    // ── who is looking ────────────────────────────────────────────────────────────────

    /** @param ?int[] $scope CentreScope::ids for a director (null = agency-wide) */
    public static function viewer(int $aid, int $uid, bool $admin, bool $manager, ?array $scope): array
    {
        $staff = HrLeave::staffIds($aid);
        $f = self::facts($aid, [$uid])[$uid] ?? ['roles' => [], 'centres' => []];

        return ['aid' => $aid, 'uid' => $uid, 'admin' => $admin, 'manager' => $manager || $admin,
            'scope' => $admin ? null : array_values(array_map('intval', (array) ($scope ?? []))),
            'staff' => in_array($uid, $staff, true), 'staff_ids' => $staff, 'staff_set' => array_flip($staff),
            // The people this viewer may name (owner, access, read & acknowledge) and see listed: admins the agency's staff,
            // a director the staff of their own centres (centre scope: never another centre's staff list).
            'pool' => $admin ? $staff : (($manager && $scope) ? HrLeave::staffIds($aid, array_values(array_map('intval', $scope))) : []),
            'facts' => [$uid => $f]];
    }

    /** Each person's staff roles and centres in this agency (open centres only). @return array<int,array{roles:string[],centres:int[]}> */
    public static function facts(int $aid, array $uids): array
    {
        $uids = array_values(array_unique(array_map('intval', $uids)));
        if (! $uids) return [];
        $open = Live::centreIds($aid);
        $rows = DB::table('role_assignments')->where('active', 1)->whereIn('user_id', $uids)->whereIn('role', HrLeave::STAFF_ROLES)
            ->where(fn ($w) => $w->where(fn ($a) => $a->where('agency_id', $aid)->whereNull('centre_id'))->orWhereIn('centre_id', $open ?: [0]))
            ->get(['user_id', 'role', 'centre_id']);
        $tmp = [];
        foreach ($uids as $u) $tmp[$u] = ['roles' => [], 'centres' => []];
        foreach ($rows as $r) {
            $tmp[(int) $r->user_id]['roles'][(string) $r->role] = true;
            if ($r->centre_id) $tmp[(int) $r->user_id]['centres'][(int) $r->centre_id] = true;
        }
        $out = [];
        foreach ($tmp as $u => $f) $out[$u] = ['roles' => array_keys($f['roles']), 'centres' => array_keys($f['centres'])];

        return $out;
    }

    /** May this viewer manage (and approve) an item owned by this centre? */
    public static function canManage(array $v, $centreId): bool
    {
        if ($v['admin']) return true;

        return $v['manager'] && $centreId !== null && in_array((int) $centreId, (array) $v['scope'], true);
    }

    // ── access ────────────────────────────────────────────────────────────────────────

    /** @return array{mode:string,roles:string[],centres:int[],people:int[]} */
    public static function spec(object $row): array
    {
        $ints = fn ($v) => array_values(array_unique(array_filter(array_map('intval', (array) (json_decode((string) $v, true) ?: [])))));
        $roles = array_values(array_intersect(array_keys(self::ROLES), array_map('strval', (array) (json_decode((string) $row->access_roles, true) ?: []))));
        $mode = in_array((string) $row->access_mode, self::MODES, true) ? (string) $row->access_mode : 'inherit';

        return ['mode' => $mode, 'roles' => $roles, 'centres' => $ints($row->access_centres), 'people' => $ints($row->access_people)];
    }

    /** The access that applies: the item's own, else the nearest folder's above it, else managers only. Adds 'from' (folder id, null = its own / default). */
    public static function effective(object $item, bool $isDoc, array $folders): array
    {
        $spec = self::spec($item);
        $from = null;
        $next = $isDoc ? (int) $item->folder_id : (int) ($item->parent_id ?? 0);
        $guard = 0;
        while ($spec['mode'] === 'inherit') {
            $f = $next ? ($folders[$next] ?? null) : null;
            if (! $f || ++$guard > 40) return ['mode' => 'managers', 'roles' => [], 'centres' => [], 'people' => [], 'from' => $from];
            $spec = self::spec($f);
            $from = (int) $f->id;
            $next = (int) ($f->parent_id ?? 0);
        }

        return $spec + ['from' => $from];
    }

    /** Does this access admit this person as STAFF (managers see what they manage separately)? */
    public static function admits(array $spec, int $uid, array $facts, array $staffSet): bool
    {
        if (! isset($staffSet[$uid])) return false;
        if ($spec['mode'] === 'all') return true;
        if ($spec['mode'] !== 'custom') return false;
        if (in_array($uid, $spec['people'], true)) return true;
        if (! $spec['roles'] && ! $spec['centres']) return false;
        $f = $facts[$uid] ?? ['roles' => [], 'centres' => []];

        return (! $spec['roles'] || array_intersect($spec['roles'], $f['roles'])) && (! $spec['centres'] || array_intersect($spec['centres'], $f['centres']));
    }

    /** Can this OTHER person (not the caller) open the published document: admitted by access, or one of its managers? */
    public static function personCanSee(int $uid, object $d, array $folders, array $facts, array $staffSet): bool
    {
        if (! isset($staffSet[$uid])) return false;
        $f = $facts[$uid] ?? ['roles' => [], 'centres' => []];
        if (in_array('agency_admin', $f['roles'], true)) return true;
        if ($d->centre_id && in_array('centre_director', $f['roles'], true) && in_array((int) $d->centre_id, $f['centres'], true)) return true;

        return self::admits(self::effective($d, true, $folders), $uid, $facts, $staffSet);
    }

    /** May the viewer see this document (managers: every state of what they manage; staff: published + access)? */
    public static function canSee(array $v, object $d, array $folders): bool
    {
        if ((int) $d->agency_id !== (int) $v['aid'] || ! isset($folders[(int) $d->folder_id])) return false;
        if (self::canManage($v, $d->centre_id)) return true;
        if ($d->archived_at || ! $d->published_version_id) return false;

        return self::admits(self::effective($d, true, $folders), (int) $v['uid'], $v['facts'], $v['staff_set']);
    }

    /** A plain-words label for an access spec. */
    public static function label(array $spec, array $folders, array $centreNames = []): string
    {
        $own = match ($spec['mode']) {
            'all' => 'Everyone on staff',
            'managers' => 'Managers only',
            'custom' => self::customLabel($spec, $centreNames),
            default => 'Managers only',
        };
        if (($spec['from'] ?? null) && isset($folders[$spec['from']])) $own .= ' (from ' . $folders[$spec['from']]->name . ')';

        return $own;
    }

    private static function customLabel(array $s, array $centreNames): string
    {
        $parts = [];
        $who = $s['roles'] ? implode(', ', array_map(fn ($r) => self::ROLES[$r], $s['roles'])) : '';
        $where = $s['centres'] ? implode(', ', array_map(fn ($c) => $centreNames[$c] ?? 'a centre', $s['centres'])) : '';
        if ($who !== '' && $where !== '') $parts[] = $who . ' at ' . $where;
        elseif ($who !== '') $parts[] = $who;
        elseif ($where !== '') $parts[] = 'Everyone at ' . $where;
        if ($s['people']) $parts[] = count($s['people']) . ' named ' . (count($s['people']) === 1 ? 'person' : 'people');

        return $parts ? implode(' + ', $parts) : 'Managers only';
    }

    // ── reading ───────────────────────────────────────────────────────────────────────

    /** The agency's live folders. @return array<int,object> */
    public static function folders(int $aid): array
    {
        return DB::table('hr_library_folders')->where('agency_id', $aid)->whereNull('deleted_at')->orderBy('name')->get()->keyBy('id')->all();
    }

    /** Folders the viewer sees: admins all; else the ones they manage or are admitted to, and every folder above a document or folder they see. */
    public static function visibleFolders(array $v, array $folders, iterable $visibleDocs, bool $asStaff = false): array
    {
        if ($v['admin'] && ! $asStaff) return array_keys($folders);
        $keep = [];
        $up = function (int $id) use (&$keep, $folders) {
            $g = 0;
            while ($id && isset($folders[$id]) && ! isset($keep[$id]) && ++$g < 40) {
                $keep[$id] = true;
                $id = (int) ($folders[$id]->parent_id ?? 0);
            }
        };
        foreach ($visibleDocs as $d) $up((int) $d->folder_id);
        if (! $asStaff) {
            foreach ($folders as $f) {
                if (self::canManage($v, $f->centre_id) || self::admits(self::effective($f, false, $folders), (int) $v['uid'], $v['facts'], $v['staff_set'])) $up((int) $f->id);
            }
        }

        return array_map('intval', array_keys($keep));
    }

    public static function reviewState(?string $on, string $today): ?string
    {
        if (! $on) return null;
        $on = substr($on, 0, 10);
        if ($on < $today) return 'overdue';

        return $on <= Carbon::parse($today)->addDays(self::SOON_DAYS)->toDateString() ? 'soon' : 'ok';
    }

    public static function previewable(?string $mime): bool
    {
        return (bool) preg_match('#^(image/(png|jpe?g|webp|gif)|application/pdf)$#i', (string) $mime);
    }

    public static function ref(int $aid, $no): ?string
    {
        return $no ? RefCode::format($aid, 'D', (int) $no) : null;
    }

    /** The next document number for this agency (RefCode counter type D) - atomic, never reused. */
    public static function nextNo(int $aid): int
    {
        DB::statement('INSERT IGNORE INTO agency_ref_counters (agency_id, type, last_no) VALUES (?, ?, 0)', [$aid, 'D']);
        DB::update('UPDATE agency_ref_counters SET last_no = LAST_INSERT_ID(last_no + 1) WHERE agency_id = ? AND type = ?', [$aid, 'D']);
        $n = (int) DB::selectOne('SELECT LAST_INSERT_ID() AS n')->n;
        // A demo rebuild resets the counter: never hand out a number already on a document.
        $max = (int) DB::table('hr_library_docs')->where('agency_id', $aid)->max('doc_no');
        if ($n <= $max) {
            DB::update('UPDATE agency_ref_counters SET last_no = ? WHERE agency_id = ? AND type = ?', [$max + 1, $aid, 'D']);
            $n = $max + 1;
        }

        return $n;
    }

    public static function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return DB::table('users')->whereIn('id', $ids ?: [0])->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''))])->all();
    }

    public static function centreNames(int $aid): array
    {
        return DB::table('centres')->where('agency_id', $aid)->whereIn('id', Live::centreIds($aid) ?: [0])->orderBy('name')->pluck('name', 'id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
    }

    /** The list shape of documents for this viewer (never a path or a URL). */
    public static function shapeMany(array $v, iterable $docs, array $folders): array
    {
        $docs = collect($docs)->values();
        if ($docs->isEmpty()) return [];
        $aid = (int) $v['aid'];
        $vids = $docs->flatMap(fn ($d) => [(int) $d->published_version_id, (int) $d->latest_version_id])->filter()->unique()->values()->all();
        $vers = DB::table('hr_library_versions')->whereIn('id', $vids ?: [0])->get()->keyBy('id');
        $names = self::names($docs->pluck('owner_user_id')->all());
        $centres = self::centreNames($aid);
        $today = AgencyTime::today($aid);
        $mine = DB::table('hr_library_acks')->where('agency_id', $aid)->where('user_id', (int) $v['uid'])->whereIn('document_id', $docs->pluck('id')->all())
            ->orderByDesc('id')->get()->groupBy('document_id');
        $pubIds = $docs->pluck('published_version_id')->filter()->values()->all();
        $counts = $v['manager'] ? DB::table('hr_library_acks')->whereIn('version_id', $pubIds ?: [0])->whereIn('user_id', $v['staff_ids'] ?: [0])
            ->selectRaw('version_id, COUNT(*) asked, SUM(acknowledged_at IS NOT NULL) done')->groupBy('version_id')->get()->keyBy('version_id') : collect();

        return $docs->map(function ($d) use ($v, $folders, $vers, $names, $centres, $today, $mine, $counts, $aid) {
            $manage = self::canManage($v, $d->centre_id);
            $live = $d->published_version_id ? ($vers[(int) $d->published_version_id] ?? null) : null;
            $latest = $d->latest_version_id ? ($vers[(int) $d->latest_version_id] ?? null) : null;
            $ver = fn ($x) => $x ? ['id' => (int) $x->id, 'no' => (int) $x->version_no, 'status' => $x->status, 'file_name' => $x->file_name, 'file_size' => (int) $x->file_size,
                'mime' => $x->file_mime, 'previewable' => self::previewable($x->file_mime), 'published_at' => $x->published_at, 'created_at' => $x->created_at] : null;
            $ack = ($mine[$d->id] ?? collect())->first();
            $tags = array_values(array_filter(array_map('trim', explode(',', (string) $d->tags))));
            $row = ['id' => (int) $d->id, 'ref' => self::ref($aid, $d->doc_no), 'folder_id' => (int) $d->folder_id, 'title' => $d->title, 'description' => $d->description,
                'category' => $d->category, 'tags' => $tags, 'owner' => $d->owner_user_id ? ['id' => (int) $d->owner_user_id, 'name' => $names[(int) $d->owner_user_id] ?? ''] : null,
                'review_on' => $d->review_on, 'review_state' => $d->published_version_id && ! $d->archived_at ? self::reviewState($d->review_on, $today) : null,
                'last_reviewed_at' => $d->last_reviewed_at, 'archived' => (bool) $d->archived_at, 'live' => $ver($live),
                'mine' => $ack ? ['asked' => true, 'version_id' => (int) $ack->version_id, 'due_on' => $ack->due_on, 'read_at' => $ack->read_at, 'acknowledged_at' => $ack->acknowledged_at,
                    'current' => (int) $ack->version_id === (int) $d->published_version_id] : null,
                'is_owner' => (int) $d->owner_user_id === (int) $v['uid'], 'updated_at' => $d->updated_at,
                'can' => ['manage' => $manage, 'approve' => $manage, 'review' => $manage || (int) $d->owner_user_id === (int) $v['uid']]];
            if ($manage) {
                $own = self::spec($d);
                $eff = self::effective($d, true, $folders);
                $c = $d->published_version_id ? ($counts[(int) $d->published_version_id] ?? null) : null;
                $row += ['status' => $d->archived_at ? 'archived' : $d->status, 'latest' => $ver($latest), 'centre_id' => $d->centre_id ? (int) $d->centre_id : null,
                    'centre' => $d->centre_id ? ($centres[(int) $d->centre_id] ?? null) : null, 'review_every_months' => $d->review_every_months ? (int) $d->review_every_months : null,
                    'access' => ['mode' => $own['mode'], 'roles' => $own['roles'], 'centres' => $own['centres'], 'people' => $own['people']],
                    'access_label' => self::label($eff, $folders, $centres), 'ack' => ['asked' => (int) ($c->asked ?? 0), 'done' => (int) ($c->done ?? 0)]];
            }

            return $row;
        })->all();
    }

    public static function versionShape(int $aid, object $x, array $names, ?int $liveId, array $byId = []): array
    {
        $stamp = $x->approved_at && ($x->approved_ip !== null || $x->approved_location !== null) ? SignatureStamp::lines($x->approved_at, $x->approved_ip, $x->approved_location, $aid) : [];

        return ['id' => (int) $x->id, 'no' => (int) $x->version_no, 'status' => $x->status, 'live' => $liveId === (int) $x->id,
            'file_name' => $x->file_name, 'file_size' => (int) $x->file_size, 'mime' => $x->file_mime, 'previewable' => self::previewable($x->file_mime),
            'change_note' => $x->change_note, 'restored_from_no' => $x->restored_from_id && isset($byId[(int) $x->restored_from_id]) ? (int) $byId[(int) $x->restored_from_id]->version_no : null,
            'uploaded_by' => $names[(int) $x->uploaded_by_id] ?? null, 'created_at' => $x->created_at,
            'submitted_at' => $x->submitted_at, 'submitted_by' => $x->submitted_by_id ? ($names[(int) $x->submitted_by_id] ?? null) : null,
            'returned_at' => $x->returned_at, 'returned_by' => $x->returned_by_id ? ($names[(int) $x->returned_by_id] ?? null) : null, 'return_reason' => $x->return_reason,
            'approved_at' => $x->approved_at, 'approved_by' => $x->approved_by_id ? ($names[(int) $x->approved_by_id] ?? null) : null,
            'approval_stamp' => $stamp ? ['ip' => $stamp['ip'], 'location' => $stamp['location']] : null,
            'published_at' => $x->published_at, 'reack_required' => (bool) $x->reack_required];
    }

    // ── notices ───────────────────────────────────────────────────────────────────────

    /** Approvers of a document: its agency's admins and the directors of its centre (CentreScope::managers: never an outsider or a leaver). @return int[] */
    public static function approvers(int $aid, object $d): array
    {
        $staff = HrLeave::staffIds($aid);

        return array_values(array_intersect(CentreScope::managers($aid, $d->centre_id ? [(int) $d->centre_id] : [])->pluck('u.id')->map(fn ($v) => (int) $v)->unique()->values()->all(), $staff));
    }

    /**
     * Bell (+ email when $mail) to the agency's own staff among $uids. TEAM notices follow the person's staff_documents
     * switches (Notify::write for the bell, wants() for the email); READ notices always reach them. Test agencies: the
     * bell row is written (it never pushes) and no email leaves (TestAgency::blocks + the mail gate).
     *
     * @param array{subject:string,heading:string,lines:string[],where:string}|null $mail lines are HTML (escape first)
     * @return array{0:int,1:int} bells, emails
     */
    public static function notify(int $aid, array $uids, string $type, string $title, string $body, string $hash, int $docId, ?array $mail = null): array
    {
        $uids = array_values(array_intersect(array_unique(array_map('intval', $uids)), HrLeave::staffIds($aid)));
        if (! $uids) return [0, 0];
        $people = DB::table('users')->whereIn('id', $uids)->get(['id', 'first_name', 'email'])->keyBy('id');
        $agency = (string) DB::table('agencies')->where('id', $aid)->value('name');
        $bells = 0;
        $mails = 0;
        foreach ($uids as $uid) {
            Notify::write(['agency_id' => $aid, 'user_id' => $uid, 'type' => $type, 'title' => mb_substr($title, 0, 180), 'body' => mb_substr($body, 0, 500),
                'data' => json_encode(['hash' => $hash, 'hr_library_doc_id' => $docId]), 'created_at' => now()]);
            $bells++;
            if (! $mail) continue;
            $u = $people[$uid] ?? null;
            if (! $u || ! filter_var((string) $u->email, FILTER_VALIDATE_EMAIL) || TestAgency::blocks($aid, $uid)) continue;
            if ($type === self::TYPE_TEAM && ! StaffNotifyPrefs::wants($uid, self::TOPIC, 'email', $aid)) continue;
            $mails += self::mail($aid, $agency, $u, $mail);
        }

        return [$bells, $mails];
    }

    private static function mail(int $aid, string $agency, object $u, array $m): int
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $body = '<p style="margin:0 0 12px;font-size:15px;">Hi ' . $e($u->first_name ?: 'there') . ',</p>';
        foreach ($m['lines'] as $l) $body .= '<p style="margin:0 0 12px;font-size:15px;">' . $l . '</p>';
        $body .= '<p style="margin:0;font-size:14px;">Open KiddieTrac &rarr; ' . $e($m['where']) . ' to see it. The document itself is never attached to an email.</p>';
        $html = \App\Services\EmailTemplate::wrap($aid, $body, ['eyebrow' => 'COMPANY DOCUMENTS', 'title' => $m['heading'], 'subtitle' => $agency]);
        try {
            \App\Services\AgencyMailer::forAgency($aid)->html($html, fn ($msg) => $msg->to((string) $u->email)->subject($m['subject']));

            return 1;
        } catch (\Throwable $ex) {
            report($ex);

            return 0;
        }
    }

    // ── reviews (hr:library-reviews) ──────────────────────────────────────────────────

    /** Today's review reminders for one agency: [{doc, step, days, to_ids}]. 14 days before, on the day, weekly while overdue. */
    public static function reviewPlan(int $aid): array
    {
        $today = AgencyTime::todayDate($aid)->startOfDay();
        $docs = DB::table('hr_library_docs')->where('agency_id', $aid)->whereNull('archived_at')->whereNotNull('published_version_id')->whereNotNull('review_on')->get();
        if ($docs->isEmpty()) return [];
        $sent = DB::table('hr_library_alerts')->whereIn('document_id', $docs->pluck('id')->all())->get(['document_id', 'step_key'])
            ->map(fn ($r) => $r->document_id . '|' . $r->step_key)->flip()->all();
        $staff = array_flip(HrLeave::staffIds($aid));
        $out = [];
        foreach ($docs as $d) {
            $on = substr((string) $d->review_on, 0, 10);
            $days = (int) $today->diffInDays(Carbon::parse($on)->startOfDay(), false);
            if ($days > self::SOON_DAYS) continue;
            $step = $days > 0 ? 'soon:' . $on : ($days === 0 ? 'due:' . $on : 'over' . intdiv(-$days - 1, 7) . ':' . $on);
            if (isset($sent[$d->id . '|' . $step])) continue;
            $owner = (int) $d->owner_user_id;
            $to = $owner && isset($staff[$owner]) ? [$owner] : self::approvers($aid, $d);
            if ($to) $out[] = ['doc' => $d, 'step' => $step, 'days' => $days, 'to_ids' => $to, 'owner' => $owner && isset($staff[$owner])];
        }

        return $out;
    }

    /** Send (or, $dry, only count) one agency's review reminders. Returns [bells, emails]. */
    public static function remindReviews(int $aid, bool $dry = false): array
    {
        $items = self::reviewPlan($aid);
        if (! $items) return [0, 0];
        $bells = 0;
        $mails = 0;
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        foreach ($items as $it) {
            $d = $it['doc'];
            $date = Carbon::parse((string) $d->review_on)->format('l, F j, Y');
            $when = $it['days'] > 0 ? 'is due for review in ' . $it['days'] . ' day' . ($it['days'] === 1 ? '' : 's') : ($it['days'] === 0 ? 'is due for review today' : 'is overdue for review');
            $title = "\u{1F4C2} " . $d->title . ' ' . $when;
            if ($dry) { $bells += count($it['to_ids']); continue; }
            $manage = ! $it['owner'] || count(array_intersect($it['to_ids'], self::approvers($aid, $d))) > 0;
            [$b, $m] = self::notify($aid, $it['to_ids'], self::TYPE_TEAM, $title, ($it['owner'] ? 'You own this document. ' : 'Its owner has left: please choose a new owner. ') . 'Review date: ' . $date . '.',
                $manage ? 'hr-documents' : 'my-hr?go=library', (int) $d->id,
                ['subject' => $d->title . ' ' . $when, 'heading' => $it['days'] < 0 ? 'A document review is overdue' : 'A document review is coming up',
                 'lines' => ['The company document <b>' . $e($d->title) . '</b> ' . $e($when) . ' (review date <b>' . $e($date) . '</b>).',
                     'Check it is still right, upload a new version if anything changed, then mark it reviewed with the next review date.'],
                 'where' => $manage ? 'HR > Documents & letters' : 'My HR > Company documents']);
            $bells += $b;
            $mails += $m;
            DB::table('hr_library_alerts')->insertOrIgnore(['document_id' => (int) $d->id, 'step_key' => $it['step'], 'sent_at' => now()]);
        }

        return [$bells, $mails];
    }

    // ── the earlier company documents move in ─────────────────────────────────────────

    /**
     * Each live company folder (hr_doc_folders) becomes a root folder with the same audience (everyone -> all staff,
     * chosen people -> named people, admins -> managers only); each of its documents becomes version 1, published
     * (no approval stamp: it was published before approvals existed), owned by whoever uploaded it if they are still
     * on staff, review date = its follow-up or expiry date. A "read and accept" document asks its whole audience again
     * here, carrying over who already opened / accepted it. The old rows are archived, never deleted. Idempotent.
     *
     * @return array<int,array{folders:int,documents:int,acks:int}> per agency
     */
    public static function migrateLegacy(?int $onlyAgency = null): array
    {
        if (! Schema::hasTable('hr_doc_folders') || ! Schema::hasTable('hr_library_docs')) return [];
        $out = [];
        $legacy = DB::table('hr_doc_folders')->whereNull('archived_at')->when($onlyAgency, fn ($q) => $q->where('agency_id', $onlyAgency))->orderBy('id')->get();
        foreach ($legacy as $f) {
            $aid = (int) $f->agency_id;
            $out[$aid] ??= ['folders' => 0, 'documents' => 0, 'acks' => 0];
            $staff = HrLeave::staffIds($aid);
            $lf = (int) DB::table('hr_library_folders')->where('legacy_folder_id', $f->id)->value('id');
            if (! $lf) {
                $people = array_values(array_intersect(array_map('intval', (array) (json_decode((string) $f->people_ids, true) ?: [])), $staff));
                $mode = $f->visibility === 'everyone' ? 'all' : ($f->visibility === 'people' && $people ? 'custom' : 'managers');
                $lf = (int) DB::table('hr_library_folders')->insertGetId(['agency_id' => $aid, 'parent_id' => null, 'centre_id' => null, 'name' => mb_substr((string) $f->name, 0, 120),
                    'access_mode' => $mode, 'access_people' => $mode === 'custom' ? json_encode($people) : null, 'legacy_folder_id' => (int) $f->id,
                    'created_by_id' => $f->created_by_id, 'created_at' => $f->created_at ?? now(), 'updated_at' => now()]);
                $out[$aid]['folders']++;
            }
            $docs = DB::table('hr_documents')->where('agency_id', $aid)->where('folder_id', $f->id)->whereNull('user_id')->whereNull('archived_at')->orderBy('id')->get();
            foreach ($docs as $d) {
                if (DB::table('hr_library_docs')->where('legacy_document_id', $d->id)->exists()) continue;
                DB::transaction(function () use ($aid, $f, $d, $lf, $staff, &$out) {
                    $by = $d->uploaded_by_id ? (int) $d->uploaded_by_id : null;
                    $docId = (int) DB::table('hr_library_docs')->insertGetId(['agency_id' => $aid, 'doc_no' => self::nextNo($aid), 'folder_id' => $lf, 'centre_id' => null,
                        'title' => $d->title, 'description' => null, 'category' => HrDocs::TYPES[$d->doc_type] ?? null, 'tags' => null,
                        'owner_user_id' => $by && in_array($by, $staff, true) ? $by : null, 'review_on' => $d->follow_up_on ?: $d->expires_on,
                        'status' => 'published', 'access_mode' => 'inherit', 'legacy_document_id' => (int) $d->id, 'created_by_id' => $by,
                        'created_at' => $d->created_at ?? now(), 'updated_at' => now()]);
                    $vid = (int) DB::table('hr_library_versions')->insertGetId(['document_id' => $docId, 'agency_id' => $aid, 'version_no' => 1,
                        'file_path' => $d->file_path, 'file_name' => $d->file_name, 'file_mime' => $d->file_mime, 'file_size' => (int) $d->file_size,
                        'change_note' => 'Moved from the earlier company documents (published before approvals were recorded).', 'status' => 'published',
                        'uploaded_by_id' => $by, 'published_at' => $d->created_at ?? now(), 'created_at' => $d->created_at ?? now(), 'updated_at' => now()]);
                    DB::table('hr_library_docs')->where('id', $docId)->update(['published_version_id' => $vid, 'latest_version_id' => $vid]);
                    if ($d->requires_accept) {
                        $rc = DB::table('hr_document_receipts')->where('document_id', $d->id)->get()->keyBy('user_id');
                        foreach (HrDocs::audience($aid, $f) as $uid) {
                            $r = $rc[$uid] ?? null;
                            DB::table('hr_library_acks')->insertOrIgnore(['agency_id' => $aid, 'document_id' => $docId, 'version_id' => $vid, 'user_id' => (int) $uid,
                                'requested_by_id' => $by, 'requested_at' => $d->created_at ?? now(), 'read_at' => $r->read_at ?? null, 'acknowledged_at' => $r->accepted_at ?? null]);
                            $out[$aid]['acks']++;
                        }
                    }
                    DB::table('hr_documents')->where('id', $d->id)->update(['archived_at' => now(), 'updated_at' => now()]);
                    try {
                        Audit::write(['user_id' => null, 'agency_id' => $aid, 'action' => 'hr.library.migrated', 'entity_type' => 'hr_library_doc', 'entity_id' => $docId,
                            'payload' => json_encode(['from_hr_document' => (int) $d->id])]);
                    } catch (\Throwable $e) {
                    }
                    $out[$aid]['documents']++;
                });
            }
            if (! DB::table('hr_documents')->where('folder_id', $f->id)->whereNull('user_id')->whereNull('archived_at')->exists()) {
                DB::table('hr_doc_folders')->where('id', $f->id)->update(['archived_at' => now(), 'updated_at' => now()]);
            }
        }

        return $out;
    }
}
