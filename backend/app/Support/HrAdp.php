<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Payroll\PayRuns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * ADP EXPORT, PHASE A (2026-12-04, Anthony: "build phase A (ADP file export)"). HR add-on, agency admins.
 *
 * Turns a LOCKED pay period into a paydata file the agency imports into ADP:
 *  - Workforce Now (Canada or US): one "PRcccEPI.csv" per ADP company code (ccc = the 3-character code), columns
 *    Co Code, Batch ID, File #, Reg Hours, O/T Hours, Hours 3 Code, Hours 3 Amount, Hours 4 Code, Hours 4 Amount,
 *    Earnings 3 Code, Earnings 3 Amount. Two or more company codes = a .zip of the files.
 *  - RUN Powered by ADP: one timesheet CSV, a line per person per earnings code (the column headings are a setting,
 *    because RUN's own import template is downloaded from the client's RUN account and was not verified here).
 *
 * WHERE THE NUMBERS COME FROM (one source with the payroll engine and Exports > Payroll):
 *  - Regular hours: paid minutes of the period's clock-ins (PayRuns::hoursFor = HrTime timesheet rules: rounding,
 *    clipping to the shift, unpaid break), minus approved overtime-as-pay when "overtime is part of the clocked hours".
 *  - O/T hours: approved overtime requests with outcome "pay" worked in the period (hr_overtime_requests).
 *  - Leave hours: approved time off of a PAID leave type, the part that falls inside the period, in hours (a day =
 *    the type's hours per unit, else the agency's HR hours per day).
 *  - Reimbursements: approved claims dated in the period not yet paid by KiddieTrac payroll (hr_claims), in dollars.
 *
 * Refused unless every centre with clock-ins (or overtime) in the period has that whole period LOCKED (Approve & lock).
 * Never sent: SIN, pay rates, addresses. Every file is kept byte-for-byte (private disk) with its SHA-256.
 */
class HrAdp
{
    public const PRODUCTS = ['wfn_ca' => 'ADP Workforce Now (Canada)', 'wfn_us' => 'ADP Workforce Now (US)', 'run' => 'RUN Powered by ADP'];
    public const FREQUENCIES = ['weekly' => 'Weekly', 'biweekly' => 'Every two weeks', 'semimonthly' => 'Twice a month', 'monthly' => 'Monthly'];
    public const RUN_FIELDS = ['employee_id' => 'Employee ID', 'last_name' => 'Last Name', 'first_name' => 'First Name', 'code' => 'Earning Code', 'hours' => 'Hours', 'amount' => 'Amount'];
    public const DEFAULTS = [
        'product' => 'wfn_ca', 'company_code' => '', 'centre_codes' => [], 'pay_frequency' => 'biweekly', 'batch_pattern' => '{YY}{MM}{DD}',
        'codes' => ['reg' => 'REG', 'ot' => 'OT', 'claims' => '', 'leave' => []],
        'include_claims' => true, 'ot_in_clocked' => true, 'run_headers' => self::RUN_FIELDS,
    ];
    public const FILE_RX = '/^[A-Za-z0-9-]{1,12}$/';
    public const CODE_RX = '/^[A-Za-z0-9]{1,10}$/';
    public const EARN_RX = '/^[A-Za-z0-9 _\/-]{1,12}$/';

    public static function ready(): bool
    {
        static $r = null;

        return $r ??= Schema::hasTable('hr_adp_numbers') && Schema::hasTable('hr_adp_exports');
    }

    // ── Settings (agencies.settings.hr_adp) ─────────────────────────────────

    public static function settings(int $agencyId): array
    {
        $all = json_decode((string) DB::table('agencies')->where('id', $agencyId)->value('settings'), true);
        $raw = is_array($all['hr_adp'] ?? null) ? $all['hr_adp'] : [];
        $s = array_replace(self::DEFAULTS, array_intersect_key($raw, self::DEFAULTS));
        $s['product'] = isset(self::PRODUCTS[$s['product']]) ? $s['product'] : 'wfn_ca';
        $s['pay_frequency'] = isset(self::FREQUENCIES[$s['pay_frequency']]) ? $s['pay_frequency'] : 'biweekly';
        $s['company_code'] = self::code($s['company_code']);
        $cc = [];
        foreach ((array) $s['centre_codes'] as $cid => $c) if ((int) $cid > 0 && ($c = self::code($c)) !== '') $cc[(int) $cid] = $c;
        $s['centre_codes'] = $cc;
        $p = trim((string) $s['batch_pattern']);
        $s['batch_pattern'] = $p !== '' && mb_strlen($p) <= 40 ? $p : self::DEFAULTS['batch_pattern'];
        $codes = is_array($s['codes']) ? $s['codes'] : [];
        $leave = [];
        foreach ((array) ($codes['leave'] ?? []) as $tid => $c) if ((int) $tid > 0 && ($c = self::earn($c)) !== '') $leave[(int) $tid] = $c;
        $s['codes'] = ['reg' => self::earn($codes['reg'] ?? ''), 'ot' => self::earn($codes['ot'] ?? ''), 'claims' => self::earn($codes['claims'] ?? ''), 'leave' => $leave];
        $s['include_claims'] = (bool) $s['include_claims'];
        $s['ot_in_clocked'] = (bool) $s['ot_in_clocked'];
        $h = [];
        foreach (self::RUN_FIELDS as $k => $def) {
            $v = trim((string) (((array) $s['run_headers'])[$k] ?? ''));
            $h[$k] = $v !== '' ? mb_substr(preg_replace('/[\r\n",]+/', ' ', $v), 0, 40) : $def;
        }
        $s['run_headers'] = $h;

        return $s;
    }

    public static function saveSettings(int $agencyId, array $in): array
    {
        DB::transaction(function () use ($agencyId, $in) {
            $row = DB::table('agencies')->where('id', $agencyId)->lockForUpdate()->first(['settings']);
            $all = json_decode((string) ($row->settings ?? ''), true);
            $all = is_array($all) ? $all : [];
            $cur = is_array($all['hr_adp'] ?? null) ? $all['hr_adp'] : [];
            $all['hr_adp'] = array_replace($cur, array_intersect_key($in, self::DEFAULTS));
            DB::table('agencies')->where('id', $agencyId)->update(['settings' => json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        });

        return self::settings($agencyId);
    }

    public static function code($v): string
    {
        $v = strtoupper(trim((string) $v));

        return preg_match(self::CODE_RX, $v) ? $v : '';
    }

    public static function earn($v): string
    {
        $v = trim((string) $v);

        return preg_match(self::EARN_RX, $v) ? $v : '';
    }

    /** A suggested ADP earnings code for a leave type (shown, never saved until the admin saves it). */
    public static function suggest(string $name): string
    {
        $n = strtolower($name);
        foreach (['/vacat|annual|holiday pay/' => 'VAC', '/stat|public holiday|holiday/' => 'HOL', '/sick|illness/' => 'SCK', '/bereav/' => 'BRV',
            '/personal|family|emergency/' => 'PER', '/jury/' => 'JRY', '/lieu|toil|banked/' => 'LIEU'] as $rx => $c) {
            if (preg_match($rx, $n)) return $c;
        }

        return '';
    }

    // ── People's ADP numbers ────────────────────────────────────────────────

    /** @return array<int, object{file_number:?string, company_code:?string}> */
    public static function numbers(int $agencyId, array $userIds): array
    {
        if (! self::ready() || ! $userIds) return [];

        return DB::table('hr_adp_numbers')->where('agency_id', $agencyId)->whereIn('user_id', $userIds)->get(['user_id', 'file_number', 'company_code', 'updated_at'])
            ->keyBy(fn ($r) => (int) $r->user_id)->all();
    }

    /** Who else in this agency already has that File # (for the "already used" warning). */
    public static function fileTakenBy(int $agencyId, string $file, int $exceptUserId): ?int
    {
        $u = DB::table('hr_adp_numbers')->where('agency_id', $agencyId)->where('file_number', $file)->where('user_id', '!=', $exceptUserId)->value('user_id');

        return $u ? (int) $u : null;
    }

    // ── Building a period ───────────────────────────────────────────────────

    /** Batch ID from the pattern: {YYYY} {YY} {MM} {DD} (the period's last day), {N} (this period's export count, 1-9). */
    public static function batchId(string $pattern, string $to, int $seq): string
    {
        $t = strtotime($to);

        return strtr($pattern, ['{YYYY}' => date('Y', $t), '{YY}' => date('y', $t), '{MM}' => date('m', $t), '{DD}' => date('d', $t), '{N}' => (string) min(9, max(1, $seq))]);
    }

    public static function previous(int $agencyId, string $from, string $to)
    {
        return DB::table('hr_adp_exports')->where('agency_id', $agencyId)->where('period_from', '<=', $to)->where('period_to', '>=', $from)
            ->orderByDesc('id')->get(['id', 'product', 'period_from', 'period_to', 'file_name', 'created_by_id', 'created_at', 'people']);
    }

    /**
     * Everything the export screen shows before a file is made, and what the file is made from.
     * $skips = [user_id => reason] people left out on purpose (audited when the file is made).
     */
    public static function build(int $agencyId, string $from, string $to, array $skips = []): array
    {
        $s = self::settings($agencyId);
        $outsiders = AgencySignatories::outsiderIds();
        $centres = DB::table('centres')->where('agency_id', $agencyId)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(int) $id => (string) $n])->all();
        [$a, $b] = AgencyTime::spanRange($agencyId, $from, $to);
        $punchUsers = DB::table('time_punches')->whereIn('centre_id', array_keys($centres) ?: [0])->where('punched_in_at', '>=', $a)->where('punched_in_at', '<', $b)
            ->distinct()->pluck('user_id')->map(fn ($v) => (int) $v)->all();
        $hours = PayRuns::hoursFor($agencyId, array_keys($centres), $from, $to, $punchUsers);

        $ot = [];
        $otCentres = [];
        if (HrTime::ready()) {
            foreach (DB::table('hr_overtime_requests')->where('agency_id', $agencyId)->whereIn('status', ['approved', 'paid'])->where('outcome', 'pay')
                ->whereBetween('work_date', [$from, $to])->get(['user_id', 'centre_id', 'minutes']) as $o) {
                $ot[(int) $o->user_id] = ($ot[(int) $o->user_id] ?? 0) + (int) $o->minutes;
                if ($o->centre_id) $otCentres[(int) $o->centre_id] = true;
            }
        }

        // Paid leave inside the period, in hours, per person per leave type.
        $hr = HrLeave::settings($agencyId);
        $types = DB::table('hr_leave_types')->where('agency_id', $agencyId)->get()->keyBy(fn ($t) => (int) $t->id);
        $leave = [];
        foreach (DB::table('time_off_requests')->where('agency_id', $agencyId)->where('status', 'approved')
            ->where('start_at', '<=', $to . ' 23:59:59')->where('end_at', '>=', $from)->get() as $r) {
            $type = HrLeave::typeForRequest($r);
            if (! $type || ! (int) $type->paid) continue;
            $type = $types[(int) $type->id] ?? $type;
            $rs = substr((string) $r->start_at, 0, 10);
            $re = substr((string) $r->end_at, 0, 10);
            if ($re < $rs) $re = $rs;
            $all = (int) round((strtotime($re) - strtotime($rs)) / 86400) + 1;
            $in = (int) round((strtotime(min($re, $to)) - strtotime(max($rs, $from))) / 86400) + 1;
            if ($in <= 0) continue;
            $amt = HrLeave::amountFor($r, $type, $hr) * $in / max(1, $all);
            $hrs = ($type->unit ?? 'days') === 'hours' ? $amt : $amt * (float) ($type->hours_per_unit ?: $hr['hours_per_day']);
            if ($hrs <= 0) continue;
            $leave[(int) $r->user_id][(int) $type->id] = ($leave[(int) $r->user_id][(int) $type->id] ?? 0) + $hrs;
        }

        $claims = [];
        if ($s['include_claims'] && Schema::hasTable('hr_claims')) {
            $claims = DB::table('hr_claims')->where('agency_id', $agencyId)->where('status', 'approved')->whereNull('payroll_document_id')
                ->whereBetween('claim_date', [$from, $to])->selectRaw('user_id, SUM(total) t')->groupBy('user_id')->pluck('t', 'user_id')
                ->mapWithKeys(fn ($v, $k) => [(int) $k => round((float) $v, 2)])->all();
        }

        $ids = collect(array_keys($hours))->merge(array_keys($ot))->merge(array_keys($leave))->merge(array_keys($claims))
            ->map(fn ($v) => (int) $v)->unique()->reject(fn ($v) => in_array($v, $outsiders, true))->values()->all();
        $users = DB::table('users')->whereIn('id', $ids ?: [0])->get(['id', 'first_name', 'last_name'])->keyBy(fn ($u) => (int) $u->id);
        $nums = self::numbers($agencyId, $ids);
        $primary = Schema::hasTable('hr_employee_files') ? DB::table('hr_employee_files')->where('agency_id', $agencyId)->whereIn('user_id', $ids ?: [0])
            ->whereNotNull('primary_centre_id')->pluck('primary_centre_id', 'user_id')->all() : [];

        // Lock check: every centre with clock-ins or overtime in the period, every day of it.
        $need = $otCentres;
        foreach ($hours as $uid => $h) foreach ($h['detail'] as $d) $need[(int) $d['centre_id']] = true;
        $days = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $days[] = $d;
        $unlocked = [];
        foreach (array_keys($need) as $cid) {
            $covered = [];
            foreach (HrTime::locksFor([$cid], $from, $to) as $l) {
                foreach ($days as $d) if ($d >= substr((string) $l->period_start, 0, 10) && $d <= substr((string) $l->period_end, 0, 10)) $covered[$d] = true;
            }
            $missing = array_values(array_filter($days, fn ($d) => ! isset($covered[$d])));
            if ($missing) $unlocked[] = ['centre_id' => $cid, 'name' => $centres[$cid] ?? ('Centre ' . $cid), 'days' => count($missing),
                'first' => $missing[0], 'last' => $missing[count($missing) - 1]];
        }
        usort($unlocked, fn ($x, $y) => strcmp($x['name'], $y['name']));

        $wfn = $s['product'] !== 'run';
        $problems = [];
        if ($wfn && strlen($s['company_code']) !== 3 && ! $s['centre_codes']) {
            $problems[] = ['kind' => 'company_code', 'text' => 'Add your 3-character ADP company code in ADP settings.'];
        }
        $seq = self::ready() ? self::previous($agencyId, $from, $to)->count() + 1 : 1;
        $batch = self::batchId($s['batch_pattern'], $to, $seq);
        if ($wfn && ! preg_match('/^[A-Za-z0-9]{1,6}$/', $batch)) {
            $problems[] = ['kind' => 'batch', 'text' => 'The batch ID pattern makes "' . $batch . '"; Workforce Now needs 1 to 6 letters or digits.'];
        }

        $people = [];
        foreach ($ids as $uid) {
            $u = $users[$uid] ?? null;
            $h = $hours[$uid] ?? ['minutes' => 0, 'open' => 0, 'detail' => []];
            $clocked = round(((int) $h['minutes']) / 60, 2);
            $otH = round(((int) ($ot[$uid] ?? 0)) / 60, 2);
            $reg = $s['ot_in_clocked'] ? round($clocked - $otH, 2) : $clocked;
            $num = $nums[$uid] ?? null;
            $byCentre = [];
            foreach ($h['detail'] as $d) $byCentre[(int) $d['centre_id']] = ($byCentre[(int) $d['centre_id']] ?? 0) + (int) $d['minutes'];
            arsort($byCentre);
            $home = (int) (array_key_first($byCentre) ?? ($primary[$uid] ?? 0));
            $co = self::code($num->company_code ?? '') ?: ($s['centre_codes'][$home] ?? '') ?: $s['company_code'];
            $lv = [];
            foreach ($leave[$uid] ?? [] as $tid => $hrs) {
                $t = $types[$tid] ?? null;
                $lv[] = ['type_id' => $tid, 'name' => $t->name ?? 'Leave', 'code' => $s['codes']['leave'][$tid] ?? '', 'hours' => round($hrs, 2)];
            }
            $row = ['user_id' => $uid, 'name' => $u ? trim($u->first_name . ' ' . $u->last_name) : 'Person ' . $uid,
                'first_name' => (string) ($u->first_name ?? ''), 'last_name' => (string) ($u->last_name ?? ''),
                'file_number' => $num->file_number ?? null, 'company_code' => $co, 'centre' => $home ? ($centres[$home] ?? null) : null,
                'clocked_hours' => $clocked, 'reg_hours' => $reg, 'ot_hours' => $otH, 'leave' => $lv, 'claims' => (float) ($claims[$uid] ?? 0),
                'open' => (int) $h['open'], 'skipped' => isset($skips[$uid]) ? (string) $skips[$uid] : null, 'problems' => []];
            if ($row['skipped'] === null) {
                $p = &$row['problems'];
                if (! $row['file_number']) $p[] = ['kind' => 'no_file', 'text' => 'No ADP employee number (File #).'];
                if ($wfn && strlen($co) !== 3 && ($s['company_code'] !== '' || $s['centre_codes'])) $p[] = ['kind' => 'company_code', 'text' => 'No 3-character ADP company code for this person.'];
                if ($row['open']) $p[] = ['kind' => 'open', 'text' => $row['open'] . ' clock-in(s) with no clock-out.'];
                if ($reg < 0) $p[] = ['kind' => 'negative', 'text' => 'Overtime (' . $otH . ' h) is more than the clocked hours (' . $clocked . ' h).'];
                $any = $reg > 0 || $otH > 0 || $row['claims'] > 0 || array_sum(array_column($lv, 'hours')) > 0;
                if (! $any && $reg >= 0) $p[] = ['kind' => 'zero', 'text' => 'Nothing to pay: clock-ins came to 0 paid hours.'];
                unset($p);
            }
            $people[] = $row;
        }
        usort($people, fn ($x, $y) => strcmp($x['last_name'] . ' ' . $x['first_name'], $y['last_name'] . ' ' . $y['first_name']));

        // Duplicate File #s among the people going in (same company code = the same ADP employee).
        $seen = [];
        foreach ($people as $i => $r) if ($r['skipped'] === null && $r['file_number']) $seen[$r['company_code'] . '|' . strtoupper($r['file_number'])][] = $i;
        foreach ($seen as $list) {
            if (count($list) < 2) continue;
            foreach ($list as $i) {
                $others = implode(', ', array_map(fn ($j) => $people[$j]['name'], array_filter($list, fn ($j) => $j !== $i)));
                $people[$i]['problems'][] = ['kind' => 'duplicate', 'text' => 'File # ' . $people[$i]['file_number'] . ' is also given to ' . $others . '.'];
            }
        }

        // Hour types with hours but no ADP code.
        $unmapped = [];
        $in = array_filter($people, fn ($r) => $r['skipped'] === null);
        if (! $wfn) {   // Workforce Now has its own Reg Hours and O/T Hours columns; RUN needs a code on every line
            $sumReg = array_sum(array_map(fn ($r) => max(0, $r['reg_hours']), $in));
            $sumOt = array_sum(array_column($in, 'ot_hours'));
            if ($sumReg > 0 && $s['codes']['reg'] === '') $unmapped[] = ['key' => 'reg', 'name' => 'Regular hours', 'hours' => round($sumReg, 2)];
            if ($sumOt > 0 && $s['codes']['ot'] === '') $unmapped[] = ['key' => 'ot', 'name' => 'Overtime (paid)', 'hours' => round($sumOt, 2)];
        }
        $lt = [];
        foreach ($in as $r) foreach ($r['leave'] as $l) if ($l['code'] === '') $lt[$l['type_id']] = ['key' => 'leave:' . $l['type_id'], 'name' => $l['name'], 'hours' => round(($lt[$l['type_id']]['hours'] ?? 0) + $l['hours'], 2)];
        $unmapped = array_merge($unmapped, array_values($lt));
        $cl = array_sum(array_column($in, 'claims'));
        if ($cl > 0 && $s['codes']['claims'] === '') $unmapped[] = ['key' => 'claims', 'name' => 'Reimbursements (approved claims)', 'amount' => round($cl, 2)];

        $personProblems = array_sum(array_map(fn ($r) => count($r['problems']), $people));
        $byCode = [];
        foreach ($in as $r) foreach ($r['leave'] as $l) $byCode[$l['code'] ?: $l['name']] = round(($byCode[$l['code'] ?: $l['name']] ?? 0) + $l['hours'], 2);
        $totals = ['people' => count($in), 'skipped' => count($people) - count($in),
            'clocked_hours' => round(array_sum(array_column($in, 'clocked_hours')), 2), 'reg_hours' => round(array_sum(array_column($in, 'reg_hours')), 2),
            'ot_hours' => round(array_sum(array_column($in, 'ot_hours')), 2), 'leave_hours' => round(array_sum($byCode), 2), 'leave_by_code' => $byCode,
            'claims' => round($cl, 2)];

        return ['from' => $from, 'to' => $to, 'product' => $s['product'], 'product_label' => self::PRODUCTS[$s['product']], 'batch_id' => $wfn ? $batch : null,
            'unlocked' => $unlocked, 'problems' => $problems, 'unmapped' => $unmapped, 'people' => $people, 'totals' => $totals,
            'ready' => ! $unlocked && ! $problems && ! $unmapped && ! $personProblems && count($in) > 0,'issues' => count($unlocked) + count($problems) + count($unmapped) + $personProblems,
            'settings' => $s];
    }

    // ── Writing the file ────────────────────────────────────────────────────

    private static function h(float $v): string { return number_format(round($v, 2), 2, '.', ''); }

    private static function csvLine(array $cells): string
    {
        return implode(',', array_map(function ($c) {
            $c = (string) $c;
            if ($c !== '' && preg_match('/^[=+\-@\t\r]/', $c) && ! is_numeric($c)) $c = "'" . $c;   // never a spreadsheet formula
            return preg_match('/[",\r\n]/', $c) ? '"' . str_replace('"', '""', $c) . '"' : $c;
        }, $cells)) . "\r\n";
    }

    /** @return array{0: array<string,string>, 1: int} [file name => bytes], data lines written */
    public static function render(array $b): array
    {
        $s = $b['settings'];
        $in = array_values(array_filter($b['people'], fn ($r) => $r['skipped'] === null));
        $lines = 0;
        if ($b['product'] === 'run') {
            $h = $s['run_headers'];
            $out = self::csvLine(array_values($h));
            foreach ($in as $r) {
                $put = function (string $code, ?float $hours, ?float $amount) use (&$out, &$lines, $r) {
                    $out .= self::csvLine([$r['file_number'], $r['last_name'], $r['first_name'], $code, $hours === null ? '' : self::h($hours), $amount === null ? '' : self::h($amount)]);
                    $lines++;
                };
                if ($r['reg_hours'] > 0) $put($s['codes']['reg'], $r['reg_hours'], null);
                if ($r['ot_hours'] > 0) $put($s['codes']['ot'], $r['ot_hours'], null);
                foreach ($r['leave'] as $l) $put($l['code'], $l['hours'], null);
                if ($r['claims'] > 0) $put($s['codes']['claims'], null, $r['claims']);
            }

            return [['RUN-timesheet-' . $b['from'] . '-to-' . $b['to'] . '.csv' => $out], $lines];
        }
        $head = ['Co Code', 'Batch ID', 'File #', 'Reg Hours', 'O/T Hours', 'Hours 3 Code', 'Hours 3 Amount', 'Hours 4 Code', 'Hours 4 Amount', 'Earnings 3 Code', 'Earnings 3 Amount'];
        $files = [];
        foreach ($in as $r) {
            $co = $r['company_code'];
            $files[$co] ??= self::csvLine($head);
            $lv = $r['leave'];
            $first = array_splice($lv, 0, 2);
            $files[$co] .= self::csvLine([$co, $b['batch_id'], $r['file_number'], $r['reg_hours'] > 0 ? self::h($r['reg_hours']) : '', $r['ot_hours'] > 0 ? self::h($r['ot_hours']) : '',
                $first[0]['code'] ?? '', isset($first[0]) ? self::h($first[0]['hours']) : '', $first[1]['code'] ?? '', isset($first[1]) ? self::h($first[1]['hours']) : '',
                $r['claims'] > 0 ? $s['codes']['claims'] : '', $r['claims'] > 0 ? self::h($r['claims']) : '']);
            $lines++;
            // A third or later leave code: another line for the same File # (paydata allows several lines per employee).
            foreach (array_chunk($lv, 2) as $pair) {
                $files[$co] .= self::csvLine([$co, $b['batch_id'], $r['file_number'], '', '', $pair[0]['code'], self::h($pair[0]['hours']),
                    $pair[1]['code'] ?? '', isset($pair[1]) ? self::h($pair[1]['hours']) : '', '', '']);
                $lines++;
            }
        }
        ksort($files);
        $named = [];
        foreach ($files as $co => $bytes) $named['PR' . $co . 'EPI.csv'] = $bytes;

        return [$named, $lines];
    }

    /**
     * Make, keep and record the file. Returns the hr_adp_exports row. Throws \RuntimeException with a plain message
     * when the period is not ready (the controller turns it into a 422).
     */
    public static function create(int $agencyId, int $actorId, string $from, string $to, array $skips, ?int $repeatOf): object
    {
        $b = self::build($agencyId, $from, $to, $skips);
        if (! $b['ready']) {
            if ($b['unlocked']) throw new \RuntimeException('Lock the timesheets first: ' . implode(', ', array_column($b['unlocked'], 'name')) . ' still ' . (count($b['unlocked']) === 1 ? 'has' : 'have') . ' days in this period that are not approved and locked.');
            throw new \RuntimeException('Fix the ' . $b['issues'] . ' item(s) on the list first, or leave those people out with a reason.');
        }
        [$files, $lines] = self::render($b);
        if (count($files) === 1) {
            $name = (string) array_key_first($files);
            $bytes = (string) reset($files);
            $mime = 'text/csv';
        } else {
            $tmp = tempnam(sys_get_temp_dir(), 'adp');
            $zip = new \ZipArchive();
            $zip->open($tmp, \ZipArchive::OVERWRITE);
            foreach ($files as $n => $c) $zip->addFromString($n, $c);
            $zip->close();
            $bytes = (string) file_get_contents($tmp);
            @unlink($tmp);
            $name = 'ADP-paydata-' . $from . '-to-' . $to . '.zip';
            $mime = 'application/zip';
        }
        $sha = hash('sha256', $bytes);
        $path = 'hr-adp/' . $agencyId . '/' . date('Ymd-His') . '-' . substr($sha, 0, 12) . '-' . $name;
        Storage::disk('local')->put($path, $bytes);
        $skipped = [];
        foreach ($b['people'] as $r) if ($r['skipped'] !== null) $skipped[] = ['user_id' => $r['user_id'], 'name' => $r['name'], 'reason' => $r['skipped']];
        $s = $b['settings'];
        $id = DB::table('hr_adp_exports')->insertGetId([
            'agency_id' => $agencyId, 'product' => $b['product'], 'period_from' => $from, 'period_to' => $to, 'batch_id' => $b['batch_id'],
            'file_name' => $name, 'file_path' => $path, 'mime' => $mime, 'sha256' => $sha, 'size' => strlen($bytes), 'row_count' => $lines,
            'people' => $b['totals']['people'], 'totals' => json_encode($b['totals'] + ['files' => array_keys($files)]), 'skipped' => $skipped ? json_encode($skipped) : null,
            'settings' => json_encode(['company_code' => $s['company_code'], 'centre_codes' => $s['centre_codes'], 'codes' => $s['codes'], 'pay_frequency' => $s['pay_frequency'],
                'ot_in_clocked' => $s['ot_in_clocked'], 'include_claims' => $s['include_claims']]),
            'repeat_of_id' => $repeatOf, 'created_by_id' => $actorId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('hr_adp_exports')->where('id', $id)->first();
    }

    /** The kept bytes of an export, refused if they no longer match the recorded hash. */
    public static function bytes(object $e): string
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($e->file_path), 404, 'That file is no longer on the server.');
        $bytes = (string) $disk->get($e->file_path);
        abort_unless(hash_equals((string) $e->sha256, hash('sha256', $bytes)), 409, 'That file does not match what was recorded, so it was not sent. Please raise a ticket.');

        return $bytes;
    }

    public static function shape(object $e, array $names = []): array
    {
        return ['id' => (int) $e->id, 'product' => $e->product, 'product_label' => self::PRODUCTS[$e->product] ?? $e->product,
            'from' => substr((string) $e->period_from, 0, 10), 'to' => substr((string) $e->period_to, 0, 10), 'batch_id' => $e->batch_id,
            'file_name' => $e->file_name, 'sha256' => $e->sha256, 'size' => (int) $e->size, 'rows' => (int) $e->row_count, 'people' => (int) $e->people,
            'totals' => json_decode((string) $e->totals, true) ?: [], 'skipped' => json_decode((string) $e->skipped, true) ?: [],
            'repeat_of_id' => $e->repeat_of_id ? (int) $e->repeat_of_id : null,
            // Phase B: 'file' = a file made for import; 'api' = sent through the ADP connection (the file is the JSON that was sent).
            'channel' => $e->channel ?? 'file', 'send_id' => isset($e->api_send_id) && $e->api_send_id ? (int) $e->api_send_id : null,
            'by' => $names[(int) $e->created_by_id] ?? ($e->created_by_id ? '' : 'Automatic'), 'at' => (string) $e->created_at];
    }
}
