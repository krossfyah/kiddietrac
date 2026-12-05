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
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * LICENSING NOTICES WITH PROOF OF DELIVERY (2026-12-04).
 *
 * When the Statutory Director or licensing staff send the agency a report, a variation / condition / provision on the
 * licence, an order to remedy, a probationary licence, a cancellation or an administrative penalty, the agency records
 * it here and sends it on: to the affected educators (Alberta: within 2 days, FDH Standard 6D) and to the parents
 * (within 3 days, Standard 7D), with a copy of the report. Parents must get it by email or text when a portal is used,
 * so the parents' send always includes email. The sends are ordinary announcements (bell, push, email; ref_type
 * 'licensing_notice_educators' / '_parents'), so they also show in Announcements with their read receipts. Proof of delivery - who it reached,
 * when, whether the email went and was opened, whether they read it in the app - prints as a PDF or a spreadsheet.
 *
 * ALBERTA ONLY (Anthony, 2026-12-04): only agencies whose jurisdiction profile has 'licensing_notices' (CA-AB) reach
 * it - every route answers 404 elsewhere, and the menu item shows only where the list answers (app-v2-shell.js gate:
 * reader and guard move together). A platform admin follows the agency they are in. The 2- and 3-day deadlines come
 * from that profile. Agency admins and centre directors (route group), custom roles by
 * 'licensing.notices'. A director records and sends for their own centres only; agency-wide notices are the admins'
 * (directors can read them). Nothing is deleted: these are licensing records.
 *
 *   GET  /director/licensing-notices                 list + counts + pickers
 *   POST /director/licensing-notices                 record one (multipart: pdf), optionally send now
 *   GET  /director/licensing-notices/{id}            one, with who it reached
 *   POST /director/licensing-notices/{id}/send       {audience: educators|parents} send a part not sent yet
 *   POST /director/licensing-notices/{id}/delivery   {other_delivery} other ways it was given (posted, paper, mail)
 *   GET  /director/licensing-notices/{id}/proof      ?format=pdf|csv  proof of delivery
 *   POST /director/licensing-notices/{id}/minister-copy {at?, method, note?} the copy sent to the Minister (Nova Scotia)
 *
 * NOVA SCOTIA (2026-12-05): the CA-NS profile has 'licensing_notices' too - Regulations s.46: parents told in writing as soon
 * as practicable (no day count, so nothing is due or late), by mail or posted, with a COPY TO THE MINISTER, kept here as
 * proof ('copy_to_minister'). Its kinds of notice are the s.46(1) list (profile 'kinds'). Alberta's 2- and 3-day deadlines
 * and its kinds stay Alberta's: nothing about an Alberta notice changes.
 */
class LicensingNoticeController extends Controller
{
    use ResolvesCentreContext;

    public const KINDS = [
        'report' => 'Report from the Statutory Director',
        'variation' => 'Variation of the licence',
        'condition' => 'Condition or provision on the licence',
        'order' => 'Order to remedy',
        'probationary' => 'Probationary licence',
        'cancellation' => 'Cancellation of the licence',
        'penalty' => 'Notice of administrative penalty',
        'other' => 'Other licensing notice',
    ];

    /** [agencyId, scope (null = agency-wide), tz, rules]; refuses with no active agency. */
    private function ctx(Request $request): array
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId > 0, 422, 'Choose an agency first.');
        $rules = self::rules($agencyId);
        abort_unless(self::applies($agencyId), 404, 'Licensing notices are not set up for this province or state.');

        return [$agencyId, CentreScope::ids($request, $agencyId), AgencyTime::tz($agencyId) ?: 'America/Toronto', $rules];
    }

    /** Does this agency get the screen? Its jurisdiction profile has licensing-notice rules (Alberta). */
    public static function applies(?int $agencyId): bool
    {
        return $agencyId > 0 && ! empty(self::rules((int) $agencyId));
    }

    /** The jurisdiction's deadlines: ['educators_days' => 2, 'parents_days' => 3, ...] or [] (none set). */
    public static function rules(int $agencyId): array
    {
        return (array) (Jurisdictions::profile(Jurisdictions::codeFor($agencyId))['licensing_notices'] ?? []);
    }

    /** The kinds of notice for this agency: its profile's list (Nova Scotia s.46), else the Alberta list. */
    public static function kinds(int $agencyId): array
    {
        $k = self::rules($agencyId)['kinds'] ?? null;

        return is_array($k) && $k ? $k : self::KINDS;
    }

    private function find(Request $request, int $id): array
    {
        [$agencyId, $scope, $tz, $rules] = $this->ctx($request);
        $n = DB::table('licensing_notices')->where('id', $id)->where('agency_id', $agencyId)->first();
        // Directors read the agency-wide notices too (they concern every home); they write only their own centres'.
        abort_unless($n && CentreScope::canRead($scope, $n->centre_id, true), 404);

        return [$n, $agencyId, $scope, $tz, $rules];
    }

    public function index(Request $request): JsonResponse
    {
        // Outside Alberta the list says so quietly (the menu gate asks it on every agency switch; a 404 there would
        // surface as an error). Nothing is read; every other route is a 404.
        if (! self::applies((int) $this->resolveAgencyId($request))) {
            return response()->json(['enabled' => false, 'message' => 'Licensing notices are not set up for this province or state.']);
        }
        [$agencyId, $scope, $tz, $rules] = $this->ctx($request);
        $q = DB::table('licensing_notices')->where('agency_id', $agencyId);
        if ($scope !== null) $q->where(fn ($w) => $w->whereNull('centre_id')->orWhereIn('centre_id', $scope ?: [0]));
        $list = $q->orderByDesc('received_on')->orderByDesc('id')->limit(300)->get();

        $names = DB::table('centres')->whereIn('id', $list->pluck('centre_id')->filter()->unique())->pluck('name', 'id');
        $rows = $list->map(fn ($n) => $this->shape($n, $names, $tz, $scope))->values();

        $open = Live::centreIds($agencyId);
        if ($scope !== null) $open = array_values(array_intersect($open, $scope));
        $centres = $open ? Live::centres(DB::table('centres'))->whereIn('centres.id', $open)->orderBy('centres.name')->get(['centres.id', 'centres.name']) : collect();

        return response()->json([
            'enabled' => true,
            'notices' => $rows,
            'counts' => [
                'total' => $rows->count(),
                'not_sent' => $rows->filter(fn ($r) => in_array($r['educators']['state'], ['not_sent', 'due', 'overdue'], true)
                    || in_array($r['parents']['state'], ['not_sent', 'due', 'overdue'], true))->count(),
                'late' => $rows->filter(fn ($r) => $r['educators']['state'] === 'late' || $r['parents']['state'] === 'late')->count(),
            ],
            'kinds' => self::kinds($agencyId),
            'centres' => $centres->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->values(),
            'agency_wide' => $scope === null,
            'rules' => $rules ?: null,
            'today' => Carbon::now($tz)->toDateString(),
        ]);
    }

    /** One audience's state: off | not_sent | due (still in time) | overdue | sent | late. */
    private function part(object $n, string $who, string $tz): array
    {
        $on = (bool) $n->{'to_' . $who};
        $due = $n->{$who . '_due_on'};
        $sent = $n->{$who . '_sent_at'};
        $today = Carbon::now($tz)->toDateString();
        if (! $on) $state = 'off';
        elseif ($sent) $state = ($due && Carbon::parse($sent, 'UTC')->tz($tz)->toDateString() > $due) ? 'late' : 'sent';
        elseif ($due) $state = $today > $due ? 'overdue' : 'due';
        else $state = 'not_sent';

        return [
            'on' => $on, 'state' => $state, 'due_on' => $due,
            'sent_at' => $sent ? Carbon::parse($sent, 'UTC')->tz($tz)->toIso8601String() : null,
            'reached' => $n->{$who . '_reached'} !== null ? (int) $n->{$who . '_reached'} : null,
            'announcement_id' => $n->{$who . '_announcement_id'} ? (int) $n->{$who . '_announcement_id'} : null,
        ];
    }

    private function shape(object $n, $names, string $tz, ?array $scope): array
    {
        $e = $this->part($n, 'educators', $tz);
        $p = $this->part($n, 'parents', $tz);
        foreach ([&$e, &$p] as &$x) {
            $x['read'] = $x['announcement_id'] ? $this->readCount($x['announcement_id']) : null;
        }
        unset($x);

        $kinds = self::kinds((int) $n->agency_id) + self::KINDS;
        $out = [
            'id' => (int) $n->id,
            'ref' => 'LN-' . str_pad((string) $n->id, 4, '0', STR_PAD_LEFT),
            'kind' => $n->kind, 'kind_label' => $kinds[$n->kind] ?? $n->kind,
            'title' => $n->title, 'summary' => $n->summary,
            'received_on' => $n->received_on,
            'centre_id' => $n->centre_id ? (int) $n->centre_id : null,
            'centre_name' => $n->centre_id ? ($names[$n->centre_id] ?? 'A closed location') : null,
            'has_pdf' => ! empty($n->pdf_path), 'pdf_name' => $n->pdf_name,
            'educators' => $e, 'parents' => $p,
            'other_delivery' => $n->other_delivery,
            'can_write' => CentreScope::canWrite($scope, $n->centre_id),
            'created_at' => Carbon::parse($n->created_at, 'UTC')->tz($tz)->toIso8601String(),
        ];
        // Nova Scotia: the copy to the Minister (s.46(3)). Only where the profile asks for it, so other notices keep their shape.
        if (! empty(self::rules((int) $n->agency_id)['copy_to_minister'])) {
            $out['minister_copy'] = ['required' => true,
                'at' => ! empty($n->minister_copy_at) ? Carbon::parse($n->minister_copy_at, 'UTC')->tz($tz)->toIso8601String() : null,
                'method' => $n->minister_copy_method ?? null, 'note' => $n->minister_copy_note ?? null];
        }

        return $out;
    }

    private function readCount(int $annId): int
    {
        return count($this->recipients($annId, true));
    }

    public function store(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz, $rules] = $this->ctx($request);
        $d = $request->validate([
            'kind' => ['required', 'in:' . implode(',', array_keys(self::kinds($agencyId)))],
            'title' => ['required', 'string', 'max:160'],
            'summary' => ['nullable', 'string', 'max:4000'],
            'received_on' => ['required', 'date_format:Y-m-d'],
            'centre_id' => ['nullable', 'integer'],
            'to_educators' => ['nullable', 'boolean'],
            'to_parents' => ['nullable', 'boolean'],
            'send_now' => ['nullable', 'boolean'],
            'pdf' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
        ]);
        $today = Carbon::now($tz)->toDateString();
        if ($d['received_on'] > $today) {
            return response()->json(['message' => 'The date you received it cannot be in the future.', 'errors' => ['received_on' => ['In the future.']]], 422);
        }
        $centreId = ! empty($d['centre_id']) ? (int) $d['centre_id'] : null;
        if ($centreId !== null && ! in_array($centreId, Live::centreIds($agencyId), true)) {
            return response()->json(['message' => 'Choose one of your open locations.', 'errors' => ['centre_id' => ['Not one of yours.']]], 422);
        }
        if (! CentreScope::canWrite($scope, $centreId)) {
            return response()->json(['message' => $centreId === null ? 'Only an agency admin can record a notice about the whole agency. Choose your location.'
                : 'You can only record notices for your own locations.'], 403);
        }
        $toE = $request->has('to_educators') ? (bool) $d['to_educators'] : true;
        $toP = $request->has('to_parents') ? (bool) $d['to_parents'] : true;
        if (! $toE && ! $toP) {
            return response()->json(['message' => 'Choose who it goes to: educators, parents or both.', 'errors' => ['to_educators' => ['Nobody chosen.']]], 422);
        }

        $pdf = null;
        if ($request->hasFile('pdf')) {
            $f = $request->file('pdf');
            if (@file_get_contents($f->getRealPath(), false, null, 0, 5) !== '%PDF-') {
                return response()->json(['message' => 'That file is not a PDF. Choose a .pdf file (up to 10 MB).', 'errors' => ['pdf' => ['Not a PDF.']]], 422);
            }
            $name = preg_replace('/[\x00-\x1F"\\\\\/]+/', '_', (string) $f->getClientOriginalName()) ?: 'licensing-notice.pdf';
            if (! preg_match('/\.pdf$/i', $name)) $name .= '.pdf';
            // Kept where announcement PDFs live (private disk): the announcements reuse it, reached only by signed link.
            $path = 'announcement-pdfs/' . date('Y/m') . '/' . Str::random(40) . '.pdf';
            Storage::disk('local')->put($path, file_get_contents($f->getRealPath()));
            $pdf = ['path' => $path, 'name' => mb_substr($name, 0, 200), 'size' => (int) $f->getSize()];
        }

        $recv = Carbon::parse($d['received_on'], $tz);
        $id = DB::table('licensing_notices')->insertGetId([
            'agency_id' => $agencyId, 'centre_id' => $centreId, 'kind' => $d['kind'], 'title' => trim($d['title']),
            'summary' => isset($d['summary']) ? trim((string) $d['summary']) : null, 'received_on' => $d['received_on'],
            'pdf_path' => $pdf['path'] ?? null, 'pdf_name' => $pdf['name'] ?? null, 'pdf_size' => $pdf['size'] ?? null,
            'to_educators' => $toE, 'to_parents' => $toP,
            'educators_due_on' => ($toE && ! empty($rules['educators_days'])) ? $recv->copy()->addDays((int) $rules['educators_days'])->toDateString() : null,
            'parents_due_on' => ($toP && ! empty($rules['parents_days'])) ? $recv->copy()->addDays((int) $rules['parents_days'])->toDateString() : null,
            'created_by_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $sent = [];
        if (! $request->has('send_now') || ! empty($d['send_now'])) {
            $n = DB::table('licensing_notices')->where('id', $id)->first();
            if ($toE) $sent['educators'] = $this->sendPart($n, 'educators', $request->user(), $tz);
            $n = DB::table('licensing_notices')->where('id', $id)->first();
            if ($toP) $sent['parents'] = $this->sendPart($n, 'parents', $request->user(), $tz);
        }

        return response()->json(['notice' => $this->detail(DB::table('licensing_notices')->where('id', $id)->first(), $tz, $scope), 'sent' => $sent], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        [$n, $agencyId, $scope, $tz] = $this->find($request, $id);

        return response()->json(['notice' => $this->detail($n, $tz, $scope)]);
    }

    public function send(Request $request, int $id): JsonResponse
    {
        [$n, $agencyId, $scope, $tz] = $this->find($request, $id);
        abort_unless(CentreScope::canWrite($scope, $n->centre_id), 403, 'You can only send notices for your own locations.');
        $d = $request->validate(['audience' => ['required', 'in:educators,parents']]);
        $who = $d['audience'];
        if ($n->{$who . '_sent_at'}) {
            return response()->json(['message' => 'It has already been sent to the ' . $who . '. To reach anyone again, use Resend on the announcement.'], 422);
        }
        if (! $n->{'to_' . $who}) {
            DB::table('licensing_notices')->where('id', $id)->update(['to_' . $who => 1, 'updated_at' => now()]);
            $rules = self::rules((int) $n->agency_id);
            $days = (int) ($rules[$who . '_days'] ?? 0);
            if ($days) DB::table('licensing_notices')->where('id', $id)->update([$who . '_due_on' => Carbon::parse($n->received_on, $tz)->addDays($days)->toDateString()]);
            $n = DB::table('licensing_notices')->where('id', $id)->first();
        }
        $reached = $this->sendPart($n, $who, $request->user(), $tz);

        return response()->json(['notice' => $this->detail(DB::table('licensing_notices')->where('id', $id)->first(), $tz, $scope), 'reached' => $reached]);
    }

    public function delivery(Request $request, int $id): JsonResponse
    {
        [$n, $agencyId, $scope, $tz] = $this->find($request, $id);
        abort_unless(CentreScope::canWrite($scope, $n->centre_id), 403, 'You can only change notices for your own locations.');
        $d = $request->validate(['other_delivery' => ['nullable', 'string', 'max:2000']]);
        DB::table('licensing_notices')->where('id', $id)->update(['other_delivery' => trim((string) ($d['other_delivery'] ?? '')) ?: null, 'updated_at' => now()]);

        return response()->json(['notice' => $this->detail(DB::table('licensing_notices')->where('id', $id)->first(), $tz, $scope)]);
    }

    /** POST /{id}/minister-copy {at?, method, note?} - Nova Scotia: when and how the copy went to the Minister (s.46(3)). method 'clear' undoes it. */
    public function ministerCopy(Request $request, int $id): JsonResponse
    {
        [$n, $agencyId, $scope, $tz, $rules] = $this->find($request, $id);
        abort_unless(! empty($rules['copy_to_minister']), 404);
        abort_unless(CentreScope::canWrite($scope, $n->centre_id), 403, 'You can only change notices for your own locations.');
        $d = $request->validate(['at' => ['nullable', 'date_format:Y-m-d\TH:i'], 'method' => ['required', 'in:email,mail,online,hand,other,clear'],
            'note' => ['nullable', 'string', 'max:500']]);
        if ($d['method'] === 'clear') {
            DB::table('licensing_notices')->where('id', $id)->update(['minister_copy_at' => null, 'minister_copy_method' => null, 'minister_copy_note' => null,
                'minister_copy_by_id' => null, 'updated_at' => now()]);
        } else {
            $at = ! empty($d['at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $d['at'], $tz) : Carbon::now($tz);
            if ($at->gt(Carbon::now($tz)->addMinutes(5))) return response()->json(['message' => 'That time is in the future.', 'errors' => ['at' => ['In the future.']]], 422);
            if ($at->toDateString() < (string) $n->received_on) return response()->json(['message' => 'That is before the notice was received.', 'errors' => ['at' => ['Too early.']]], 422);
            DB::table('licensing_notices')->where('id', $id)->update(['minister_copy_at' => $at->copy()->utc(), 'minister_copy_method' => $d['method'],
                'minister_copy_note' => trim((string) ($d['note'] ?? '')) ?: null, 'minister_copy_by_id' => $request->user()->id, 'updated_at' => now()]);
        }
        \App\Support\Audit::write([
            'user_id' => $request->user()->id, 'agency_id' => $agencyId, 'action' => 'licensing_notice.minister_copy', 'entity_type' => 'licensing_notice', 'entity_id' => (int) $id,
            'payload' => json_encode(['method' => $d['method']]), 'created_at' => now(),
        ]);

        return response()->json(['notice' => $this->detail(DB::table('licensing_notices')->where('id', $id)->first(), $tz, $scope)]);
    }

    /**
     * Send one audience as an announcement through the house channels (bell + push + email; AnnouncementController
     * ::sendFamilyNotice is its public send). Parents always get email: the rule allows a portal only when the
     * parent is also told by email or text. Returns how many people it reached.
     */
    private function sendPart(object $n, string $who, $sender, string $tz): int
    {
        $agencyId = (int) $n->agency_id;
        $kind = (self::kinds($agencyId) + self::KINDS)[$n->kind] ?? 'Licensing notice';
        $where = $n->centre_id ? (string) DB::table('centres')->where('id', $n->centre_id)->value('name') : null;
        $title = mb_substr('Licensing notice: ' . $n->title, 0, 200);
        $body = '<p><strong>' . e($kind) . '</strong>' . ($where ? ' — ' . e($where) : ' — the agency as a whole') . '</p>'
            . ($n->summary ? '<p>' . nl2br(e($n->summary)) . '</p>' : '')
            . '<p>We received this from licensing on ' . e(Carbon::parse($n->received_on, $tz)->format('F j, Y')) . '.'
            . ($n->pdf_path ? ' A copy is attached.' : '') . '</p>'
            . '<p>We are required to share this with ' . ($who === 'parents' ? 'families' : 'our educators') . '. If you have any questions, reply to this message.</p>';
        $annId = DB::table('announcements')->insertGetId([
            'scope_type' => $n->centre_id ? 'centre' : 'agency', 'scope_id' => $n->centre_id ?: $agencyId, 'agency_id' => $agencyId,
            'audience' => $who, 'title' => $title, 'body' => $body,
            'pdf_path' => $n->pdf_path, 'pdf_name' => $n->pdf_name, 'pdf_size' => $n->pdf_size,
            'send_email' => 1, 'send_sms' => 0, 'send_push' => 1, 'send_voice' => 0,
            'sent_at' => now(), 'created_by_id' => $sender->id ?? null, 'created_at' => now(),
            // One per audience: announcements are unique on (scope, ref_type, ref_id).
            'ref_type' => 'licensing_notice_' . $who, 'ref_id' => (int) $n->id,
        ]);
        $reached = app(AnnouncementController::class)->sendFamilyNotice($annId, [
            'scope_type' => $n->centre_id ? 'centre' : 'agency', 'scope_id' => (int) ($n->centre_id ?: $agencyId), 'audience' => $who,
            'title' => $title, 'body' => $body, 'send_email' => true, 'send_sms' => false, 'send_push' => true, 'send_voice' => false,
            'voice_category' => null, 'image' => null,
            'pdf' => $n->pdf_path ? ['name' => $n->pdf_name ?: 'licensing-notice.pdf', 'url' => AnnouncementController::pdfUrl($annId, 60)] : null,
            'due_at' => null, 'remind_who' => null,
            'notif_title' => '📋 Licensing notice · ' . ($where ?: (string) DB::table('agencies')->where('id', $agencyId)->value('name')),
        ], $sender);
        DB::table('licensing_notices')->where('id', $n->id)->update([
            $who . '_sent_at' => now(), $who . '_announcement_id' => $annId, $who . '_reached' => $reached, 'updated_at' => now(),
        ]);
        \App\Support\Audit::write([
            'user_id' => $sender->id ?? null, 'action' => 'licensing_notice.sent', 'entity_type' => 'licensing_notice', 'entity_id' => (int) $n->id,
            'payload' => json_encode(['audience' => $who, 'announcement_id' => $annId, 'reached' => $reached]), 'created_at' => now(),
        ]);

        return $reached;
    }

    /**
     * Everyone one send reached, with proof: user id => [delivered_at, read_at, email, email_status, opened_at].
     * "Reached" is the bell rows the send wrote (what actually happened, not today's room list).
     */
    private function recipients(int $annId, bool $readOnly = false): array
    {
        $out = [];
        foreach (DB::table('notifications')->where('type', 'announcement')->whereJsonContains('data->announcement_id', $annId)
            ->orderBy('created_at')->get(['user_id', 'created_at', 'read_at']) as $r) {
            $u = (int) $r->user_id;
            if (! isset($out[$u])) $out[$u] = ['delivered_at' => $r->created_at, 'read_at' => $r->read_at];
            elseif (! $out[$u]['read_at'] && $r->read_at) $out[$u]['read_at'] = $r->read_at;
        }
        if ($out) {
            foreach (DB::table('announcement_user_state')->where('item_key', 'a:' . $annId)->whereIn('user_id', array_keys($out))
                ->whereNotNull('read_at')->get(['user_id', 'read_at']) as $s) {
                $u = (int) $s->user_id;
                if (! $out[$u]['read_at'] || $s->read_at < $out[$u]['read_at']) $out[$u]['read_at'] = $s->read_at;
            }
        }
        if ($readOnly) return array_filter($out, fn ($r) => ! empty($r['read_at']));

        return $out;
    }

    /** The notice with both sends' recipients, for the View popup and the proof. */
    private function detail(object $n, string $tz, ?array $scope): array
    {
        $names = $n->centre_id ? DB::table('centres')->where('id', $n->centre_id)->pluck('name', 'id') : collect();
        $out = $this->shape($n, $names, $tz, $scope);
        $fmt = fn ($ts) => $ts ? Carbon::parse((string) $ts, 'UTC')->tz($tz)->toIso8601String() : null;
        $by = $n->created_by_id ? DB::table('users')->where('id', $n->created_by_id)->first(['first_name', 'last_name', 'preferred_name']) : null;
        $out['recorded_by'] = $by ? trim(($by->preferred_name ?: $by->first_name) . ' ' . $by->last_name) : null;
        $out['pdf_url'] = $n->pdf_path ? ($out['educators']['announcement_id'] || $out['parents']['announcement_id']
            ? AnnouncementController::pdfUrl((int) ($out['educators']['announcement_id'] ?: $out['parents']['announcement_id']), 1) : null) : null;

        foreach (['educators', 'parents'] as $who) {
            $annId = $out[$who]['announcement_id'];
            $people = [];
            if ($annId) {
                $rec = $this->recipients($annId);
                $ids = array_keys($rec);
                $users = $ids ? DB::table('users')->whereIn('id', $ids)->get(['id', 'first_name', 'last_name', 'preferred_name', 'email'])->keyBy('id') : collect();
                $fam = $ids ? DB::table('guardians as g')->join('families as f', 'f.id', '=', 'g.family_id')->whereIn('g.user_id', $ids)
                    ->get(['g.user_id', 'f.family_name'])->groupBy('user_id') : collect();
                // Email proof: the mail log's row for this person and this subject, written by the transport.
                $subject = mb_substr('Licensing notice: ' . $n->title, 0, 200);
                $sentAt = $n->{$who . '_sent_at'};
                $mails = $users->isNotEmpty() ? DB::table('email_logs')->whereIn('to_email', $users->pluck('email')->filter()->all())
                    ->where('subject', 'like', str_replace(['%', '_'], ['\%', '\_'], $subject) . '%')
                    ->where('created_at', '>=', Carbon::parse($sentAt, 'UTC')->subMinutes(2))
                    ->orderBy('id')->get(['to_email', 'status', 'created_at', 'opened_at'])->keyBy(fn ($m) => strtolower((string) $m->to_email)) : collect();
                foreach ($rec as $uid => $r) {
                    $u = $users->get($uid);
                    $m = $u && $u->email ? $mails->get(strtolower($u->email)) : null;
                    $people[] = [
                        'name' => $u ? (trim(($u->preferred_name ?: $u->first_name) . ' ' . $u->last_name) ?: (string) $u->email) : '(account removed)',
                        'family' => $fam->has($uid) ? $fam->get($uid)->pluck('family_name')->filter()->unique()->implode(', ') : null,
                        'email' => $u->email ?? null,
                        'delivered_at' => $fmt($r['delivered_at']),
                        'read_at' => $fmt($r['read_at']),
                        // Emails go out paced on the mail queue: "Queued" for the first hour, then no log row means none.
                        'email_status' => $m ? $m->status : ($u && $u->email
                            ? (Carbon::parse($sentAt, 'UTC')->gt(now()->subHour()) ? 'pending' : 'no_record') : 'no_email'),
                        'email_at' => $m ? $fmt($m->created_at) : null,
                        'opened_at' => $m ? $fmt($m->opened_at) : null,
                    ];
                }
                usort($people, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
            }
            $out[$who]['people'] = $people;
        }

        return $out;
    }

    public const EMAIL_STATUS = ['sent' => 'Sent', 'captured' => 'Sent', 'pending' => 'Queued', 'failed' => 'Failed', 'bounced' => 'Bounced',
        'suppressed' => 'Not sent (blocked)', 'no_email' => 'No email address', 'no_record' => 'No mail record'];

    public function proof(Request $request, int $id)
    {
        [$n, $agencyId, $scope, $tz, $rules] = $this->find($request, $id);
        $d = $request->validate(['format' => ['nullable', 'in:pdf,csv']]);
        $x = $this->detail($n, $tz, $scope);
        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $fmt = fn ($iso) => $iso ? Carbon::parse($iso)->tz($tz)->format('M j, Y g:i A') : '';
        $file = 'licensing-notice-' . $x['ref'] . '-proof-of-delivery';

        if (($d['format'] ?? 'pdf') === 'csv') {
            $h = fopen('php://temp', 'w+');
            fputcsv($h, ['Notice', $x['ref'], $x['kind_label'], $x['title']]);
            fputcsv($h, ['Received from licensing', Carbon::parse($x['received_on'])->format('M j, Y'), 'Location', $x['centre_name'] ?? 'Agency-wide']);
            foreach (['educators' => 'Educators', 'parents' => 'Parents'] as $who => $label) {
                $p = $x[$who];
                fputcsv($h, [$label, $p['on'] ? ($p['sent_at'] ? 'Sent ' . $fmt($p['sent_at']) : 'Not sent') : 'Not sent to ' . strtolower($label),
                    $p['due_on'] ? 'Due by ' . Carbon::parse($p['due_on'])->format('M j, Y') : '', $p['state'] === 'late' ? 'Sent late' : '']);
            }
            if ($x['other_delivery']) fputcsv($h, ['Also given', $x['other_delivery']]);
            if (! empty($x['minister_copy'])) fputcsv($h, ['Copy to the Minister', $x['minister_copy']['at'] ? $fmt($x['minister_copy']['at']) : 'Not recorded',
                (string) ($x['minister_copy']['method'] ?? ''), (string) ($x['minister_copy']['note'] ?? '')]);
            fputcsv($h, []);
            fputcsv($h, ['Audience', 'Name', 'Family', 'Email', 'Delivered in the app', 'Read in the app', 'Email', 'Email sent', 'Email opened']);
            foreach (['educators' => 'Educator', 'parents' => 'Parent'] as $who => $label) {
                foreach ($x[$who]['people'] as $r) {
                    fputcsv($h, [$label, $r['name'], $r['family'], $r['email'], $fmt($r['delivered_at']), $fmt($r['read_at']),
                        self::EMAIL_STATUS[$r['email_status']] ?? $r['email_status'], $fmt($r['email_at']), $fmt($r['opened_at'])]);
                }
            }
            rewind($h);
            $csv = stream_get_contents($h);
            fclose($h);

            return response("\u{FEFF}" . $csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $file . '.csv"']);
        }

        $logo = $agency->brand_logo_url ?? ($agency->logo_url ?? null);
        if ($logo && ! preg_match('~^https?://~i', (string) $logo)) $logo = 'https://app.kiddietrac.com/' . ltrim((string) $logo, '/');
        $html = view('pdf.licensing-notice-proof', ['x' => $x, 'agency' => $agency, 'logo' => $logo, 'fmt' => $fmt, 'tz' => $tz,
            'rules' => $rules, 'status' => self::EMAIL_STATUS])->render();
        $dompdf = new \App\Support\KtDompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();

        return response($dompdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . $file . '.pdf"']);
    }
}
