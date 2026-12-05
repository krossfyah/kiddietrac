<?php

declare(strict_types=1);

namespace App\Support;

use App\Jobs\HrAdpSendRun;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * ADP, PHASE B: sending a LOCKED pay period's hours straight into ADP Workforce Now (pay data input API).
 * Connection and workers: App\Support\HrAdpApi. The numbers come from Phase A's own builder (HrAdp::build), so a file
 * and a send of the same period always carry the same hours, and Phase A's fix-list still has to be empty.
 *
 * On top of Phase A's checks, a send checks strictly on our side first (ADP validates API input less than imports):
 * every person matched to an ADP worker, that worker active, the company code the one ADP pays them under, the File #
 * the one ADP has, every hours type and the claims mapped to a code, and the figures within bounds.
 *
 * [DOC] POST /events/payroll/v1/pay-data-input.modify with
 *   {events:[{data:{eventContext:{payrollGroupCode:{codeValue: company}, payrollProcessingJobID: batch},
 *     transform:{payDataInput:{payeePayInputs:[{associateOID, payNumber, payrollProfilePayInputs:[{payrollFileNumber,
 *       payInputs:[{_modificationTypeCode: "Add" | "Append", earningInputs:[{earningCode:{codeValue}, numberOfHours}],
 *         codedHoursEarningInputs:[{hoursEarningCode:{codeValue}, numberOfHours | earningsAmount:{amountValue, currencyCode}}]}]}]}]}}}}]}
 *   HTTP 200 echoes the batch back (data.output.payDataInput); HTTP 400 refuses the WHOLE request with
 *   {resourceMessageInfoList:[{processMessageInfoList:[{messageTypeCode:"error", messageText}]}]}.
 *   "Append" to a batch ID ADP does not have is refused (published error sample).
 * So we post ONE PERSON PER REQUEST: a refusal stops only that person, and each row gets its own answer.
 * [ASSUME] the first accepted request of a batch uses "Add" (creates the batch), the rest "Append"; payNumber "1";
 * regular / overtime earnings codes default to R / O (the codes in ADP's samples; editable); leave = coded hours;
 * approved claims = coded earnings (amount) like Phase A's "Earnings 3"; currency CAD / USD by region.
 *
 * NEVER TWICE: ADP documents no idempotency key, so the guarantee is ours.
 *  - one send per browser key (hr_adp_sends.send_key unique), one send running per agency at a time;
 *  - a row is claimed (pending -> sending) before it is posted, with a new request ID we keep; only a clear answer
 *    from ADP moves it on. An unclear outcome (timeout, dropped connection, 504, or a crash while "sending") becomes
 *    "unknown" and is NEVER re-posted by itself: an admin checks ADP and says whether it is there;
 *  - automatic retries only when ADP clearly did not take it: 429, 500, 502, 503 ([ASSUME] those mean nothing was
 *    saved), and connection failures before anything was sent; backoff 10 s, 20 s, 40 s… (Retry-After honoured), 5 tries;
 *  - sending a period again (anything already exported or sent) needs the same confirmation as Phase A's re-export;
 *    "Fix and resend rejected rows only" never includes a row ADP accepted or one still unknown.
 * Runs on the queue (web PHP has no proc_open; the worker handles ~35 seconds a turn and queues the next turn).
 */
class HrAdpSend
{
    public const MAX_TRIES = 5;
    public const TURN_SECS = 35;
    public const MAX_HOURS_PER_DAY = 16;   // a person's paid hours (regular + overtime + leave) averaged over the period
    public const MAX_CLAIMS = 5000.00;

    // ── checks ──────────────────────────────────────────────────────────────

    /**
     * Phase A's build plus the API checks. Adds 'api' => [ready, problems (send-level), people (user_id => problems[]),
     * match rows by user]. Nothing saved. $onlyUsers limits the people sent (a resend of rejected rows).
     */
    public static function check(int $aid, string $from, string $to, array $skips = [], ?array $onlyUsers = null): array
    {
        $b = HrAdp::build($aid, $from, $to, $skips);
        if ($onlyUsers !== null) {   // a resend: everyone else is left out, so only these people's problems count
            foreach ($b['people'] as $p) if (! in_array($p['user_id'], $onlyUsers, true) && ! isset($skips[$p['user_id']])) $skips[$p['user_id']] = '(not in this resend)';
            $b = HrAdp::build($aid, $from, $to, $skips);
        }
        $conn = HrAdpApi::row($aid);
        $send = [];
        if ($b['product'] === 'run') $send[] = ['kind' => 'product', 'text' => 'RUN Powered by ADP takes files only. Make the ADP file instead.'];
        if (! HrAdpApi::canSend($conn)) $send[] = ['kind' => 'connection', 'text' => 'Connect to ADP and pass the connection test first (ADP connection).'];
        elseif (! HrAdpApi::workersFresh($aid)) $send[] = ['kind' => 'workers', 'text' => 'Refresh the ADP worker list first (ADP workers): it is older than a day or was never read.'];
        $reg = $conn->reg_code ?? 'R';
        $ot = $conn->ot_code ?? 'O';
        $days = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;
        $match = $conn && HrAdpApi::canSend($conn) ? HrAdpApi::match($aid, array_column($b['people'], 'user_id')) : ['rows' => []];
        $byUser = [];
        foreach ($match['rows'] as $m) $byUser[$m['user_id']] = $m;
        $people = [];
        foreach ($b['people'] as $p) {
            if ($p['skipped'] !== null) continue;
            $q = [];
            $m = $byUser[$p['user_id']] ?? null;
            $w = $m['worker'] ?? null;
            if (! $send) {
                if (! $w) $q[] = ['kind' => 'unmatched', 'text' => 'Not matched to an ADP worker (ADP workers: check the File # or confirm the suggested match).'];
                else {
                    if (! $w['active']) $q[] = ['kind' => 'terminated', 'text' => 'Terminated or inactive in ADP.'];
                    if ($w['company_code'] && $p['company_code'] && $w['company_code'] !== $p['company_code']) $q[] = ['kind' => 'company', 'text' => 'ADP pays this person under company ' . $w['company_code'] . ', not ' . $p['company_code'] . '.'];
                    if ($w['file_number'] && $p['file_number'] && strtoupper($w['file_number']) !== strtoupper((string) $p['file_number'])) $q[] = ['kind' => 'file', 'text' => 'ADP has File # ' . $w['file_number'] . ' for this person, not ' . $p['file_number'] . '.'];
                    if (! $w['file_number']) $q[] = ['kind' => 'file', 'text' => 'ADP has no File # for this person\'s work assignment.'];
                }
            }
            $leave = array_sum(array_column($p['leave'], 'hours'));
            $total = max(0, $p['reg_hours']) + $p['ot_hours'] + $leave;
            if ($total > self::MAX_HOURS_PER_DAY * $days) $q[] = ['kind' => 'bounds', 'text' => round($total, 2) . ' paid hours in ' . $days . ' day(s) is more than ' . self::MAX_HOURS_PER_DAY . ' a day. Check the clock-ins.'];
            foreach (['reg_hours' => 'Regular', 'ot_hours' => 'Overtime'] as $k => $label) {
                if ($p[$k] < 0 || $p[$k] > 24 * $days) $q[] = ['kind' => 'bounds', 'text' => $label . ' hours (' . $p[$k] . ') are out of range.'];
            }
            foreach ($p['leave'] as $l) if ($l['hours'] <= 0 || $l['hours'] > 24 * $days) $q[] = ['kind' => 'bounds', 'text' => $l['name'] . ' hours (' . $l['hours'] . ') are out of range.'];
            if ($p['claims'] < 0 || $p['claims'] > self::MAX_CLAIMS) $q[] = ['kind' => 'bounds', 'text' => 'Reimbursements of $' . number_format($p['claims'], 2) . ' are over $' . number_format(self::MAX_CLAIMS, 0) . '. Check the claims, or leave this person out and pay them another way.'];
            if ($p['reg_hours'] > 0 && ! preg_match(HrAdpApi::CODE_RX, $reg)) $q[] = ['kind' => 'code', 'text' => 'No ADP code for regular hours (ADP connection).'];
            if ($p['ot_hours'] > 0 && ! preg_match(HrAdpApi::CODE_RX, $ot)) $q[] = ['kind' => 'code', 'text' => 'No ADP code for overtime hours (ADP connection).'];
            if ($q) $people[$p['user_id']] = $q;
        }
        $issues = count($send) + array_sum(array_map('count', $people));
        $b['api'] = ['ready' => $b['ready'] && ! $issues, 'issues' => $issues, 'problems' => $send, 'people' => $people,
            'workers_age_secs' => HrAdpApi::workersAge($aid), 'connected' => HrAdpApi::canSend($conn),
            'match' => array_map(fn ($m) => ['how' => $m['how'], 'worker' => $m['worker']], $byUser)];

        return $b;
    }

    /** What one person sends, as lines (one per code). */
    public static function lines(array $p, object $conn, array $s): array
    {
        $out = [];
        if ($p['reg_hours'] > 0) $out[] = ['type' => 'earning', 'kind' => 'reg', 'code' => $conn->reg_code ?: 'R', 'hours' => round($p['reg_hours'], 2)];
        if ($p['ot_hours'] > 0) $out[] = ['type' => 'earning', 'kind' => 'ot', 'code' => $conn->ot_code ?: 'O', 'hours' => round($p['ot_hours'], 2)];
        foreach ($p['leave'] as $l) $out[] = ['type' => 'coded', 'kind' => 'leave', 'name' => $l['name'], 'code' => $l['code'], 'hours' => round($l['hours'], 2)];
        if ($p['claims'] > 0) $out[] = ['type' => 'coded', 'kind' => 'claims', 'code' => $s['codes']['claims'], 'amount' => round($p['claims'], 2)];

        return $out;
    }

    /** The documented request body for one person. */
    public static function payload(object $row, string $modification, string $currency): array
    {
        $earn = [];
        $coded = [];
        foreach (json_decode((string) $row->lines, true) ?: [] as $l) {
            if ($l['type'] === 'earning') $earn[] = ['earningCode' => ['codeValue' => $l['code']], 'numberOfHours' => (float) $l['hours']];
            elseif (isset($l['amount'])) $coded[] = ['hoursEarningCode' => ['codeValue' => $l['code']], 'earningsAmount' => ['amountValue' => (float) $l['amount'], 'currencyCode' => $currency]];
            else $coded[] = ['hoursEarningCode' => ['codeValue' => $l['code']], 'numberOfHours' => (float) $l['hours']];
        }
        $in = ['_modificationTypeCode' => $modification];
        if ($earn) $in['earningInputs'] = $earn;
        if ($coded) $in['codedHoursEarningInputs'] = $coded;

        return ['events' => [['data' => [
            'eventContext' => ['payrollGroupCode' => ['codeValue' => $row->company_code], 'payrollProcessingJobID' => $row->batch_id],
            'transform' => ['payDataInput' => ['payeePayInputs' => [[
                'associateOID' => $row->associate_oid, 'payNumber' => '1',
                'payrollProfilePayInputs' => [['payrollFileNumber' => $row->file_number, 'payInputs' => [$in]]],
            ]]]],
        ]]]];
    }

    private static function hashLines(object|array $r): string
    {
        $r = (object) $r;

        return hash('sha256', implode('|', [$r->company_code, $r->batch_id, $r->associate_oid, $r->file_number, is_string($r->lines) ? $r->lines : json_encode($r->lines)]));
    }

    public static function busy(int $aid): ?object
    {
        return DB::table('hr_adp_sends')->where('agency_id', $aid)->whereIn('status', ['queued', 'running'])->orderByDesc('id')->first();
    }

    // ── create ──────────────────────────────────────────────────────────────

    /**
     * Check, then record the send (rows + the JSON kept like a file) and queue it. Throws \RuntimeException with a
     * plain message when it cannot go. Returns the hr_adp_sends row.
     */
    public static function create(int $aid, ?int $actor, string $from, string $to, array $skips, string $sendKey, ?int $repeatOf,
                                  bool $auto = false, ?array $onlyUsers = null, ?int $parent = null): object
    {
        if ($existing = DB::table('hr_adp_sends')->where('agency_id', $aid)->where('send_key', $sendKey)->first()) return $existing;   // a double click
        $lock = Cache::lock('hradp-create-' . $aid, 30);
        if (! $lock->get()) throw new \RuntimeException('Another send is being set up right now. Please wait a moment.');
        try {
            if ($b = self::busy($aid)) throw new \RuntimeException('A send to ADP is already running (' . $b->period_from . ' to ' . $b->period_to . '). Wait for it to finish.');
            $c = self::check($aid, $from, $to, $skips, $onlyUsers);
            if (! $c['ready'] || ! $c['api']['ready']) {
                if ($c['unlocked']) throw new \RuntimeException('Lock the timesheets first: ' . implode(', ', array_column($c['unlocked'], 'name')) . ' still ' . (count($c['unlocked']) === 1 ? 'has' : 'have') . ' days in this period that are not approved and locked.');
                throw new \RuntimeException('Fix the ' . ($c['issues'] + $c['api']['issues']) . ' item(s) on the list first, or leave those people out with a reason.');
            }
            $conn = HrAdpApi::row($aid);
            $s = $c['settings'];
            // A resend goes into the SAME batch as the send it fixes (a {N} in the batch pattern must not move it).
            $batch = $parent ? (string) DB::table('hr_adp_sends')->where('id', $parent)->value('batch_id') : (string) $c['batch_id'];
            $c['batch_id'] = $batch;
            $rows = [];
            foreach ($c['people'] as $p) {
                if ($p['skipped'] !== null) continue;
                $w = $c['api']['match'][$p['user_id']]['worker'];
                $r = ['user_id' => $p['user_id'], 'name' => mb_substr($p['name'], 0, 160), 'company_code' => $w['company_code'] ?: $p['company_code'], 'batch_id' => $batch,
                    'associate_oid' => $w['associate_oid'], 'file_number' => $w['file_number'], 'lines' => json_encode(self::lines($p, $conn, $s))];
                $r['payload_hash'] = self::hashLines($r);
                $rows[] = $r;
            }
            $bundle = json_encode(['channel' => 'api', 'product' => $c['product_label'], 'period' => [$from, $to], 'batch_id' => $c['batch_id'],
                'environment' => $conn->environment, 'region' => $conn->region, 'rows' => array_map(fn ($r) => ['user_id' => $r['user_id'], 'name' => $r['name'],
                    'company_code' => $r['company_code'], 'file_number' => $r['file_number'], 'associate_oid' => $r['associate_oid'], 'lines' => json_decode($r['lines'], true)], $rows)],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $sha = hash('sha256', $bundle);
            $name = 'ADP-API-send-' . $from . '-to-' . $to . '.json';
            $path = 'hr-adp/' . $aid . '/' . date('Ymd-His') . '-' . substr($sha, 0, 12) . '-' . $name;
            Storage::disk('local')->put($path, $bundle);
            $skipped = [];
            foreach ($c['people'] as $p) if ($p['skipped'] !== null && $p['skipped'] !== '(not in this resend)') $skipped[] = ['user_id' => $p['user_id'], 'name' => $p['name'], 'reason' => $p['skipped']];
            $totals = $c['totals'];
            if ($onlyUsers !== null) {
                $in = array_values(array_filter($c['people'], fn ($p) => $p['skipped'] === null));
                $totals = ['people' => count($in), 'skipped' => count($skipped), 'clocked_hours' => round(array_sum(array_column($in, 'clocked_hours')), 2),
                    'reg_hours' => round(array_sum(array_column($in, 'reg_hours')), 2), 'ot_hours' => round(array_sum(array_column($in, 'ot_hours')), 2),
                    'leave_hours' => round(array_sum(array_map(fn ($p) => array_sum(array_column($p['leave'], 'hours')), $in)), 2), 'claims' => round(array_sum(array_column($in, 'claims')), 2)];
            }
            $id = DB::transaction(function () use ($aid, $actor, $from, $to, $c, $s, $name, $path, $sha, $bundle, $rows, $skipped, $totals, $repeatOf, $sendKey, $auto, $parent, $onlyUsers) {
                $exportId = DB::table('hr_adp_exports')->insertGetId([
                    'agency_id' => $aid, 'product' => $c['product'], 'channel' => 'api', 'period_from' => $from, 'period_to' => $to, 'batch_id' => $c['batch_id'],
                    'file_name' => $name, 'file_path' => $path, 'mime' => 'application/json', 'sha256' => $sha, 'size' => strlen($bundle), 'row_count' => count($rows),
                    'people' => count($rows), 'totals' => json_encode($totals + ['files' => [$name]]), 'skipped' => $skipped ? json_encode($skipped) : null,
                    'settings' => json_encode(['company_code' => $s['company_code'], 'centre_codes' => $s['centre_codes'], 'codes' => $s['codes'], 'pay_frequency' => $s['pay_frequency'],
                        'ot_in_clocked' => $s['ot_in_clocked'], 'include_claims' => $s['include_claims']]),
                    'repeat_of_id' => $repeatOf, 'created_by_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $sid = DB::table('hr_adp_sends')->insertGetId(['agency_id' => $aid, 'export_id' => $exportId, 'period_from' => $from, 'period_to' => $to, 'batch_id' => $c['batch_id'],
                    'kind' => $onlyUsers !== null ? 'resend' : 'full', 'parent_send_id' => $parent, 'send_key' => $sendKey, 'status' => 'queued', 'total_rows' => count($rows),
                    'totals' => json_encode($totals), 'auto' => $auto, 'repeat_of_id' => $repeatOf, 'created_by_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('hr_adp_exports')->where('id', $exportId)->update(['api_send_id' => $sid]);
                foreach ($rows as $r) DB::table('hr_adp_send_rows')->insert($r + ['send_id' => $sid, 'agency_id' => $aid, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

                return $sid;
            });
        } finally {
            $lock->release();
        }
        HrAdpSendRun::dispatch($id);

        return DB::table('hr_adp_sends')->where('id', $id)->first();
    }

    // ── run (the queue job) ─────────────────────────────────────────────────

    /** One turn of a send. @return array{more: bool, delay: int} */
    public static function run(int $sendId): array
    {
        $send = DB::table('hr_adp_sends')->where('id', $sendId)->first();
        if (! $send || ! in_array($send->status, ['queued', 'running'], true)) return ['more' => false, 'delay' => 0];
        $aid = (int) $send->agency_id;
        if (strtotime((string) $send->created_at) < time() - 6 * 3600) {   // never an endless loop: six hours is far past any real send
            self::stopAll($send, 'This send took too long and was stopped. Rows still waiting were not sent.');
            return ['more' => false, 'delay' => 0];
        }
        $lock = Cache::lock('hradp-run-' . $aid, 90);
        if (! $lock->get()) return ['more' => true, 'delay' => 15];
        $t0 = time();
        try {
            $conn = HrAdpApi::row($aid);
            if (! HrAdpApi::canSend($conn)) {
                self::stopAll($send, 'The ADP connection is no longer ready (test it again under ADP connection). Nothing more was sent.');
                return ['more' => false, 'delay' => 0];
            }
            if ($send->status === 'queued') {
                DB::table('hr_adp_sends')->where('id', $sendId)->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]);
                // Fresh worker list (an hour at most), then the strict checks again on every row still to go.
                try {
                    if (! HrAdpApi::workersFresh($aid, 3600)) HrAdpApi::pullWorkers($aid);
                } catch (AdpFriendly $e) {
                    self::stopAll($send, 'KiddieTrac could not read the ADP worker list, so nothing was sent: ' . $e->getMessage());
                    return ['more' => false, 'delay' => 0];
                }
                self::recheck($send);
            }
            // A row left "sending" by a crash or a lost connection is never re-posted by itself.
            DB::table('hr_adp_send_rows')->where('send_id', $sendId)->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(2))
                ->update(['status' => 'unknown', 'adp_message' => 'KiddieTrac lost the connection while sending this person. Check the batch in ADP, then mark whether it arrived.', 'updated_at' => now()]);
            $currency = $conn->region === 'us' ? 'USD' : 'CAD';
            while (time() - $t0 < self::TURN_SECS) {
                $row = DB::table('hr_adp_send_rows')->where('send_id', $sendId)->where('status', 'pending')
                    ->where(fn ($q) => $q->whereNull('next_try_at')->orWhere('next_try_at', '<=', now()))->orderBy('id')->first();
                if (! $row) {
                    $wait = DB::table('hr_adp_send_rows')->where('send_id', $sendId)->where('status', 'pending')->min('next_try_at');
                    if ($wait) return ['more' => true, 'delay' => max(5, strtotime((string) $wait) - time())];
                    break;
                }
                $out = self::postRow($conn, $row, $currency);
                if ($out === 'fatal') {
                    $msg = (string) DB::table('hr_adp_send_rows')->where('id', $row->id)->value('adp_message');
                    self::stopAll($send, $msg ?: 'ADP refused the connection. Nothing more was sent.');
                    return ['more' => false, 'delay' => 0];
                }
                if ($out === 'stop') break;
            }
            $left = DB::table('hr_adp_send_rows')->where('send_id', $sendId)->whereIn('status', ['pending', 'sending'])->count();
            if ($left) {
                $wait = DB::table('hr_adp_send_rows')->where('send_id', $sendId)->where('status', 'pending')->min('next_try_at');

                return ['more' => true, 'delay' => $wait ? max(2, strtotime((string) $wait) - time()) : 2];
            }
            self::finish($sendId);

            return ['more' => false, 'delay' => 0];
        } finally {
            $lock->release();
        }
    }

    /** The checks again, just before sending: rows that no longer pass are held back with the reason. */
    private static function recheck(object $send): void
    {
        $aid = (int) $send->agency_id;
        $rows = DB::table('hr_adp_send_rows')->where('send_id', $send->id)->where('status', 'pending')->get();
        $m = HrAdpApi::match($aid, $rows->pluck('user_id')->map(fn ($v) => (int) $v)->all());
        $byUser = [];
        foreach ($m['rows'] as $r) $byUser[$r['user_id']] = $r;
        foreach ($rows as $row) {
            $w = $byUser[(int) $row->user_id]['worker'] ?? null;
            $why = ! $w ? 'No longer matched to an ADP worker.'
                : (! $w['active'] ? 'Terminated or inactive in ADP.'
                : ($w['associate_oid'] !== $row->associate_oid ? 'Matched to a different ADP worker since the check.'
                : ($w['company_code'] && $w['company_code'] !== $row->company_code ? 'ADP now pays this person under company ' . $w['company_code'] . '.'
                : ($w['file_number'] !== $row->file_number ? 'ADP now has File # ' . $w['file_number'] . ' for this person.' : null))));
            if ($why) DB::table('hr_adp_send_rows')->where('id', $row->id)->where('status', 'pending')->update(['status' => 'held', 'adp_message' => 'Not sent: ' . $why, 'updated_at' => now()]);
        }
    }

    private static function stopAll(object $send, string $why): void
    {
        DB::table('hr_adp_send_rows')->where('send_id', $send->id)->where('status', 'pending')->update(['status' => 'held', 'adp_message' => 'Not sent: ' . mb_substr($why, 0, 400), 'updated_at' => now()]);
        DB::table('hr_adp_sends')->where('id', $send->id)->update(['message' => mb_substr($why, 0, 300), 'updated_at' => now()]);
        self::finish((int) $send->id);
    }

    /** Is there already an accepted row in this company's batch (so this one appends)? */
    private static function batchExists(object $row): bool
    {
        return DB::table('hr_adp_send_rows')->where('agency_id', $row->agency_id)->where('company_code', $row->company_code)->where('batch_id', $row->batch_id)
            ->where('status', 'accepted')->exists();
    }

    private static function log(object $row, array $entry): string
    {
        $log = json_decode((string) $row->attempt_log, true) ?: [];
        $log[] = $entry + ['at' => now()->toIso8601String()];

        return json_encode(array_slice($log, -12));
    }

    /** Post one row. @return string 'done' | 'stop' (wait, then go on) | 'fatal' (stop the whole send: credentials, certificate, permission) */
    private static function postRow(object $conn, object $row, string $currency): string
    {
        $mod = self::batchExists($row) ? 'Append' : 'Add';
        $req = (string) Str::uuid();
        // Claim it: only a still-pending row with the hash we recorded is ever posted.
        $claimed = DB::table('hr_adp_send_rows')->where('id', $row->id)->where('status', 'pending')->where('payload_hash', $row->payload_hash)
            ->update(['status' => 'sending', 'request_id' => $req, 'modification' => $mod, 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
        if (! $claimed) return 'done';
        $row = DB::table('hr_adp_send_rows')->where('id', $row->id)->first();
        $body = self::payload($row, $mod, $currency);
        $set = function (array $u, array $entry) use ($row) {
            DB::table('hr_adp_send_rows')->where('id', $row->id)->update($u + ['attempt_log' => self::log($row, $entry), 'updated_at' => now()]);
        };
        try {
            $h = HrAdpApi::hosts($conn);
            $res = null;
            for ($i = 0; $i < 2; $i++) {
                $tok = HrAdpApi::token($conn, $i > 0);
                $res = HrAdpApi::http($conn, 45)->withToken($tok)->withHeaders(['X-Request-ID' => $req])   // [ASSUME] ADP ignores this header; we keep it for our logs
                    ->post($h['api'] . HrAdpApi::PAYDATA_PATH, $body);
                if ($res->status() !== 401) break;
            }
        } catch (ConnectionException $e) {
            $n = HrAdpApi::curlErrno($e);
            $f = HrAdpApi::fromConnection($e, 'paydata');
            if (in_array($n, [28, 52, 55, 56], true)) {   // the request may have reached ADP: never again by itself
                $set(['status' => 'unknown', 'adp_message' => $f->getMessage() . ' It may or may not have reached ADP: check the batch in ADP, then mark it.'], ['request_id' => $req, 'outcome' => 'unknown', 'curl' => $n]);
                return 'done';
            }
            return self::later($row, $set, $req, $f->getMessage(), 'curl ' . $n, null);
        } catch (AdpFriendly $e) {   // token or configuration: nothing was posted
            if (in_array($e->kind, ['rate', 'server', 'network', 'timeout'], true)) return self::later($row, $set, $req, $e->getMessage(), 'token', null);
            $set(['status' => 'rejected', 'adp_message' => 'Not sent: ' . $e->getMessage()], ['request_id' => $req, 'outcome' => 'not_sent', 'kind' => $e->kind]);
            return in_array($e->kind, ['credentials', 'certificate', 'config', 'permission'], true) ? 'fatal' : 'done';
        }
        $s = $res->status();
        if ($s >= 200 && $s < 300) {
            $set(['status' => 'accepted', 'http_status' => $s, 'adp_message' => $s === 202 ? 'Accepted by ADP for processing.' : 'Accepted by ADP.', 'sent_at' => now()], ['request_id' => $req, 'http' => $s, 'outcome' => 'accepted', 'mod' => $mod]);
            return 'done';
        }
        if (in_array($s, [429, 500, 502, 503], true)) {
            $ra = (int) ($res->header('Retry-After') ?: 0);
            return self::later($row, $set, $req, HrAdpApi::fromResponse($res, 'paydata')->getMessage(), 'http ' . $s, $ra ?: null);
        }
        if ($s === 504) {
            $set(['status' => 'unknown', 'http_status' => $s, 'adp_message' => 'ADP timed out while taking this person, so it may or may not be in the batch. Check the batch in ADP, then mark it.'], ['request_id' => $req, 'http' => $s, 'outcome' => 'unknown']);
            return 'done';
        }
        $f = HrAdpApi::fromResponse($res, 'paydata');
        $set(['status' => 'rejected', 'http_status' => $s, 'adp_message' => mb_substr($f->getMessage(), 0, 600)], ['request_id' => $req, 'http' => $s, 'outcome' => 'rejected']);

        return in_array($s, [401, 403, 404], true) ? 'fatal' : 'done';
    }

    /** ADP clearly did not take it: back to pending with a backoff, or rejected ("not sent") after the last try. */
    private static function later(object $row, callable $set, string $req, string $why, string $what, ?int $retryAfter): string
    {
        $n = (int) $row->attempts;
        if ($n >= self::MAX_TRIES) {
            $set(['status' => 'rejected', 'adp_message' => 'Not sent after ' . $n . ' tries: ' . $why], ['request_id' => $req, 'outcome' => 'gave_up', 'why' => $what]);
            return 'done';
        }
        $wait = $retryAfter ? min(600, max(1, $retryAfter)) : min(300, 10 * (2 ** max(0, $n - 1)));
        $set(['status' => 'pending', 'next_try_at' => now()->addSeconds($wait), 'adp_message' => 'Trying again: ' . $why], ['request_id' => $req, 'outcome' => 'retry', 'why' => $what, 'wait' => $wait]);

        return 'stop';
    }

    /** Count, close and tell (sender's bell; an automatic send tells the admins). */
    public static function finish(int $sendId): void
    {
        $send = DB::table('hr_adp_sends')->where('id', $sendId)->first();
        if (! $send || in_array($send->status, ['done', 'partial', 'failed'], true)) return;
        $c = DB::table('hr_adp_send_rows')->where('send_id', $sendId)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $acc = (int) ($c['accepted'] ?? 0);
        $rej = (int) ($c['rejected'] ?? 0);
        $unk = (int) ($c['unknown'] ?? 0);
        $held = (int) ($c['held'] ?? 0);
        $status = $acc === (int) $send->total_rows ? 'done' : ($acc > 0 || $unk > 0 ? 'partial' : 'failed');
        DB::table('hr_adp_sends')->where('id', $sendId)->update(['status' => $status, 'accepted' => $acc, 'rejected' => $rej, 'unknown' => $unk, 'held' => $held,
            'finished_at' => now(), 'updated_at' => now()]);
        $aid = (int) $send->agency_id;
        $ids = DB::table('hr_adp_send_rows')->where('send_id', $sendId)->whereNotNull('request_id')->pluck('request_id')->all();
        Audit::write(['user_id' => $send->created_by_id, 'agency_id' => $aid, 'action' => 'hr.adp.api_sent', 'entity_type' => 'hr_adp_send', 'entity_id' => $sendId,
            'payload' => json_encode(['period' => $send->period_from . ' to ' . $send->period_to, 'batch_id' => $send->batch_id, 'kind' => $send->kind, 'auto' => (bool) $send->auto,
                'rows' => (int) $send->total_rows, 'accepted' => $acc, 'rejected' => $rej, 'unknown' => $unk, 'held' => $held, 'totals' => json_decode((string) $send->totals, true),
                'request_ids' => array_slice($ids, 0, 400), 'export_id' => $send->export_id])]);
        $tz = AgencyTime::tz($aid);
        $period = AgencyTime::fmt($send->period_from, $tz, 'M j') . ' – ' . AgencyTime::fmt($send->period_to, $tz, 'M j, Y');
        $title = $status === 'done' ? 'Hours sent to ADP: all ' . $acc . ' accepted' : 'Hours sent to ADP: ' . $acc . ' of ' . $send->total_rows . ' accepted';
        $body = $period . ($rej + $held ? ' · ' . ($rej + $held) . ' not sent' : '') . ($unk ? ' · ' . $unk . ' to check in ADP' : '') . '. Batch ' . $send->batch_id . '.';
        if (TestAgency::isAgency($aid)) { TestAgency::note('hr_adp', ['send' => $sendId, 'title' => $title]); return; }
        if ($send->auto) {
            HrAdpApi::tellAdmins($aid, $title . ' (sent automatically)', $body, ['subject' => $title, 'heading' => 'Hours sent to ADP automatically',
                'lines' => [htmlspecialchars($body), 'Open the send to see each person\'s result' . ($rej + $held + $unk ? ' and fix what was not sent' : '') . '.']]);
        } elseif ($send->created_by_id) {
            Notify::write(['agency_id' => $aid, 'user_id' => (int) $send->created_by_id, 'type' => 'hr_adp', 'title' => $title, 'body' => $body,
                'data' => json_encode(['hash' => 'hr-payroll?tab=adp']), 'created_at' => now()]);
        }
    }

    // ── after a send ────────────────────────────────────────────────────────

    /** "Fix and resend rejected rows only": the people ADP refused (or we held back), rebuilt from today's data. */
    public static function resendRejected(int $aid, int $sendId, int $actor, string $sendKey): object
    {
        $send = DB::table('hr_adp_sends')->where('id', $sendId)->where('agency_id', $aid)->first();
        if (! $send) throw new \RuntimeException('That send was not found.');
        if (in_array($send->status, ['queued', 'running'], true)) throw new \RuntimeException('Wait for this send to finish first.');
        $users = DB::table('hr_adp_send_rows')->where('send_id', $sendId)->whereIn('status', ['rejected', 'held'])->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        // Never anyone ADP accepted (in any send of this period) or still unknown.
        $done = DB::table('hr_adp_send_rows as r')->join('hr_adp_sends as s', 's.id', '=', 'r.send_id')->where('s.agency_id', $aid)
            ->where('s.period_from', $send->period_from)->where('s.period_to', $send->period_to)->whereIn('r.status', ['accepted', 'unknown', 'pending', 'sending'])
            ->pluck('r.user_id')->map(fn ($v) => (int) $v)->all();
        $users = array_values(array_diff($users, $done));
        if (! $users) throw new \RuntimeException('There is nobody left to resend from this send.');

        return self::create($aid, $actor, substr((string) $send->period_from, 0, 10), substr((string) $send->period_to, 0, 10), [], $sendKey, (int) $send->export_id, false, $users, $sendId);
    }

    /** An admin checked ADP for an "unknown" row: it is there (accepted) or it is not (rejected, so it can be resent). */
    public static function resolve(int $aid, int $rowId, bool $arrived, int $actor): object
    {
        $row = DB::table('hr_adp_send_rows')->where('id', $rowId)->where('agency_id', $aid)->first();
        if (! $row) throw new \RuntimeException('That row was not found.');
        if ($row->status !== 'unknown') throw new \RuntimeException('Only a row whose outcome is unknown can be marked.');
        DB::table('hr_adp_send_rows')->where('id', $rowId)->update(['status' => $arrived ? 'accepted' : 'rejected', 'resolved_by_id' => $actor,
            'adp_message' => $arrived ? 'Marked as in ADP by an admin who checked the batch.' : 'Marked as not in ADP by an admin who checked the batch; it can be resent.',
            'sent_at' => $arrived ? ($row->sent_at ?? now()) : null, 'updated_at' => now()]);
        $c = DB::table('hr_adp_send_rows')->where('send_id', $row->send_id)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
        $send = DB::table('hr_adp_sends')->where('id', $row->send_id)->first();
        $acc = (int) ($c['accepted'] ?? 0);
        DB::table('hr_adp_sends')->where('id', $row->send_id)->update(['accepted' => $acc, 'rejected' => (int) ($c['rejected'] ?? 0), 'unknown' => (int) ($c['unknown'] ?? 0),
            'status' => $acc === (int) $send->total_rows ? 'done' : ($acc > 0 || ($c['unknown'] ?? 0) ? 'partial' : 'failed'), 'updated_at' => now()]);

        return DB::table('hr_adp_send_rows')->where('id', $rowId)->first();
    }

    // ── screen shapes ───────────────────────────────────────────────────────

    public static function shape(object $s, array $names = [], ?array $onlyUsers = null): array
    {
        $out = ['id' => (int) $s->id, 'from' => substr((string) $s->period_from, 0, 10), 'to' => substr((string) $s->period_to, 0, 10), 'batch_id' => $s->batch_id,
            'kind' => $s->kind, 'parent_send_id' => $s->parent_send_id ? (int) $s->parent_send_id : null, 'status' => $s->status, 'auto' => (bool) $s->auto,
            'total' => (int) $s->total_rows, 'accepted' => (int) $s->accepted, 'rejected' => (int) $s->rejected, 'unknown' => (int) $s->unknown, 'held' => (int) $s->held,
            'totals' => json_decode((string) $s->totals, true) ?: [], 'message' => $s->message, 'export_id' => $s->export_id ? (int) $s->export_id : null,
            'by' => $s->auto ? 'Automatic' : ($names[(int) $s->created_by_id] ?? ''), 'at' => (string) $s->created_at, 'finished_at' => $s->finished_at];
        if (in_array($s->status, ['queued', 'running'], true)) {
            $c = DB::table('hr_adp_send_rows')->where('send_id', $s->id)->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
            $out['progress'] = ['done' => (int) $s->total_rows - (int) ($c['pending'] ?? 0) - (int) ($c['sending'] ?? 0), 'of' => (int) $s->total_rows] + array_map('intval', $c);
        }
        if ($onlyUsers !== null) {   // a director: only their centres' people
            $c = DB::table('hr_adp_send_rows')->where('send_id', $s->id)->whereIn('user_id', $onlyUsers ?: [0])->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status')->all();
            $out['total'] = array_sum($c);
            foreach (['accepted', 'rejected', 'unknown', 'held'] as $k) $out[$k] = (int) ($c[$k] ?? 0);
            unset($out['totals']);
        }

        return $out;
    }

    public static function rowsOf(int $sendId, ?array $onlyUsers = null): array
    {
        return DB::table('hr_adp_send_rows')->where('send_id', $sendId)->when($onlyUsers !== null, fn ($q) => $q->whereIn('user_id', $onlyUsers ?: [0]))->orderBy('name')->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'name' => $r->name, 'company_code' => $r->company_code, 'file_number' => $r->file_number,
                'lines' => json_decode((string) $r->lines, true) ?: [], 'status' => $r->status, 'message' => $r->adp_message, 'attempts' => (int) $r->attempts,
                'request_id' => $r->request_id, 'modification' => $r->modification, 'http' => $r->http_status, 'sent_at' => $r->sent_at])->all();
    }

    // ── automatic send (hr:adp-auto) ────────────────────────────────────────

    /** Does a locked span look like one whole pay period for this frequency? */
    public static function fitsFrequency(string $from, string $to, string $freq): bool
    {
        $d = (int) round((strtotime($to) - strtotime($from)) / 86400) + 1;

        return match ($freq) { 'weekly' => $d === 7, 'biweekly' => $d === 14, 'semimonthly' => $d >= 13 && $d <= 16, 'monthly' => $d >= 28 && $d <= 31, default => false };
    }

    /**
     * "Send automatically when a period is locked" (OFF by default). For each newly locked whole pay period not
     * exported or sent yet: the full check; all clear -> send (as the system, audited, admins told); anything on the
     * fix-list -> NOT sent, admins get a bell and an e-mail with the count instead (once per period). A period still
     * waiting for another centre's lock is looked at again next hour (for 3 days, then the admins are told).
     * @return array lines for the console
     */
    public static function autoRun(int $aid, bool $dry = false): array
    {
        $out = [];
        $conn = HrAdpApi::row($aid);
        if (! $conn || ! $conn->auto_send || ! HrAdpApi::canSend($conn)) return $out;
        $s = HrAdp::settings($aid);
        if ($s['product'] === 'run') return $out;
        $centres = DB::table('centres')->where('agency_id', $aid)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $spans = DB::table('hr_timesheet_locks')->whereIn('centre_id', $centres ?: [0])->where('status', 'locked')->where('created_at', '>=', now()->subDays(21))
            ->selectRaw('DATE(period_start) a, DATE(period_end) b, MIN(created_at) first_lock')->groupBy('a', 'b')->orderBy('a')->get();
        foreach ($spans as $sp) {
            $from = (string) $sp->a;
            $to = (string) $sp->b;
            if (! self::fitsFrequency($from, $to, $s['pay_frequency'])) continue;
            if (DB::table('hr_adp_auto_log')->where('agency_id', $aid)->where('period_from', $from)->where('period_to', $to)->exists()) continue;
            if (HrAdp::previous($aid, $from, $to)->count()) continue;   // already exported or sent by someone
            $c = self::check($aid, $from, $to);
            if ($c['unlocked'] && strtotime((string) $sp->first_lock) > time() - 3 * 86400) { $out[] = "$from..$to waiting for other centres to lock"; continue; }
            if ($c['ready'] && $c['api']['ready']) {
                $out[] = "$from..$to ready: " . ($dry ? 'would send' : 'sending');
                if ($dry) continue;
                try {
                    $send = self::create($aid, null, $from, $to, [], 'auto-' . $from . '-' . $to, null, true);
                    DB::table('hr_adp_auto_log')->insertOrIgnore(['agency_id' => $aid, 'period_from' => $from, 'period_to' => $to, 'outcome' => 'sent', 'send_id' => $send->id, 'created_at' => now(), 'updated_at' => now()]);
                    Audit::write(['user_id' => null, 'agency_id' => $aid, 'action' => 'hr.adp.auto_send', 'entity_type' => 'hr_adp_send', 'entity_id' => (int) $send->id,
                        'payload' => json_encode(['period' => "$from to $to", 'rows' => (int) $send->total_rows])]);
                } catch (\RuntimeException $e) {
                    $out[] = "$from..$to not sent: " . $e->getMessage();
                }
                continue;
            }
            $n = $c['issues'] + $c['api']['issues'];
            $out[] = "$from..$to held: $n item(s) to fix";
            if ($dry) continue;
            DB::table('hr_adp_auto_log')->insertOrIgnore(['agency_id' => $aid, 'period_from' => $from, 'period_to' => $to, 'outcome' => 'held', 'message' => $n . ' item(s) to fix', 'created_at' => now(), 'updated_at' => now()]);
            $tz = AgencyTime::tz($aid);
            $period = AgencyTime::fmt($from, $tz, 'M j') . ' – ' . AgencyTime::fmt($to, $tz, 'M j, Y');
            HrAdpApi::tellAdmins($aid, 'Hours for ' . $period . ' were NOT sent to ADP', $n . ' item(s) need fixing first. Open ADP export, check the period and send it yourself.', [
                'subject' => 'Hours for ' . $period . ' were not sent to ADP', 'heading' => 'Not sent to ADP: please check',
                'lines' => ['The pay period <b>' . htmlspecialchars($period) . '</b> was locked, but KiddieTrac did not send it to ADP Workforce Now&reg; automatically because <b>' . $n . ' item(s)</b> need fixing first.',
                    'Open ADP export, choose this period and check it: the list shows exactly what to fix. Then send it from there.']]);
            Audit::write(['user_id' => null, 'agency_id' => $aid, 'action' => 'hr.adp.auto_held', 'entity_type' => 'agency', 'entity_id' => $aid,
                'payload' => json_encode(['period' => "$from to $to", 'items' => $n])]);
        }

        return $out;
    }
}
