<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Support\AgencyTime;
use App\Support\CentreScope;
use App\Support\Live;
use App\Support\NsFunding;
use App\Support\NsStaffMix;
use App\Support\StaffCompliance;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA CENTRES (2026-12-05, Phase 2): funded-centre settings + fee rules, the acting director, the QIG worksheet
 * and the Child Care Subsidy monthly claim. Rules and figures: App\Support\NsFunding / NsStaffMix. Nova Scotia agencies
 * only (profile 'ns_funding'): every route but the list is a 404 elsewhere and the menu shows only where the list answers
 * enabled. Agency admins and centre directors (route group), custom roles by 'funding.manage'; a director sees their own
 * licensed facilities (family homes are not QIG / subsidy-claim centres here). EXPORT ONLY - nothing is submitted.
 *
 *   GET  /director/ns-funding                      enabled, centres + settings, fee-rule warnings, staff for acting director
 *   POST /director/ns-funding/centre               {centre_id, funded, funded_from?, room_programs?}
 *   POST /director/ns-funding/staffing             {centre_id, acting_director_id?, acting_since?, director_before_2012?, acting_before_2012?}
 *   GET  /director/ns-funding/qig                  ?centre_id&date  the worksheet for the reporting period holding date
 *   GET  /director/ns-funding/qig/export           ?centre_id&date  CSV
 *   POST /director/ns-funding/qig/staff            {centre_id, user_id, position, step?, app?}
 *   POST /director/ns-funding/qig/submitted        {centre_id, date, note?}  snapshot (kept)
 *   GET  /director/ns-funding/subsidy              ?centre_id&month  the monthly claim
 *   GET  /director/ns-funding/subsidy/export       ?centre_id&month  CSV
 *   POST /director/ns-funding/subsidy/child        {centre_id, child_id, client_id?, type_of_care?, extra_vacation?, extra_sick_days?, month?}
 *   POST /director/ns-funding/subsidy/submitted    {centre_id, month}  snapshot (kept); stops the reminder
 */
class NovaScotiaFundingController extends Controller
{
    use ResolvesCentreContext;

    private function ctx(Request $request): array
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId > 0, 422, 'Choose an agency first.');
        abort_unless(NsFunding::applies($agencyId), 404, 'This screen is for Nova Scotia agencies.');

        return [$agencyId, CentreScope::ids($request, $agencyId), AgencyTime::tz($agencyId) ?: 'America/Halifax'];
    }

    private function centres(int $agencyId, ?array $scope)
    {
        $open = Live::centreIds($agencyId);
        if ($scope !== null) $open = array_values(array_intersect($open, $scope));

        return $open ? Live::centres(DB::table('centres'))->whereIn('centres.id', $open)->whereIn('centres.license_type', NsFunding::CENTRE_TYPES)->orderBy('centres.name')
            ->get(['centres.id', 'centres.name', 'centres.license_type', 'centres.open_time', 'centres.close_time', 'centres.license_number', 'centres.license_capacity']) : collect();
    }

    private function centre(Request $request, int $agencyId, ?array $scope): object
    {
        $c = $this->centres($agencyId, $scope)->firstWhere('id', (int) $request->input('centre_id'));
        abort_unless($c, 404, 'Choose one of your licensed facilities.');

        return $c;
    }

    private function month(Request $request, string $tz): string
    {
        $m = (string) $request->input('month', Carbon::now($tz)->subMonthNoOverflow()->format('Y-m'));
        abort_unless(preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $m), 422, 'Choose a month.');

        return $m;
    }

    private function period(Request $request, int $agencyId, string $tz): array
    {
        $date = (string) $request->input('date', Carbon::now($tz)->toDateString());
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date), 422, 'Choose a date.');
        $p = NsFunding::periodFor((array) NsFunding::profile($agencyId), $date);
        abort_unless($p, 422, 'No QIG reporting period is on file for that date.');

        return $p;
    }

    private function saveSetting(int $centreId, string $key, array $value): void
    {
        DB::transaction(function () use ($centreId, $key, $value) {
            $raw = DB::table('centres')->where('id', $centreId)->lockForUpdate()->value('settings');
            $s = json_decode((string) $raw, true) ?: [];
            $s[$key] = $value;
            DB::table('centres')->where('id', $centreId)->update(['settings' => json_encode($s), 'updated_at' => now()]);
        });
    }

    private function staffAt(int $agencyId, int $centreId): array
    {
        $ids = DB::table('role_assignments')->where('active', 1)->whereIn('role', NsStaffMix::ROLES)->where('centre_id', $centreId)
            ->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
        $lv = NsFunding::qigLevels($agencyId, $ids, Carbon::now(AgencyTime::tz($agencyId) ?: 'America/Halifax')->toDateString());

        return $ids ? DB::table('users')->whereIn('id', $ids)->whereNull('deleted_at')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'preferred_name'])
            ->map(fn ($u) => ['id' => (int) $u->id, 'name' => trim(($u->preferred_name ?: $u->first_name) . ' ' . $u->last_name), 'level' => $lv[(int) $u->id]['label'] ?? 'Not classified'])->values()->all() : [];
    }

    public function index(Request $request): JsonResponse
    {
        if (! NsFunding::applies((int) $this->resolveAgencyId($request))) {
            return response()->json(['enabled' => false, 'message' => 'This screen is for Nova Scotia agencies.']);
        }
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $centres = $this->centres($agencyId, $scope);
        $p = (array) NsFunding::profile($agencyId);
        $today = Carbon::now($tz)->toDateString();
        $period = NsFunding::periodFor($p, $today);

        return response()->json([
            'enabled' => true, 'today' => $today, 'month' => Carbon::now($tz)->subMonthNoOverflow()->format('Y-m'), 'period' => $period,
            'periods' => NsFunding::periods($p),
            'programs' => NsFunding::PROGRAMS, 'positions' => NsFunding::POSITIONS,
            'fee_reduction' => NsFunding::inForce((array) ($p['fee_reduction'] ?? []), $today),
            'warnings' => NsFunding::warnings($agencyId, $centres->pluck('id')->map(fn ($v) => (int) $v)->all()),
            'centres' => $centres->map(function ($c) use ($agencyId) {
                $st = NsStaffMix::settings((int) $c->id);

                return ['id' => (int) $c->id, 'name' => $c->name, 'license_type' => $c->license_type, 'funding' => NsFunding::centreSettings((int) $c->id) + ['funded' => false],
                    'staffing' => $st, 'staff' => $this->staffAt($agencyId, (int) $c->id),
                    'rooms' => DB::table('rooms')->where('centre_id', $c->id)->where('active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name])->values()];
            })->values(),
        ]);
    }

    public function saveCentre(Request $request): JsonResponse
    {
        [$agencyId, $scope] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'funded' => ['required', 'boolean'], 'funded_from' => ['nullable', 'date_format:Y-m-d'],
            'room_programs' => ['nullable', 'array'], 'room_programs.*' => ['nullable', 'string', 'in:' . implode(',', array_keys(NsFunding::PROGRAMS))]]);
        $c = $this->centre($request, $agencyId, $scope);
        $rooms = DB::table('rooms')->where('centre_id', $c->id)->pluck('id')->map(fn ($v) => (string) $v)->all();
        $progs = [];
        foreach ((array) ($d['room_programs'] ?? []) as $rid => $prog) if ($prog && in_array((string) $rid, $rooms, true)) $progs[(string) $rid] = $prog;
        $this->saveSetting((int) $c->id, 'ns_funding', ['funded' => (bool) $d['funded'], 'funded_from' => $d['funded_from'] ?? null, 'room_programs' => $progs]);

        return response()->json(['ok' => true, 'message' => $d['funded'] ? 'Saved. Invoices raised from now on carry the fee reduction line.' : 'Saved. This location is not a funded centre.']);
    }

    public function saveStaffing(Request $request): JsonResponse
    {
        [$agencyId, $scope] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'acting_director_id' => ['nullable', 'integer'], 'acting_since' => ['nullable', 'date_format:Y-m-d'],
            'director_before_2012' => ['nullable', 'boolean'], 'acting_before_2012' => ['nullable', 'boolean']]);
        $c = $this->centre($request, $agencyId, $scope);
        if (! empty($d['acting_director_id'])) {
            abort_unless(in_array((int) $d['acting_director_id'], array_column($this->staffAt($agencyId, (int) $c->id), 'id'), true), 422, 'Choose someone who works at this location.');
        }
        $this->saveSetting((int) $c->id, 'ns_staffing', ['acting_director_id' => $d['acting_director_id'] ?? null, 'acting_since' => $d['acting_since'] ?? null,
            'director_before_2012' => (bool) ($d['director_before_2012'] ?? false), 'acting_before_2012' => (bool) ($d['acting_before_2012'] ?? false)]);

        return response()->json(['ok' => true]);
    }

    public function qig(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->centre($request, $agencyId, $scope);
        $period = $this->period($request, $agencyId, $tz);
        $last = DB::table('ns_qig_records as r')->leftJoin('users as u', 'u.id', '=', 'r.submitted_by_id')->where('r.centre_id', $c->id)
            ->where('r.period_from', $period['from'])->orderByDesc('r.id')->first(['r.submitted_at', 'r.note', 'u.first_name', 'u.last_name']);

        return response()->json(NsFunding::worksheet($agencyId, $c, $period, $tz) + [
            'centre' => ['id' => (int) $c->id, 'name' => $c->name],
            'submitted' => $last ? ['by' => trim(($last->first_name ?? '') . ' ' . ($last->last_name ?? '')) ?: null, 'note' => $last->note,
                'at' => Carbon::parse($last->submitted_at, 'UTC')->setTimezone($tz)->format('M j, Y g:i A')] : null,
        ]);
    }

    public function qigExport(Request $request)
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->centre($request, $agencyId, $scope);
        $period = $this->period($request, $agencyId, $tz);
        $w = NsFunding::worksheet($agencyId, $c, $period, $tz);
        $h = fopen('php://temp', 'r+');
        fputcsv($h, ['QIG claim worksheet', $c->name, 'Reporting period ' . $period['n'] . ' (' . $period['year'] . ')', $period['from'] . ' to ' . $period['to'], 'Licence ' . ($c->license_number ?: '-')]);
        fputcsv($h, []);
        fputcsv($h, ['SPACE INFORMATION']);
        foreach ($w['space']['capacity_by_group'] as $g => $n) fputcsv($h, ['Licensed capacity - ' . $g, $n]);
        fputcsv($h, ['Licensed capacity (total)', $w['space']['licensed_capacity']]);
        fputcsv($h, ['Average daily enrolment', $w['space']['average_daily_enrolment']]);
        fputcsv($h, ['Program vacancy', $w['space']['vacancy']]);
        fputcsv($h, ['Wait list', $w['space']['waitlist']]);
        fputcsv($h, ['Operating hours', $w['space']['operating_hours'] ?? '']);
        fputcsv($h, []);
        fputcsv($h, ['FEE REDUCTION', 'Children', 'Total days enrolled', 'Daily fee (average)', 'Reduction rate', 'Reduction']);
        foreach ($w['fee_reduction'] as $r) fputcsv($h, [$r['label'], $r['children'], $r['days_enrolled'], $r['daily_fee'], $r['reduction_rate'], $r['reduction']]);
        fputcsv($h, []);
        fputcsv($h, ['WAGE COMPENSATION', 'Position', 'Level', 'APP', 'Classification number', 'Step', 'Hours worked', 'Funding rate', 'Estimated funding', 'Check']);
        foreach ($w['staff'] as $s) fputcsv($h, [$s['name'], $s['position_label'], $s['level_label'], $s['app'] ? 'Yes' : 'No', $s['classification_number'], $s['step'], $s['hours'], $s['rate'], $s['estimate'], implode(' ', $s['flags'])]);
        if ($w['unconfirmed']) { fputcsv($h, []); fputcsv($h, ['Not yet confirmed against a published source: ' . implode(', ', $w['unconfirmed'])]); }
        fputcsv($h, ['Estimates only - the Department calculates the grant from the online claim form.']);
        rewind($h);
        $csv = stream_get_contents($h);
        fclose($h);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="qig-worksheet-' . preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $c->name)) . '-' . $period['from'] . '.csv"']);
    }

    public function qigStaff(Request $request): JsonResponse
    {
        [$agencyId, $scope] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'user_id' => ['required', 'integer'], 'position' => ['required', 'in:' . implode(',', array_keys(NsFunding::POSITIONS))],
            'step' => ['nullable', 'integer', 'min:1', 'max:5'], 'app' => ['nullable', 'boolean']]);
        $c = $this->centre($request, $agencyId, $scope);
        $works = DB::table('role_assignments')->where('user_id', (int) $d['user_id'])->where('active', 1)->whereIn('role', NsStaffMix::ROLES)
            ->where(fn ($q) => $q->where('centre_id', $c->id)->orWhere(fn ($w) => $w->whereNull('centre_id')->where('agency_id', $agencyId)))->exists();
        abort_unless($works, 404, 'That person does not work at this location.');
        DB::table('ns_qig_staff')->updateOrInsert(['centre_id' => (int) $c->id, 'user_id' => (int) $d['user_id']],
            ['agency_id' => $agencyId, 'position' => $d['position'], 'step' => $d['step'] ?? null, 'app' => (bool) ($d['app'] ?? false),
                'updated_by_id' => $request->user()?->id, 'updated_at' => now(), 'created_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function qigSubmitted(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'note' => ['nullable', 'string', 'max:120']]);
        $c = $this->centre($request, $agencyId, $scope);
        $period = $this->period($request, $agencyId, $tz);
        DB::table('ns_qig_records')->insert(['agency_id' => $agencyId, 'centre_id' => (int) $c->id, 'period_from' => $period['from'], 'period_to' => $period['to'],
            'data' => json_encode(NsFunding::worksheet($agencyId, $c, $period, $tz)), 'note' => $d['note'] ?? null,
            'submitted_by_id' => $request->user()?->id, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'message' => 'Saved as submitted. The worksheet as it stands now is kept.']);
    }

    public function subsidy(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $last = DB::table('ns_subsidy_claims as r')->leftJoin('users as u', 'u.id', '=', 'r.submitted_by_id')->where('r.centre_id', $c->id)->where('r.month', $month)
            ->orderByDesc('r.id')->first(['r.submitted_at', 'u.first_name', 'u.last_name']);

        return response()->json(NsFunding::subsidyClaim($agencyId, $c, $month, $tz) + [
            'centre' => ['id' => (int) $c->id, 'name' => $c->name], 'month_label' => Carbon::parse($month . '-01')->format('F Y'),
            'submitted' => $last ? ['by' => trim(($last->first_name ?? '') . ' ' . ($last->last_name ?? '')) ?: null,
                'at' => Carbon::parse($last->submitted_at, 'UTC')->setTimezone($tz)->format('M j, Y g:i A')] : null,
        ]);
    }

    public function subsidyExport(Request $request)
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $cl = NsFunding::subsidyClaim($agencyId, $c, $month, $tz);
        $care = ['full' => 'Full day', 'part' => 'Part day', 'after_school' => 'After school'];
        $h = fopen('php://temp', 'r+');
        fputcsv($h, ['Child Care Subsidy monthly claim', $c->name, Carbon::parse($month . '-01')->format('F Y'), 'Due ' . $cl['due'], $cl['working_days'] . ' working days']);
        fputcsv($h, ['Client ID', 'Child', 'Type of care', 'Present', 'Sick', 'Absent', 'Statutory holiday', 'Vacation', 'Other', 'Total days', 'Daily government subsidy rate', 'Total claimed', 'Withdrawal date', 'Check']);
        foreach ($cl['lines'] as $l) {
            fputcsv($h, [$l['client_id'], $l['name'], $care[$l['type_of_care']] ?? '', $l['claim']['present'], $l['claim']['sick'], $l['claim']['absent'], $l['claim']['holiday'],
                $l['claim']['vacation'], $l['claim']['other'], $l['days'], $l['rate'], $l['amount'], $l['withdrawn'], implode(' ', $l['flags'])]);
        }
        fputcsv($h, ['', 'Total', '', '', '', '', '', '', '', $cl['totals']['days'], '', $cl['totals']['amount']]);
        rewind($h);
        $csv = stream_get_contents($h);
        fclose($h);

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="subsidy-claim-' . preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $c->name)) . '-' . $month . '.csv"']);
    }

    public function subsidyChild(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'child_id' => ['required', 'integer'], 'client_id' => ['nullable', 'string', 'max:40'],
            'type_of_care' => ['nullable', 'in:full,part,after_school'], 'extra_vacation' => ['nullable', 'boolean'], 'extra_sick_days' => ['nullable', 'integer', 'min:0', 'max:23']]);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        abort_unless(DB::table('subsidies')->where('child_id', (int) $d['child_id'])->where('centre_id', $c->id)->whereNull('removed_at')->exists(), 404, 'That child has no subsidy at this location.');
        DB::table('ns_subsidy_children')->updateOrInsert(['child_id' => (int) $d['child_id']], [
            'agency_id' => $agencyId, 'centre_id' => (int) $c->id, 'client_id' => $d['client_id'] ?? null, 'type_of_care' => $d['type_of_care'] ?? null,
            'extra_vacation' => (bool) ($d['extra_vacation'] ?? false), 'extra_sick_days' => (int) ($d['extra_sick_days'] ?? 0), 'extra_sick_month' => $month,
            'updated_by_id' => $request->user()?->id, 'updated_at' => now(), 'created_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function subsidySubmitted(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $request->validate(['centre_id' => ['required', 'integer']]);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $cl = NsFunding::subsidyClaim($agencyId, $c, $month, $tz);
        DB::table('ns_subsidy_claims')->insert(['agency_id' => $agencyId, 'centre_id' => (int) $c->id, 'month' => $month, 'lines' => json_encode($cl['lines']),
            'totals' => json_encode($cl['totals']), 'submitted_by_id' => $request->user()?->id, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'message' => 'Saved as submitted. The claim as it stands now is kept, and the reminder stops for this month.']);
    }
}
