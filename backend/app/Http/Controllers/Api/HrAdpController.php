<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\HrAccess;
use App\Http\Controllers\Controller;
use App\Support\AgencyTime;
use App\Support\HrAdp;
use App\Support\HrLeave;
use App\Support\HrTime;
use App\Support\Live;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * ADP EXPORT, PHASE A (2026-12-04): rules in App\Support\HrAdp. HR add-on, always inside the active agency (HrAccess).
 *  - ADP numbers: a director sees their own centres' people (read only), an agency admin every person and edits.
 *  - Settings, the export check and the files: agency admins only.
 */
class HrAdpController extends Controller
{
    use HrAccess;

    private function adpAgency(Request $request): int
    {
        $aid = $this->hrAgency($request);
        abort_unless(HrAdp::ready() && HrTime::ready(), 503, 'The ADP export is being set up. Please try again in a minute.');

        return $aid;
    }

    /** GET /hr/adp/settings */
    public function settings(Request $request): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedAdmin($request);
        $s = HrAdp::settings($aid);
        $types = HrLeave::types($aid)->map(fn ($t) => ['id' => (int) $t->id, 'name' => $t->name, 'paid' => (bool) $t->paid, 'unit' => $t->unit,
            'suggest' => HrAdp::suggest((string) $t->name)])->values()->all();
        $centres = Live::centres(DB::table('centres'), 'centres')->where('agency_id', $aid)->orderBy('name')->get(['id', 'name'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->all();

        return response()->json(['settings' => $s, 'products' => HrAdp::PRODUCTS, 'frequencies' => HrAdp::FREQUENCIES, 'run_fields' => HrAdp::RUN_FIELDS,
            'leave_types' => $types, 'centres' => $centres, 'today' => AgencyTime::today($aid),
            'suggest' => ['reg' => 'REG', 'ot' => 'OT', 'claims' => 'REIMB']]);
    }

    /** PUT /hr/adp/settings */
    public function saveSettings(Request $request): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedAdmin($request);
        $d = $request->validate([
            'product' => 'required|in:' . implode(',', array_keys(HrAdp::PRODUCTS)),
            'company_code' => ['nullable', 'string', 'regex:' . HrAdp::CODE_RX],
            'centre_codes' => 'nullable|array', 'centre_codes.*' => ['nullable', 'string', 'regex:' . HrAdp::CODE_RX],
            'pay_frequency' => 'required|in:' . implode(',', array_keys(HrAdp::FREQUENCIES)),
            'batch_pattern' => 'required|string|max:40',
            'codes' => 'nullable|array', 'codes.reg' => ['nullable', 'string', 'regex:' . HrAdp::EARN_RX], 'codes.ot' => ['nullable', 'string', 'regex:' . HrAdp::EARN_RX],
            'codes.claims' => ['nullable', 'string', 'regex:' . HrAdp::EARN_RX], 'codes.leave' => 'nullable|array', 'codes.leave.*' => ['nullable', 'string', 'regex:' . HrAdp::EARN_RX],
            'include_claims' => 'boolean', 'ot_in_clocked' => 'boolean',
            'run_headers' => 'nullable|array', 'run_headers.*' => 'nullable|string|max:40',
        ], ['regex' => 'Codes are letters and digits only (a leave or earnings code may also use a space, dash, slash or underscore).']);
        $own = array_flip(DB::table('centres')->where('agency_id', $aid)->pluck('id')->map(fn ($v) => (int) $v)->all());
        $types = array_flip(DB::table('hr_leave_types')->where('agency_id', $aid)->pluck('id')->map(fn ($v) => (int) $v)->all());
        $d['centre_codes'] = array_filter((array) ($d['centre_codes'] ?? []), fn ($v, $k) => isset($own[(int) $k]) && $v, ARRAY_FILTER_USE_BOTH);
        $codes = (array) ($d['codes'] ?? []);
        $codes['leave'] = array_filter((array) ($codes['leave'] ?? []), fn ($v, $k) => isset($types[(int) $k]) && $v, ARRAY_FILTER_USE_BOTH);
        $d['codes'] = $codes;
        $before = HrAdp::settings($aid);
        $s = HrAdp::saveSettings($aid, $d + ['include_claims' => true, 'ot_in_clocked' => true]);
        $this->hrNote($aid, 'hr.adp.settings', 'agency', $aid, ['before' => $before, 'after' => $s]);

        return response()->json(['ok' => true, 'settings' => $s]);
    }

    /** GET /hr/adp/people — staff with their ADP numbers (director: own centres, read only). */
    public function people(Request $request): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedManager($request);
        $ids = $this->hrPeople($request, $aid);
        $users = DB::table('users')->whereIn('id', $ids ?: [0])->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name']);
        $nums = HrAdp::numbers($aid, $ids);
        $files = DB::table('hr_adp_numbers')->where('agency_id', $aid)->whereNotNull('file_number')->selectRaw('UPPER(file_number) f, COUNT(*) n')->groupBy('f')->pluck('n', 'f')->all();
        $rows = $users->map(function ($u) use ($nums, $files) {
            $n = $nums[(int) $u->id] ?? null;

            return ['user_id' => (int) $u->id, 'name' => $this->hrName($u), 'file_number' => $n->file_number ?? null, 'company_code' => $n->company_code ?? null,
                'duplicate' => $n && $n->file_number && ($files[strtoupper($n->file_number)] ?? 0) > 1];
        })->values()->all();

        return response()->json(['rows' => $rows, 'is_admin' => $this->hrIsAdmin($request)]);
    }

    /** GET /hr/adp/people/{id} — one person's ADP number (the HR profile card). */
    public function person(Request $request, int $id): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedManager($request);
        $this->hrNeedPerson($request, $aid, $id);
        $n = HrAdp::numbers($aid, [$id])[$id] ?? null;

        return response()->json(['user_id' => $id, 'file_number' => $n->file_number ?? null, 'company_code' => $n->company_code ?? null,
            'updated_at' => $n->updated_at ?? null, 'is_admin' => $this->hrIsAdmin($request), 'product' => HrAdp::settings($aid)['product']]);
    }

    /** PUT /hr/adp/people/{id} {file_number, company_code} — agency admins. */
    public function savePerson(Request $request, int $id): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedAdmin($request);
        $this->hrNeedPerson($request, $aid, $id);
        $d = $request->validate([
            'file_number' => ['nullable', 'string', 'regex:' . HrAdp::FILE_RX],
            'company_code' => ['nullable', 'string', 'regex:' . HrAdp::CODE_RX],
        ], ['file_number.regex' => 'The File # is up to 12 letters, digits or dashes, exactly as it shows in ADP.',
            'company_code.regex' => 'The company code is letters and digits only.']);
        $file = isset($d['file_number']) ? trim($d['file_number']) : null;
        $co = HrAdp::code($d['company_code'] ?? '') ?: null;
        $before = DB::table('hr_adp_numbers')->where('agency_id', $aid)->where('user_id', $id)->first();
        DB::table('hr_adp_numbers')->updateOrInsert(['agency_id' => $aid, 'user_id' => $id],
            ['file_number' => $file ?: null, 'company_code' => $co, 'updated_by_id' => (int) $request->user()->id, 'updated_at' => now()]
            + ($before ? [] : ['created_at' => now()]));
        $this->hrNote($aid, 'hr.adp.number', 'user', $id, ['before' => ['file_number' => $before->file_number ?? null, 'company_code' => $before->company_code ?? null],
            'after' => ['file_number' => $file ?: null, 'company_code' => $co]]);
        $taken = $file ? HrAdp::fileTakenBy($aid, $file, $id) : null;

        return response()->json(['ok' => true, 'file_number' => $file ?: null, 'company_code' => $co,
            'warning' => $taken ? 'Saved, but ' . ($this->hrNames([$taken])[$taken] ?? 'someone else') . ' has the same File #. The export will stop until one of them is changed.' : null]);
    }

    private function period(Request $request, int $aid): array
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

    /** GET /hr/adp/preview?from=&to=&skips[ID]=reason — the fix-list and the rows, nothing saved. */
    public function preview(Request $request): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedAdmin($request);
        [$from, $to] = $this->period($request, $aid);
        $b = HrAdp::build($aid, $from, $to, $this->skips($request));
        $prev = HrAdp::previous($aid, $from, $to);
        $names = $this->hrNames($prev->pluck('created_by_id')->filter()->map(fn ($v) => (int) $v)->unique()->all());
        unset($b['settings']);

        return response()->json($b + ['previous' => $prev->map(fn ($e) => ['id' => (int) $e->id, 'from' => substr((string) $e->period_from, 0, 10),
            'to' => substr((string) $e->period_to, 0, 10), 'file_name' => $e->file_name, 'people' => (int) $e->people, 'by' => $names[(int) $e->created_by_id] ?? '',
            'at' => (string) $e->created_at])->values()->all()]);
    }

    /** POST /hr/adp/exports {from, to, skips{}, confirm_repeat} — make and keep the file. */
    public function create(Request $request): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedAdmin($request);
        [$from, $to] = $this->period($request, $aid);
        $skips = $this->skips($request);
        $prev = HrAdp::previous($aid, $from, $to);
        if ($prev->count() && ! $request->boolean('confirm_repeat')) {
            return response()->json(['message' => 'This period was already exported on ' . AgencyTime::fmt($prev->first()->created_at, AgencyTime::tz($aid), 'M j, Y g:i A')
                . '. Importing it into ADP again can pay the same hours twice.', 'repeat' => true], 409);
        }
        try {
            $e = HrAdp::create($aid, (int) $request->user()->id, $from, $to, $skips, $prev->count() ? (int) $prev->first()->id : null);
        } catch (\RuntimeException $ex) {
            return response()->json(['message' => $ex->getMessage()], 422);
        }
        $this->hrNote($aid, 'hr.adp.export', 'hr_adp_export', (int) $e->id, ['period' => $from . ' to ' . $to, 'product' => $e->product, 'file' => $e->file_name,
            'rows' => (int) $e->row_count, 'people' => (int) $e->people, 'sha256' => $e->sha256, 'repeat_of' => $e->repeat_of_id, 'totals' => json_decode((string) $e->totals, true)]);
        foreach ($skips as $uid => $reason) {
            $this->hrNote($aid, 'hr.adp.skip', 'user', $uid, ['export_id' => (int) $e->id, 'period' => $from . ' to ' . $to, 'reason' => $reason]);
        }

        return response()->json(['ok' => true, 'export' => HrAdp::shape($e, $this->hrNames([(int) $request->user()->id]))], 201);
    }

    /** GET /hr/adp/exports — the history. */
    public function index(Request $request): JsonResponse
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedAdmin($request);
        $rows = DB::table('hr_adp_exports')->where('agency_id', $aid)->orderByDesc('id')->limit(200)->get();
        $names = $this->hrNames($rows->pluck('created_by_id')->filter()->map(fn ($v) => (int) $v)->unique()->all());

        return response()->json(['rows' => $rows->map(fn ($e) => HrAdp::shape($e, $names))->values()->all()]);
    }

    /** GET /hr/adp/exports/{id}/download — the exact bytes made at the time. */
    public function download(Request $request, int $id): Response
    {
        $aid = $this->adpAgency($request);
        $this->hrNeedAdmin($request);
        $e = DB::table('hr_adp_exports')->where('id', $id)->where('agency_id', $aid)->first();
        abort_unless($e, 404, 'That export was not found.');
        $bytes = HrAdp::bytes($e);
        $this->hrNote($aid, 'hr.adp.download', 'hr_adp_export', $id, ['file' => $e->file_name, 'sha256' => $e->sha256]);
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $e->file_name);

        return response($bytes, 200, ['Content-Type' => $e->mime, 'Content-Disposition' => 'attachment; filename="' . $safe . '"',
            'X-Content-SHA256' => $e->sha256, 'Cache-Control' => 'no-store']);
    }
}
