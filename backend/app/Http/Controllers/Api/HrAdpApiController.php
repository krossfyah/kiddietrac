<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\HrAccess;
use App\Http\Controllers\Controller;
use App\Jobs\HrAdpWorkersPull;
use App\Support\AgencyTime;
use App\Support\HrAdp;
use App\Support\HrAdpApi;
use App\Support\HrAdpSend;
use App\Support\HrTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * ADP, PHASE B (2026-12-04): the direct ADP Workforce Now connection. Rules in App\Support\HrAdpApi (connection,
 * workers) and App\Support\HrAdpSend (sending hours). HR add-on, always inside the active agency (HrAccess).
 *  - Connection, workers, checking and sending: agency admins only. Secrets go in, never come back out.
 *  - Directors: whether the agency is connected, and the send results for the people at their own centres (read only).
 */
class HrAdpApiController extends Controller
{
    use HrAccess;

    private function apiAgency(Request $request): int
    {
        $aid = $this->hrAgency($request);
        abort_unless(HrAdp::ready() && HrAdpApi::ready() && HrTime::ready(), 503, 'The ADP connection is being set up. Please try again in a minute.');

        return $aid;
    }

    /** GET /hr/adp/connection */
    public function connection(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedManager($request);
        $admin = $this->hrIsAdmin($request);
        $pull = DB::table('hr_adp_worker_pulls')->where('agency_id', $aid)->first();

        return response()->json(['connection' => HrAdpApi::state($aid, $admin), 'is_admin' => $admin, 'product' => HrAdp::settings($aid)['product'],
            'workers' => $admin ? ['age_secs' => HrAdpApi::workersAge($aid), 'pull' => $pull ? ['status' => $pull->status, 'message' => $pull->message, 'finished_at' => $pull->finished_at] : null] : null,
            'busy' => ($b = HrAdpSend::busy($aid)) ? (int) $b->id : null]);
    }

    /** PUT /hr/adp/connection {environment, region, client_id?, client_secret?, reg_code, ot_code, auto_send} */
    public function save(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $d = $request->validate([
            'environment' => 'required|in:' . implode(',', array_keys(HrAdpApi::ENVIRONMENTS)),
            'region' => 'required|in:' . implode(',', array_keys(HrAdpApi::REGIONS)),
            'client_id' => 'nullable|string|max:200', 'client_secret' => 'nullable|string|max:400',
            'reg_code' => ['required', 'string', 'regex:' . HrAdpApi::CODE_RX], 'ot_code' => ['required', 'string', 'regex:' . HrAdpApi::CODE_RX],
            'auto_send' => 'boolean',
        ], ['regex' => 'Earnings codes are letters and digits only, as ADP shows them.']);
        [$before, $after] = HrAdpApi::saveSettings($aid, $d, (int) $request->user()->id);
        $this->hrNote($aid, 'hr.adp.connection', 'agency', $aid, ['before' => $before, 'after' => $after]);

        return response()->json(['ok' => true, 'connection' => HrAdpApi::state($aid)]);
    }

    /** POST /hr/adp/connection/csr {confirm_replace} — a new key (kept here) and the request file for ADP. */
    public function makeCsr(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $r = HrAdpApi::row($aid);
        if ($r && $r->certificate && ! $request->boolean('confirm_replace')) {
            return response()->json(['message' => 'A new request file makes a new key, so the certificate you have now stops working here until ADP issues one for the new request. Sending to ADP stops until then.', 'confirm' => true], 409);
        }
        try {
            HrAdpApi::makeCsr($aid, (int) $request->user()->id);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->hrNote($aid, 'hr.adp.csr', 'agency', $aid, ['replaced_certificate' => (bool) ($r->certificate ?? null)]);

        return response()->json(['ok' => true, 'connection' => HrAdpApi::state($aid)]);
    }

    /** GET /hr/adp/connection/csr — the request file (public; the key never leaves). */
    public function csr(Request $request): Response
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $r = HrAdpApi::row($aid);
        abort_unless($r && $r->csr, 404, 'Make the request file first.');
        $this->hrNote($aid, 'hr.adp.csr_download', 'agency', $aid);

        return response((string) $r->csr, 200, ['Content-Type' => 'application/pkcs10', 'Content-Disposition' => 'attachment; filename="kiddietrac-adp-' . $aid . '.csr"', 'Cache-Control' => 'no-store']);
    }

    /** POST /hr/adp/connection/certificate (certificate file or text; private key only for the fallback) */
    public function certificate(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $request->validate(['certificate_file' => 'nullable|file|max:40', 'certificate' => 'nullable|string|max:40000',
            'key_file' => 'nullable|file|max:40', 'private_key' => 'nullable|string|max:40000']);
        $cert = $request->hasFile('certificate_file') ? (string) file_get_contents($request->file('certificate_file')->getRealPath()) : (string) $request->input('certificate', '');
        $key = $request->hasFile('key_file') ? (string) file_get_contents($request->file('key_file')->getRealPath()) : (string) $request->input('private_key', '');
        abort_if(trim($cert) === '', 422, 'Choose the certificate file ADP gave you.');
        try {
            $info = HrAdpApi::saveCertificate($aid, $cert, trim($key) !== '' ? $key : null, (int) $request->user()->id);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } finally {
            $key = str_repeat("\0", strlen($key));
        }
        $this->hrNote($aid, 'hr.adp.certificate', 'agency', $aid, ['source' => $info['source'], 'not_after' => $info['not_after'], 'fingerprint' => $info['fingerprint'], 'subject' => $info['subject']]);

        return response()->json(['ok' => true, 'connection' => HrAdpApi::state($aid)]);
    }

    /** POST /hr/adp/connection/test — token over mTLS + one worker read. */
    public function test(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $r = HrAdpApi::test($aid, (int) $request->user()->id);
        $this->hrNote($aid, 'hr.adp.test', 'agency', $aid, ['ok' => $r['ok'], 'message' => $r['message']]);

        return response()->json($r + ['connection' => HrAdpApi::state($aid)]);
    }

    /** DELETE /hr/adp/connection — wipes every secret (audited). History stays. */
    public function disconnect(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        abort_if((bool) HrAdpSend::busy($aid), 409, 'A send to ADP is running. Wait for it to finish, then disconnect.');
        $before = HrAdpApi::state($aid);
        HrAdpApi::disconnect($aid, (int) $request->user()->id);
        $this->hrNote($aid, 'hr.adp.disconnect', 'agency', $aid, ['was' => ['status' => $before['status'], 'environment' => $before['environment'], 'region' => $before['region'],
            'cert_fingerprint' => $before['cert_fingerprint'] ?? null], 'wiped' => ['client ID', 'client secret', 'private key', 'request file', 'certificate', 'worker list']]);

        return response()->json(['ok' => true, 'connection' => HrAdpApi::state($aid)]);
    }

    // ── workers ─────────────────────────────────────────────────────────────

    /** GET /hr/adp/workers — matching and the three mismatch lists. */
    public function workers(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $pull = DB::table('hr_adp_worker_pulls')->where('agency_id', $aid)->first();
        $m = HrAdpApi::connected($aid) || HrAdpApi::workersAge($aid) !== null ? HrAdpApi::match($aid, $this->hrPeople($request, $aid)) : ['rows' => [], 'adp_only' => [], 'kt_only' => [], 'terminated' => [], 'age_secs' => null, 'workers' => 0];

        return response()->json($m + ['connected' => HrAdpApi::connected($aid), 'pull' => $pull ? ['status' => $pull->status, 'message' => $pull->message, 'workers' => (int) $pull->workers,
            'finished_at' => $pull->finished_at, 'requested_at' => $pull->requested_at] : null]);
    }

    /** POST /hr/adp/workers/refresh — read the ADP worker list again (queued). */
    public function refresh(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        abort_unless(HrAdpApi::connected($aid), 422, 'Connect to ADP and pass the connection test first.');
        $p = DB::table('hr_adp_worker_pulls')->where('agency_id', $aid)->first();
        if ($p && in_array($p->status, ['queued', 'running'], true) && strtotime((string) $p->updated_at) > time() - 300) {
            return response()->json(['ok' => true, 'already' => true]);
        }
        DB::table('hr_adp_worker_pulls')->updateOrInsert(['agency_id' => $aid], ['status' => 'queued', 'message' => null, 'requested_by_id' => (int) $request->user()->id,
            'requested_at' => now(), 'updated_at' => now()] + ($p ? [] : ['created_at' => now()]));
        HrAdpWorkersPull::dispatch($aid, (int) $request->user()->id);

        return response()->json(['ok' => true]);
    }

    /** PUT /hr/adp/workers/{id}/link {associate_oid, file_number?} — the admin confirms which ADP worker this person is. */
    public function link(Request $request, int $id): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $this->hrNeedPerson($request, $aid, $id);
        $d = $request->validate(['associate_oid' => 'required|string|max:40', 'file_number' => 'nullable|string|max:20']);
        $ws = HrAdpApi::workers($aid)->where('associate_oid', $d['associate_oid'])->values();
        abort_unless($ws->count(), 422, 'That ADP worker is not in the worker list any more. Refresh the list and try again.');
        $w = $ws->first(fn ($x) => ! empty($d['file_number']) && $x->file_number === $d['file_number']) ?? $ws->first(fn ($x) => $x->primary_assignment) ?? $ws->first();
        $taken = DB::table('hr_adp_numbers')->where('agency_id', $aid)->where('associate_oid', $w->associate_oid)->where('user_id', '!=', $id)->value('user_id');
        abort_if((bool) $taken, 422, 'That ADP worker is already linked to ' . ($this->hrNames([(int) $taken])[(int) $taken] ?? 'someone else') . '. Unlink them first.');
        $before = DB::table('hr_adp_numbers')->where('agency_id', $aid)->where('user_id', $id)->first();
        $s = HrAdp::settings($aid);
        DB::table('hr_adp_numbers')->updateOrInsert(['agency_id' => $aid, 'user_id' => $id], [
            'associate_oid' => $w->associate_oid, 'file_number' => $w->file_number,
            'company_code' => $w->company_code && $w->company_code !== $s['company_code'] ? $w->company_code : ($before->company_code ?? null),
            'linked_by_id' => (int) $request->user()->id, 'linked_at' => now(), 'updated_by_id' => (int) $request->user()->id, 'updated_at' => now()] + ($before ? [] : ['created_at' => now()]));
        $this->hrNote($aid, 'hr.adp.link', 'user', $id, ['before' => ['file_number' => $before->file_number ?? null, 'company_code' => $before->company_code ?? null, 'associate_oid' => $before->associate_oid ?? null],
            'after' => ['file_number' => $w->file_number, 'company_code' => $w->company_code, 'associate_oid' => $w->associate_oid]]);

        return response()->json(['ok' => true]);
    }

    /** DELETE /hr/adp/workers/{id}/link — forget the confirmed ADP worker (the File # stays). */
    public function unlink(Request $request, int $id): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $this->hrNeedPerson($request, $aid, $id);
        $before = DB::table('hr_adp_numbers')->where('agency_id', $aid)->where('user_id', $id)->value('associate_oid');
        DB::table('hr_adp_numbers')->where('agency_id', $aid)->where('user_id', $id)->update(['associate_oid' => null, 'linked_by_id' => null, 'linked_at' => null, 'updated_at' => now()]);
        $this->hrNote($aid, 'hr.adp.unlink', 'user', $id, ['associate_oid' => $before]);

        return response()->json(['ok' => true]);
    }

    // ── sending ─────────────────────────────────────────────────────────────

    private function period(Request $request): array
    {
        $d = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);
        [$from, $to] = $d['from'] <= $d['to'] ? [$d['from'], $d['to']] : [$d['to'], $d['from']];
        abort_if((strtotime($to) - strtotime($from)) / 86400 + 1 > HrTime::MAX_SPAN_DAYS, 422, 'Choose a pay period of ' . HrTime::MAX_SPAN_DAYS . ' days or less.');

        return [$from, $to];
    }

    private function skips(Request $request): array
    {
        $out = [];
        foreach ((array) $request->input('skips', []) as $uid => $reason) {
            $reason = trim((string) $reason);
            if ((int) $uid > 0 && $reason !== '') {
                abort_if(mb_strlen($reason) < 3, 422, 'Give a reason for leaving each person out.');
                $out[(int) $uid] = mb_substr($reason, 0, 200);
            }
        }

        return $out;
    }

    /** What already went for this period (files and sends), in words, for the repeat question. */
    private function went(int $aid, string $from, string $to): array
    {
        $prev = HrAdp::previous($aid, $from, $to);
        $names = $this->hrNames($prev->pluck('created_by_id')->filter()->map(fn ($v) => (int) $v)->unique()->all());
        $tz = AgencyTime::tz($aid);
        $sends = DB::table('hr_adp_sends')->where('agency_id', $aid)->whereIn('export_id', $prev->pluck('id')->all() ?: [0])->get()->keyBy('export_id');

        return $prev->map(function ($e) use ($names, $tz, $sends) {
            $s = $sends[$e->id] ?? null;

            return ['export_id' => (int) $e->id, 'channel' => $s ? 'api' : 'file', 'at' => AgencyTime::fmt($e->created_at, $tz, 'M j, Y g:i A'),
                'by' => $s && $s->auto ? 'Automatic' : ($names[(int) $e->created_by_id] ?? ''), 'people' => (int) $e->people, 'file_name' => $s ? null : $e->file_name,
                'accepted' => $s ? (int) $s->accepted : null, 'status' => $s->status ?? null, 'send_id' => $s ? (int) $s->id : null];
        })->values()->all();
    }

    /** GET /hr/adp/send-check?from=&to=&skips[ID]=reason — Phase A's fix-list plus the API checks. */
    public function check(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        [$from, $to] = $this->period($request);
        $c = HrAdpSend::check($aid, $from, $to, $this->skips($request));
        unset($c['settings']);

        return response()->json($c + ['went' => $this->went($aid, $from, $to), 'busy' => ($b = HrAdpSend::busy($aid)) ? (int) $b->id : null]);
    }

    /** POST /hr/adp/sends {from, to, skips{}, send_key, confirm_repeat} — queue the send. */
    public function send(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        [$from, $to] = $this->period($request);
        $key = (string) $request->validate(['send_key' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,40}$/']])['send_key'];
        $skips = $this->skips($request);
        $went = $this->went($aid, $from, $to);
        if ($went && ! $request->boolean('confirm_repeat') && ! DB::table('hr_adp_sends')->where('agency_id', $aid)->where('send_key', $key)->exists()) {
            $w = $went[0];

            return response()->json(['message' => 'This period already went to ADP on ' . $w['at'] . ($w['by'] ? ' by ' . $w['by'] : '') . ' ('
                . ($w['channel'] === 'api' ? 'sent through the connection, ' . $w['accepted'] . ' of ' . $w['people'] . ' accepted' : 'as the file ' . $w['file_name']) . '). Sending it again adds the same hours to ADP again.',
                'repeat' => true, 'went' => $went], 409);
        }
        try {
            $s = HrAdpSend::create($aid, (int) $request->user()->id, $from, $to, $skips, $key, $went ? $went[0]['export_id'] : null);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->hrNote($aid, 'hr.adp.api_send', 'hr_adp_send', (int) $s->id, ['period' => $from . ' to ' . $to, 'batch_id' => $s->batch_id, 'rows' => (int) $s->total_rows,
            'totals' => json_decode((string) $s->totals, true), 'repeat_of' => $s->repeat_of_id, 'export_id' => $s->export_id]);
        foreach ($skips as $uid => $reason) $this->hrNote($aid, 'hr.adp.skip', 'user', $uid, ['send_id' => (int) $s->id, 'period' => $from . ' to ' . $to, 'reason' => $reason]);

        return response()->json(['ok' => true, 'send' => HrAdpSend::shape($s, $this->hrNames([(int) $request->user()->id]))], 201);
    }

    /** Directors see only their own centres' people; admins everyone. */
    private function scopeUsers(Request $request, int $aid): ?array
    {
        return $this->hrIsAdmin($request) ? null : $this->hrPeople($request, $aid);
    }

    /** GET /hr/adp/sends — the history (directors: their people's rows only). */
    public function sends(Request $request): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedManager($request);
        $only = $this->scopeUsers($request, $aid);
        $q = DB::table('hr_adp_sends')->where('agency_id', $aid)->orderByDesc('id')->limit(100);
        if ($only !== null) $q->whereIn('id', DB::table('hr_adp_send_rows')->where('agency_id', $aid)->whereIn('user_id', $only ?: [0])->select('send_id'));
        $rows = $q->get();
        $names = $this->hrNames($rows->pluck('created_by_id')->filter()->map(fn ($v) => (int) $v)->unique()->all());

        return response()->json(['rows' => $rows->map(fn ($s) => HrAdpSend::shape($s, $names, $only))->values()->all(), 'is_admin' => $only === null]);
    }

    /** GET /hr/adp/sends/{id} — one send with each person's result. */
    public function show(Request $request, int $id): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedManager($request);
        $s = DB::table('hr_adp_sends')->where('id', $id)->where('agency_id', $aid)->first();
        abort_unless($s, 404, 'That send was not found.');
        $only = $this->scopeUsers($request, $aid);
        $rows = HrAdpSend::rowsOf($id, $only);
        abort_if($only !== null && ! $rows, 404, 'That send was not found.');
        $names = $this->hrNames([(int) $s->created_by_id]);

        return response()->json(['send' => HrAdpSend::shape($s, $names, $only), 'rows' => $rows, 'is_admin' => $only === null]);
    }

    /** POST /hr/adp/sends/{id}/resend {send_key} — "Fix and resend rejected rows only". */
    public function resend(Request $request, int $id): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $key = (string) $request->validate(['send_key' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,40}$/']])['send_key'];
        try {
            $s = HrAdpSend::resendRejected($aid, $id, (int) $request->user()->id, $key);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->hrNote($aid, 'hr.adp.api_resend', 'hr_adp_send', (int) $s->id, ['fixes_send' => $id, 'rows' => (int) $s->total_rows, 'batch_id' => $s->batch_id]);

        return response()->json(['ok' => true, 'send' => HrAdpSend::shape($s, $this->hrNames([(int) $request->user()->id]))], 201);
    }

    /** POST /hr/adp/send-rows/{id}/resolve {arrived: bool} — an admin checked ADP for an "unknown" row. */
    public function resolve(Request $request, int $id): JsonResponse
    {
        $aid = $this->apiAgency($request);
        $this->hrNeedAdmin($request);
        $arrived = (bool) $request->validate(['arrived' => 'required|boolean'])['arrived'];
        try {
            $row = HrAdpSend::resolve($aid, $id, $arrived, (int) $request->user()->id);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->hrNote($aid, 'hr.adp.resolve', 'hr_adp_send_row', $id, ['send_id' => (int) $row->send_id, 'user_id' => (int) $row->user_id, 'arrived' => $arrived, 'request_id' => $row->request_id]);

        return response()->json(['ok' => true]);
    }
}
