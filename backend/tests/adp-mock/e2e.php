<?php
/*
 * ADP phase B end-to-end test against the LOCAL mock ADP (TEST ONLY). Agency 6 (test agency) only, everything inside
 * one database transaction that is ROLLED BACK at the end; files written to storage are deleted; nothing is e-mailed
 * (test agencies send nothing). The mock listens on 127.0.0.1 with its own test CA.
 *   php8.3 e2e.php <backend-dir> <mock-run-dir> <port>
 */
$B = $argv[1]; $D = $argv[2]; $PORT = (int) $argv[3];
require $B . '/vendor/autoload.php';
$app = require $B . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\HrAdp;
use App\Support\HrAdpApi;
use App\Support\HrAdpSend;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

$AID = 6; $ACTOR = 1424;
$FROM = '2026-11-09'; $TO = '2026-11-22';
$out = [];
$ok = function (string $name, bool $pass, $detail = null) use (&$out) {
    $out[] = ($pass ? 'PASS ' : 'FAIL ') . $name . ($detail !== null ? '  ' . (is_string($detail) ? $detail : json_encode($detail, JSON_UNESCAPED_SLASHES)) : '');
    echo end($out), "\n";
};
$cfgPath = $D . '/config.json';
$writeCfg = fn (array $c) => file_put_contents($cfgPath, json_encode($c, JSON_PRETTY_PRINT));
$state = fn () => json_decode((string) @file_get_contents($D . '/state.json'), true) ?: [];
$files0 = Storage::disk('local')->allFiles('hr-adp/' . $AID);
if (! \App\Support\TestAgency::isAgency($AID)) { echo "agency $AID is not a test agency: stop\n"; exit(1); }

DB::statement('SET SESSION wait_timeout = 900');   // the server's 30 s idle limit would drop the test's open transaction during ADP waits
DB::beginTransaction();
try {
    // ── data: settings, locks, File #s ───────────────────────────────────
    $set = json_decode((string) DB::table('agencies')->where('id', $AID)->value('settings'), true) ?: [];
    $set['hr_adp'] = array_merge($set['hr_adp'] ?? [], ['product' => 'wfn_ca', 'company_code' => 'K6T', 'pay_frequency' => 'biweekly', 'batch_pattern' => '{YY}{MM}{DD}']);
    DB::table('agencies')->where('id', $AID)->update(['settings' => json_encode($set)]);
    $centres = DB::table('centres')->where('agency_id', $AID)->pluck('id')->all();
    foreach ([[$FROM, $TO], ['2026-10-26', '2026-11-08']] as [$a, $b]) foreach ($centres as $c) DB::table('hr_timesheet_locks')->insert(['agency_id' => $AID, 'centre_id' => $c, 'period_start' => $a, 'period_end' => $b, 'status' => 'locked', 'approved_by_id' => $ACTOR, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $b0 = HrAdp::build($AID, $FROM, $TO);
    $ids = array_column($b0['people'], 'user_id');
    foreach ($ids as $uid) DB::table('hr_adp_numbers')->updateOrInsert(['agency_id' => $AID, 'user_id' => $uid], ['file_number' => (string) (500000 + $uid), 'updated_at' => now(), 'created_at' => now()]);
    $b1 = HrAdp::build($AID, $FROM, $TO);
    $skips = [];
    foreach ($b1['people'] as $p) if ($p['problems']) $skips[$p['user_id']] = 'e2e: ' . $p['problems'][0]['kind'];
    $in = array_values(array_filter($b1['people'], fn ($p) => ! isset($skips[$p['user_id']])));
    $ok('phase A build for a locked period', count($in) >= 8, ['people' => count($b1['people']), 'clean' => count($in), 'skipped_for_phaseA_problems' => count($skips)]);
    [$pSug, $pRej, $pRate, $pFlaky, $pSlow, $pTerm, $pCo, $pZero] = array_slice($in, 0, 8);
    $rest = array_slice($in, 8);
    $f = fn ($p) => (string) (500000 + $p['user_id']);
    // the suggestion person: no File # in KiddieTrac, same name + e-mail in ADP
    DB::table('hr_adp_numbers')->where('agency_id', $AID)->where('user_id', $pSug['user_id'])->update(['file_number' => null]);
    $sugUser = DB::table('users')->where('id', $pSug['user_id'])->first(['first_name', 'last_name', 'email']);
    $worker = function ($uid, $file, $co = 'K6T', $status = 'Active', $as = 'A', $given = null, $family = null, $email = null) {
        return ['associateOID' => 'G3MOCK' . $uid, 'workerID' => ['idValue' => 'W' . $uid],
            'person' => ['legalName' => ['givenName' => $given ?? 'Mock', 'familyName1' => $family ?? ('Worker ' . $uid)], 'birthDate' => '1990-01-01',
                'governmentIDs' => [['idValue' => 'XXX-XX-1234', 'nameCode' => ['codeValue' => 'SIN']]], 'communication' => ['emails' => $email ? [['emailUri' => $email]] : []]],
            'workerStatus' => ['statusCode' => ['codeValue' => $status]],
            'workAssignments' => [['primaryIndicator' => true, 'payrollFileNumber' => $file, 'payrollGroupCode' => $co, 'assignmentStatus' => ['statusCode' => ['codeValue' => $as]]]]];
    };
    $workers = [
        $worker($pSug['user_id'], '777001', 'K6T', 'Active', 'A', $sugUser->first_name, $sugUser->last_name, strtoupper((string) $sugUser->email)),
        $worker($pRej['user_id'], $f($pRej)), $worker($pRate['user_id'], $f($pRate)), $worker($pFlaky['user_id'], $f($pFlaky)), $worker($pSlow['user_id'], $f($pSlow)),
        $worker($pTerm['user_id'], $f($pTerm), 'K6T', 'Terminated', 'T'), $worker($pCo['user_id'], $f($pCo), 'ZZ9'),
        $worker($pZero['user_id'], '0' . $f($pZero)),                   // leading-zero File # in ADP
        $worker(999001, '888001'), $worker(999002, '888002', 'K6T', 'Terminated', 'T'),   // in ADP only (one active, one terminated)
    ];
    foreach ($rest as $p) $workers[] = $worker($p['user_id'], $f($p));
    $cfg = ['client_id' => 'mock-client-id-6', 'client_secret' => 'mock-secret-' . bin2hex(random_bytes(6)), 'company_codes' => ['K6T', 'ZZ9'],
        'earning_codes' => ['R', 'O'], 'coded_codes' => ['V', 'S', 'E3'], 'workers' => $workers,
        'reject_files' => [$f($pRej)], 'rate_files' => [$f($pRate)], 'flaky_files' => [$f($pFlaky)], 'slow_files' => [$f($pSlow)]];
    $writeCfg($cfg);

    // ── 1. connection: settings, CSR, certificate from the CSR, tests ────
    HrAdpApi::saveSettings($AID, ['environment' => 'sandbox', 'region' => 'ca', 'client_id' => $cfg['client_id'], 'client_secret' => 'wrong-secret', 'reg_code' => 'R', 'ot_code' => 'O', 'auto_send' => false], $ACTOR);
    DB::table('agency_adp_api')->where('agency_id', $AID)->update(['test_base' => 'https://127.0.0.1:' . $PORT]);
    $raw = DB::table('agency_adp_api')->where('agency_id', $AID)->first();
    $ok('secrets stored encrypted (no plain client ID/secret in the row)', ! str_contains(json_encode($raw), $cfg['client_id']) && ! str_contains(json_encode($raw), 'wrong-secret'));
    $st = HrAdpApi::state($AID);
    $ok('state() never returns secrets', ! str_contains(json_encode($st), $cfg['client_id']) && ! str_contains(json_encode($st), 'wrong-secret'), ['client_id_masked' => $st['client_id_masked']]);
    $csr = HrAdpApi::makeCsr($AID, $ACTOR);
    $ok('CSR made (key kept on the server, encrypted)', str_contains($csr, 'BEGIN CERTIFICATE REQUEST') && ! str_contains((string) DB::table('agency_adp_api')->where('agency_id', $AID)->value('private_key'), 'PRIVATE KEY'));
    $ok('state() shows has_key but no key', HrAdpApi::state($AID)['has_key'] && ! str_contains(json_encode(HrAdpApi::state($AID)), 'PRIVATE'));
    file_put_contents($D . '/kt.csr', $csr);
    shell_exec('sh ' . escapeshellarg($D . '/sign.sh') . ' ' . escapeshellarg($D) . ' ' . escapeshellarg($D . '/kt.csr') . ' ' . escapeshellarg($D . '/kt.crt'));
    $info = HrAdpApi::saveCertificate($AID, (string) file_get_contents($D . '/kt.crt'), null, $ACTOR);
    $ok('certificate issued for the CSR accepted (matches the kept key)', ($info['source'] ?? '') === 'csr', ['not_after' => $info['not_after'] ?? null]);
    $t = HrAdpApi::test($AID, $ACTOR);
    $ok('test with a wrong client secret fails, friendly', ! $t['ok'] && str_contains($t['message'], 'client ID and secret'), $t['message']);
    $ok('cannot send after a failed test', ! HrAdpApi::canSend(HrAdpApi::row($AID)));
    HrAdpApi::saveSettings($AID, ['environment' => 'sandbox', 'region' => 'ca', 'client_secret' => $cfg['client_secret'], 'reg_code' => 'R', 'ot_code' => 'O', 'auto_send' => false], $ACTOR);
    $t = HrAdpApi::test($AID, $ACTOR);
    $ok('test with the right secret passes (token over mTLS + one worker read)', $t['ok'], $t['message']);
    $ok('connected => can send', HrAdpApi::canSend(HrAdpApi::row($AID)));
    // a certificate the mock CA never issued
    shell_exec('cd ' . escapeshellarg($D) . ' && openssl req -x509 -newkey rsa:2048 -nodes -keyout other.key -out other.pem -days 30 -subj "/CN=not-from-adp" 2>/dev/null');
    HrAdpApi::saveCertificate($AID, (string) file_get_contents($D . '/other.pem'), (string) file_get_contents($D . '/other.key'), $ACTOR);
    $ok('a new certificate drops the connection until re-tested', ! HrAdpApi::canSend(HrAdpApi::row($AID)));
    $t = HrAdpApi::test($AID, $ACTOR);
    $ok('test with a certificate ADP never issued fails, friendly', ! $t['ok'] && ! str_contains($t['message'], 'cURL'), $t['message']);
    try { HrAdpApi::saveCertificate($AID, (string) file_get_contents($D . '/kt.crt'), (string) file_get_contents($D . '/other.key'), $ACTOR); $ok('certificate with a key that does not match it is refused', false); }
    catch (\RuntimeException $e) { $ok('certificate with a key that does not match it is refused', true, $e->getMessage()); }
    // back to the CSR route
    $csr = HrAdpApi::makeCsr($AID, $ACTOR);
    file_put_contents($D . '/kt.csr', $csr);
    shell_exec('sh ' . escapeshellarg($D . '/sign.sh') . ' ' . escapeshellarg($D) . ' ' . escapeshellarg($D . '/kt.csr') . ' ' . escapeshellarg($D . '/kt.crt'));
    HrAdpApi::saveCertificate($AID, (string) file_get_contents($D . '/kt.crt'), null, $ACTOR);
    $t = HrAdpApi::test($AID, $ACTOR);
    $ok('new CSR + certificate, test passes again', $t['ok'], $t['message']);
    // a client ID change needs a new test
    HrAdpApi::saveSettings($AID, ['environment' => 'sandbox', 'region' => 'ca', 'client_id' => 'mock-client-id-6 ', 'reg_code' => 'R', 'ot_code' => 'O', 'auto_send' => false], $ACTOR);
    $r = HrAdpApi::row($AID);
    $same = HrAdpApi::canSend($r);
    HrAdpApi::saveSettings($AID, ['environment' => 'sandbox', 'region' => 'ca', 'client_id' => 'another-id', 'reg_code' => 'R', 'ot_code' => 'O', 'auto_send' => false], $ACTOR);
    $ok('changing the client ID needs a new test', ! HrAdpApi::canSend(HrAdpApi::row($AID)), ['same_id_kept_connection' => $same]);
    HrAdpApi::saveSettings($AID, ['environment' => 'sandbox', 'region' => 'ca', 'client_id' => $cfg['client_id'], 'reg_code' => 'R', 'ot_code' => 'O', 'auto_send' => false], $ACTOR);
    $t = HrAdpApi::test($AID, $ACTOR);
    $ok('re-test passes', $t['ok']);

    // ── 2. workers + matching ────────────────────────────────────────────
    $n = HrAdpApi::pullWorkers($AID);
    $s = $state();
    $pages = array_values(array_filter($s['requests'] ?? [], fn ($q) => $q['what'] === 'workers'));
    $ok('worker list read (paged)', $n === count(array_unique(array_column($workers, 'associateOID'))), ['workers' => $n, 'page_calls_this_pull' => count(array_filter($pages, fn ($q) => $q['top'] == 100))]);
    $cols = array_keys((array) DB::table('hr_adp_workers')->where('agency_id', $AID)->first());
    $dump = json_encode(DB::table('hr_adp_workers')->where('agency_id', $AID)->get());
    $ok('only the needed worker fields are kept (no birth date, SIN, plain e-mail)', ! str_contains($dump, '1990-01-01') && ! str_contains($dump, 'XXX-XX') && ! str_contains($dump, '@'), $cols);
    $m = HrAdpApi::match($AID, $ids);
    $by = []; foreach ($m['rows'] as $r) $by[$r['user_id']] = $r;
    $ok('matched by File #', ($by[$pRate['user_id']]['how'] ?? null) === 'file_number');
    $ok('exact name + e-mail gives a SUGGESTION only (not linked)', $by[$pSug['user_id']]['worker'] === null && ($by[$pSug['user_id']]['suggestion']['associate_oid'] ?? '') === 'G3MOCK' . $pSug['user_id']);
    $ok('terminated in ADP but active here listed', in_array($pTerm['user_id'], array_column($m['terminated'], 'user_id'), true));
    $ok('company code mismatch flagged', in_array('company', array_column($by[$pCo['user_id']]['problems'], 'kind'), true), $by[$pCo['user_id']]['problems'][0]['text'] ?? null);
    $ok('leading-zero File # hint', str_contains(json_encode($by[$pZero['user_id']]['problems']), 'leading zeros'), $by[$pZero['user_id']]['problems'][0]['text'] ?? null);
    $ok('in ADP, not in KiddieTrac (active only)', array_column($m['adp_only'], 'associate_oid') === ['G3MOCK999001'] || in_array('G3MOCK999001', array_column($m['adp_only'], 'associate_oid'), true) && ! in_array('G3MOCK999002', array_column($m['adp_only'], 'associate_oid'), true), array_column($m['adp_only'], 'name'));
    $ok('in KiddieTrac, not in ADP', count($m['kt_only']) >= 2, count($m['kt_only']));
    // the admin confirms the suggestion (what PUT /hr/adp/workers/{id}/link does)
    DB::table('hr_adp_numbers')->where('agency_id', $AID)->where('user_id', $pSug['user_id'])->update(['associate_oid' => 'G3MOCK' . $pSug['user_id'], 'file_number' => '777001', 'linked_by_id' => $ACTOR, 'linked_at' => now()]);
    $m = HrAdpApi::match($AID, [$pSug['user_id']]);
    $ok('after the admin confirms: linked', $m['rows'][0]['how'] === 'confirmed');

    // ── 3. strict checks ─────────────────────────────────────────────────
    $c = HrAdpSend::check($AID, $FROM, $TO, $skips);
    $kinds = []; foreach ($c['api']['people'] as $uid => $qs) foreach ($qs as $q) $kinds[$uid][] = $q['kind'];
    $ok('check: terminated worker held back', in_array('terminated', $kinds[$pTerm['user_id']] ?? [], true));
    $ok('check: company code must match ADP', in_array('company', $kinds[$pCo['user_id']] ?? [], true));
    $ok('check: unmatched person held back', in_array('unmatched', $kinds[$pZero['user_id']] ?? [], true));
    $ok('check: not ready while anything is listed', ! $c['api']['ready']);
    try { HrAdpSend::create($AID, $ACTOR, $FROM, $TO, $skips, 'e2e-notready', null); $ok('send refused while the fix-list is not empty', false); }
    catch (\RuntimeException $e) { $ok('send refused while the fix-list is not empty', true, $e->getMessage()); }
    foreach ([$pTerm, $pCo, $pZero] as $p) $skips[$p['user_id']] = 'e2e: fixed later';
    $c = HrAdpSend::check($AID, $FROM, $TO, $skips);
    $ok('check: ready after leaving them out', $c['api']['ready'], ['issues' => $c['api']['issues'], 'batch' => $c['batch_id']]);
    // hours bound
    $big = $c['people'][array_search($pRate['user_id'], array_column($c['people'], 'user_id'))];

    // ── 4. send ──────────────────────────────────────────────────────────
    $send = HrAdpSend::create($AID, $ACTOR, $FROM, $TO, $skips, 'e2e-send-0001', null);
    $again = HrAdpSend::create($AID, $ACTOR, $FROM, $TO, $skips, 'e2e-send-0001', null);
    $ok('double click = one send (same key)', (int) $again->id === (int) $send->id);
    $ok('export record made with channel api', DB::table('hr_adp_exports')->where('id', $send->export_id)->value('channel') === 'api');
    try { HrAdpSend::create($AID, $ACTOR, $FROM, $TO, $skips, 'e2e-send-0002', null); $ok('second send refused while one runs', false); }
    catch (\RuntimeException $e) { $ok('second send refused while one runs', true, $e->getMessage()); }
    $t0 = time(); $turns = 0;
    while (time() - $t0 < 400) {
        $turns++;
        $r = HrAdpSend::run((int) $send->id);
        if (! $r['more']) break;
        sleep(min(60, max(1, $r['delay'])));
    }
    $rows = collect(HrAdpSend::rowsOf((int) $send->id))->keyBy('user_id');
    $sd = DB::table('hr_adp_sends')->where('id', $send->id)->first();
    $ok('send finished', in_array($sd->status, ['done', 'partial'], true), ['status' => $sd->status, 'turns' => $turns, 'secs' => time() - $t0, 'accepted' => $sd->accepted, 'rejected' => $sd->rejected, 'unknown' => $sd->unknown, 'held' => $sd->held, 'rows' => $sd->total_rows]);
    $ok('rejected row shows ADP\'s reason in plain words', $rows[$pRej['user_id']]['status'] === 'rejected' && str_contains((string) $rows[$pRej['user_id']]['message'], 'ADP does not know File #'), $rows[$pRej['user_id']]['message']);
    $ok('429 retried with backoff, then accepted', $rows[$pRate['user_id']]['status'] === 'accepted' && $rows[$pRate['user_id']]['attempts'] === 2);
    $ok('503 retried, then accepted', $rows[$pFlaky['user_id']]['status'] === 'accepted' && $rows[$pFlaky['user_id']]['attempts'] === 2);
    $ok('timeout after sending = "check in ADP" (unknown), never re-posted', $rows[$pSlow['user_id']]['status'] === 'unknown' && $rows[$pSlow['user_id']]['attempts'] === 1, $rows[$pSlow['user_id']]['message']);
    $s = $state();
    $copies = []; foreach ($s['accepted'] ?? [] as $a) $copies[$a['key']] = ($copies[$a['key']] ?? 0) + 1;
    $ok('no person landed twice in ADP', max($copies ?: [0]) === 1, ['people_in_adp_batch' => count($copies)]);
    $mods = array_column($s['accepted'] ?? [], 'mod');
    $ok('first accepted request = Add, the rest = Append', ($mods[0] ?? '') === 'Add' && count(array_filter(array_slice($mods, 1), fn ($x) => $x !== 'Append')) === 0, array_count_values($mods));
    $acc = $s['accepted'][0]['inputs'] ?? [];
    $ok('payload shape (earningInputs R/O + coded hours)', isset($acc['earningInputs'][0]['earningCode']['codeValue']), $acc);
    $rids = DB::table('hr_adp_send_rows')->where('send_id', $send->id)->whereNotNull('request_id')->count();
    $ok('our request IDs kept on every row', $rids === (int) $sd->total_rows);
    $aud = DB::table('audit_logs')->where('agency_id', $AID)->where('action', 'hr.adp.api_sent')->where('entity_id', $send->id)->first();
    $ok('audit: who, period, counts, totals, batch, request IDs', $aud && str_contains((string) $aud->payload, 'request_ids') && str_contains((string) $aud->payload, $FROM), $aud ? mb_substr((string) $aud->payload, 0, 160) . '…' : null);

    // ── 5. after: repeat rule, resolve, resend rejected ──────────────────
    $ok('the period now counts as already sent (repeat needs confirmation)', HrAdp::previous($AID, $FROM, $TO)->count() >= 1);
    $u = DB::table('hr_adp_send_rows')->where('send_id', $send->id)->where('user_id', $pSlow['user_id'])->first();
    HrAdpSend::resolve($AID, (int) $u->id, true, $ACTOR);
    $ok('admin marks the unknown row as in ADP', DB::table('hr_adp_send_rows')->where('id', $u->id)->value('status') === 'accepted');
    $cfg['reject_files'] = []; $writeCfg($cfg);   // "fixed in ADP"
    try { HrAdpSend::resendRejected($AID, (int) $send->id, $ACTOR, 'e2e-resend-0001'); } catch (\RuntimeException $e) { echo 'resend: ', $e->getMessage(), "\n"; }
    $rs = DB::table('hr_adp_sends')->where('send_key', 'e2e-resend-0001')->first();
    $ok('resend = rejected rows only, same batch', $rs && (int) $rs->total_rows === 1 && $rs->batch_id === $send->batch_id && (int) DB::table('hr_adp_send_rows')->where('send_id', $rs->id)->value('user_id') === $pRej['user_id']);
    for ($i = 0; $i < 10; $i++) { $r = HrAdpSend::run((int) $rs->id); if (! $r['more']) break; sleep(max(1, min(20, $r['delay']))); }
    $rr = DB::table('hr_adp_send_rows')->where('send_id', $rs->id)->first();
    $ok('resent row accepted with Append into the same batch', $rr->status === 'accepted' && $rr->modification === 'Append');
    try { HrAdpSend::resendRejected($AID, (int) $send->id, $ACTOR, 'e2e-resend-0002'); $ok('nothing left to resend', false); }
    catch (\RuntimeException $e) { $ok('nothing left to resend (accepted never resent)', true, $e->getMessage()); }
    $s = $state(); $copies = []; foreach ($s['accepted'] ?? [] as $a) $copies[$a['key']] = ($copies[$a['key']] ?? 0) + 1;
    $ok('still nobody twice in ADP', max($copies) === 1);

    // ── 6. director view: only their people ──────────────────────────────
    $only = [$pRate['user_id'], $pRej['user_id']];
    $sh = HrAdpSend::shape(DB::table('hr_adp_sends')->where('id', $send->id)->first(), [], $only);
    $ok('director sees only their centres\' rows and no totals', $sh['total'] === 2 && ! isset($sh['totals']) && count(HrAdpSend::rowsOf((int) $send->id, $only)) === 2);

    // ── 7. automatic send (dry) and certificate warnings (dry) ───────────
    DB::table('agency_adp_api')->where('agency_id', $AID)->update(['auto_send' => 1]);
    $lines = HrAdpSend::autoRun($AID, true);
    $ok('auto send (dry): already-sent period skipped, other locked period checked', ! str_contains(implode(' ', $lines), $FROM . '..') && count($lines) >= 1, $lines);
    DB::table('agency_adp_api')->where('agency_id', $AID)->update(['cert_not_after' => now()->addDays(20)]);
    $w = HrAdpApi::warnExpiring($AID, true);
    $ok('certificate 30-day warning due (dry)', isset($w[$AID]) && str_starts_with($w[$AID], '30'), $w);
    DB::table('agency_adp_api')->where('agency_id', $AID)->update(['cert_not_after' => now()->addDays(5)]);
    $w = HrAdpApi::warnExpiring($AID, true);
    $ok('certificate 7-day warning due (dry)', isset($w[$AID]) && str_starts_with($w[$AID], '7'), $w);
    DB::table('agency_adp_api')->where('agency_id', $AID)->update(['cert_not_after' => now()->subDay()]);
    $ok('expired certificate = cannot send', ! HrAdpApi::canSend(HrAdpApi::row($AID)));

    // ── 8. a non-test agency can never use the mock; a test agency never reaches ADP ──
    $fake = (object) ['agency_id' => 1, 'test_base' => 'https://127.0.0.1:' . $PORT, 'environment' => 'sandbox'];
    try { HrAdpApi::hosts($fake); $ok('real agency refused the test server', false); } catch (\App\Support\AdpFriendly $e) { $ok('real agency refused the test server', true); }
    try { HrAdpApi::hosts((object) ['agency_id' => $AID, 'test_base' => null, 'environment' => 'production']); $ok('test agency never reaches real ADP', false); } catch (\App\Support\AdpFriendly $e) { $ok('test agency never reaches real ADP', true); }

    // ── 9. disconnect ────────────────────────────────────────────────────
    HrAdpApi::disconnect($AID, $ACTOR);
    $r = HrAdpApi::row($AID);
    $ok('disconnect wipes every secret and the worker cache', ! $r->client_id && ! $r->client_secret && ! $r->private_key && ! $r->certificate && ! $r->csr && $r->status === 'off' && DB::table('hr_adp_workers')->where('agency_id', $AID)->count() === 0);
} catch (\Throwable $e) {
    $ok('UNEXPECTED ' . get_class($e), false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    DB::rollBack();
    HrAdpApi::forgetToken($AID);
    foreach (array_diff(Storage::disk('local')->allFiles('hr-adp/' . $AID), $files0) as $p) Storage::disk('local')->delete($p);
    foreach (['config.json', 'kt.csr', 'kt.crt', 'other.key', 'other.pem'] as $x) @unlink($D . '/' . $x);
    echo "rolled back; ", count(array_filter($out, fn ($l) => str_starts_with($l, 'PASS'))), ' pass / ', count(array_filter($out, fn ($l) => str_starts_with($l, 'FAIL'))), " fail\n";
    echo 'left behind: sends=', DB::table('hr_adp_sends')->where('agency_id', $AID)->count(), ' api_rows=', DB::table('agency_adp_api')->where('agency_id', $AID)->count(), ' jobs=', DB::table('jobs')->where('payload', 'like', '%HrAdpSendRun%')->count(), "\n";
}
