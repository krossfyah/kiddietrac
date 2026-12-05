<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Support\AgencyTime;
use App\Support\AlbertaAffordability;
use App\Support\CentreScope;
use App\Support\Live;
use App\Support\PlatformSettings;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ALBERTA FUNDING CLAIMS (2026-12-04): the Affordability Grant monthly claim sheet and the ECE Workforce Supports hours,
 * exported for the agency to transcribe into the Child Care Licensing Portal (there is no public API: export, never
 * submit). Rules and figures: App\Support\AlbertaAffordability. Alberta agencies only (profile 'affordability'): every
 * route but the list is a 404 elsewhere and the menu shows only where the list answers enabled (app-v2-shell.js gate).
 * Agency admins and centre directors (route group), custom roles by 'funding.manage'; a director sees their own
 * locations. The rates, caps and thresholds are a platform setting a platform admin edits (/platform/ab-funding-settings).
 *
 *   GET  /director/ab-funding                    enabled, locations, settings, recent claim records
 *   GET  /director/ab-funding/claim              ?centre_id&month  the claim sheet
 *   GET  /director/ab-funding/claim/export       ?centre_id&month&format=pdf|csv
 *   POST /director/ab-funding/registered-hours   {centre_id, child_id, month, hours} from that month on
 *   POST /director/ab-funding/claim/entered      {centre_id, month, portal_ref?} snapshot what was entered (kept 6 years)
 *   GET  /director/ab-funding/schedule           ?centre_id  the location's Schedule A fees (in force + history)
 *   POST /director/ab-funding/schedule           {centre_id, effective_from, fees: {category: {full, part}}} new fees from a date
 *   POST /director/ab-funding/absences           {centre_id, child_id, month, note, approval_ref?} approved absence
 *   DELETE /director/ab-funding/absences         {centre_id, child_id, month} remove it
 *   GET  /director/ab-funding/workforce          ?month&centre_id  Workforce Supports hours
 *   GET  /director/ab-funding/workforce/export   ?month&centre_id  CSV
 *   GET  /platform/ab-funding-settings           the figures (platform admins)
 *   PUT  /platform/ab-funding-settings           change them, and whether each is confirmed
 */
class AlbertaFundingController extends Controller
{
    use ResolvesCentreContext;

    /** [agencyId, scope (null = agency-wide), tz]; 404 outside Alberta. */
    private function ctx(Request $request): array
    {
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId > 0, 422, 'Choose an agency first.');
        abort_unless(AlbertaAffordability::applies($agencyId), 404, 'Funding claims are for Alberta agencies.');

        return [$agencyId, CentreScope::ids($request, $agencyId), AgencyTime::tz($agencyId) ?: 'America/Edmonton'];
    }

    /** Open locations this person may claim for. */
    private function centres(int $agencyId, ?array $scope)
    {
        $open = Live::centreIds($agencyId);
        if ($scope !== null) $open = array_values(array_intersect($open, $scope));

        return $open ? Live::centres(DB::table('centres'))->whereIn('centres.id', $open)->orderBy('centres.name')
            ->get(['centres.id', 'centres.name', 'centres.license_type', 'centres.open_time', 'centres.close_time', 'centres.license_number']) : collect();
    }

    private function centre(Request $request, int $agencyId, ?array $scope): object
    {
        $id = (int) $request->input('centre_id');
        $c = $this->centres($agencyId, $scope)->firstWhere('id', $id);
        abort_unless($c, 404, 'Choose one of your locations.');

        return $c;
    }

    private function month(Request $request, string $tz): string
    {
        $m = (string) $request->input('month', Carbon::now($tz)->format('Y-m'));
        abort_unless(preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $m), 422, 'Choose a month.');

        return $m;
    }

    public function index(Request $request): JsonResponse
    {
        if (! AlbertaAffordability::applies((int) $this->resolveAgencyId($request))) {
            return response()->json(['enabled' => false, 'message' => 'Funding claims are for Alberta agencies.']);
        }
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $centres = $this->centres($agencyId, $scope);
        $s = AlbertaAffordability::settings();
        $recs = DB::table('ab_claim_records as r')->leftJoin('users as u', 'u.id', '=', 'r.entered_by_id')
            ->where('r.agency_id', $agencyId)->whereIn('r.centre_id', $centres->pluck('id')->all() ?: [0])
            ->orderByDesc('r.month')->orderByDesc('r.id')->limit(60)
            ->get(['r.id', 'r.centre_id', 'r.month', 'r.portal_ref', 'r.totals', 'r.entered_at', 'u.first_name', 'u.last_name']);

        return response()->json([
            'enabled' => true,
            'month' => Carbon::now($tz)->format('Y-m'),
            'centres' => $centres->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name, 'license_type' => $c->license_type])->values(),
            'settings' => $this->publicSettings($s),
            'records' => $recs->map(fn ($r) => [
                'id' => (int) $r->id, 'centre_id' => (int) $r->centre_id, 'month' => $r->month, 'portal_ref' => $r->portal_ref,
                'totals' => json_decode((string) $r->totals, true), 'by' => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: null,
                'entered_at' => $r->entered_at ? Carbon::parse($r->entered_at, 'UTC')->setTimezone($tz)->format('M j, Y g:i A') : null,
            ])->values(),
        ]);
    }

    private function publicSettings(array $s): array
    {
        $vals = [];
        foreach (AlbertaAffordability::LABELS as $k => $label) $vals[] = ['key' => $k, 'label' => $label, 'value' => $s[$k], 'confirmed' => (bool) ($s['confirmed'][$k] ?? false)];

        return ['values' => $vals, 'unconfirmed' => array_values(AlbertaAffordability::unconfirmed($s)), 'source' => $s['source'],
            'updated_at' => $s['updated_at'] ?? null, 'raw' => array_intersect_key($s, array_flip(array_merge(AlbertaAffordability::NUMBERS, ['kindergarten_age_by'])))];
    }

    public function claim(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $sheet = AlbertaAffordability::sheet($agencyId, $c, $month, $tz);
        $last = DB::table('ab_claim_records as r')->leftJoin('users as u', 'u.id', '=', 'r.entered_by_id')
            ->where('r.agency_id', $agencyId)->where('r.centre_id', $c->id)->where('r.month', $month)->orderByDesc('r.id')
            ->first(['r.id', 'r.portal_ref', 'r.entered_at', 'r.lines', 'u.first_name', 'u.last_name']);
        $changed = null;
        if ($last) {
            $was = collect(json_decode((string) $last->lines, true) ?: [])->keyBy('child_id');
            $changed = 0;
            foreach ($sheet['lines'] as $l) {
                $w = $was[$l['child_id']] ?? null;
                if (! $w || $w['status'] !== $l['status'] || $w['hours_category'] !== $l['hours_category'] || abs((float) $w['parent_fee'] - $l['parent_fee']) > 0.004) $changed++;
            }
            $changed += $was->keys()->diff(collect($sheet['lines'])->pluck('child_id'))->count();
        }

        return response()->json($sheet + [
            'centre' => ['id' => (int) $c->id, 'name' => $c->name, 'license_type' => $c->license_type, 'preschool' => $c->license_type === 'ab_preschool'],
            'month' => $month, 'month_label' => Carbon::parse($month . '-01')->format('F Y'),
            'entered' => $last ? ['portal_ref' => $last->portal_ref, 'by' => trim(($last->first_name ?? '') . ' ' . ($last->last_name ?? '')) ?: null,
                'at' => $last->entered_at ? Carbon::parse($last->entered_at, 'UTC')->setTimezone($tz)->format('M j, Y g:i A') : null, 'changed_since' => $changed] : null,
            'settings' => $this->publicSettings(AlbertaAffordability::settings()),
        ]);
    }

    public function setHours(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'child_id' => ['required', 'integer'], 'hours' => ['required', 'integer', 'min:0', 'max:744']]);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $enrolled = DB::table('enrollments as e')->join('rooms as r', 'r.id', '=', 'e.room_id')->join('children as ch', 'ch.id', '=', 'e.child_id')
            ->where('r.centre_id', $c->id)->where('e.child_id', (int) $d['child_id'])->whereNull('ch.deleted_at')->exists();
        abort_unless($enrolled, 404, 'That child is not enrolled at this location.');
        DB::table('ab_registered_hours')->updateOrInsert(
            ['child_id' => (int) $d['child_id'], 'centre_id' => (int) $c->id, 'from_month' => $month],
            ['agency_id' => $agencyId, 'hours' => (int) $d['hours'], 'set_by_id' => $request->user()?->id, 'updated_at' => now(), 'created_at' => now()]
        );

        return response()->json(['ok' => true, 'message' => 'Registered hours saved from ' . Carbon::parse($month . '-01')->format('F Y') . ' on.']);
    }

    public function markEntered(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'portal_ref' => ['nullable', 'string', 'max:80']]);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $sheet = AlbertaAffordability::sheet($agencyId, $c, $month, $tz);
        $id = DB::table('ab_claim_records')->insertGetId([
            'agency_id' => $agencyId, 'centre_id' => (int) $c->id, 'month' => $month, 'portal_ref' => $d['portal_ref'] ?? null,
            'totals' => json_encode($sheet['totals']), 'lines' => json_encode($sheet['lines']),
            'settings' => json_encode(AlbertaAffordability::settings()),
            'entered_by_id' => $request->user()?->id, 'entered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['ok' => true, 'id' => $id, 'message' => 'Saved as entered in the licensing portal. This record is kept for six years.']);
    }

    public function export(Request $request)
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $fmt = (string) $request->input('format', 'pdf');
        abort_unless(in_array($fmt, ['pdf', 'csv'], true), 422, 'Choose PDF or CSV.');
        $sheet = AlbertaAffordability::sheet($agencyId, $c, $month, $tz);
        $s = AlbertaAffordability::settings();
        $file = 'affordability-claim-' . preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $c->name)) . '-' . $month;
        $catLabel = ['full' => 'Full time (100+ h)', 'part' => 'Part time (50-99 h)', 'under' => 'Under 50 h', 'preschool' => 'Preschool'];
        $statusLabel = ['claim' => 'Claim', 'approved_absence' => 'Approved absence', 'zero' => 'Zero attendance hours', 'not_set' => 'Registered hours not set', 'not_eligible' => 'Not eligible'];

        if ($fmt === 'csv') {
            $h = fopen('php://temp', 'r+');
            fputcsv($h, ['Affordability Grant claim sheet', $c->name, Carbon::parse($month . '-01')->format('F Y'), 'Licence ' . ($c->license_number ?: '-')]);
            fputcsv($h, ['Child', 'Reference', 'Birthdate', 'Age category', 'Registered hours', 'Hours category', 'Claim', 'Days attended', 'Hours attended',
                'Parent fee charged', 'Supplemental fees', 'Fee limit', 'Preschool reduction', 'Estimated grant (the portal\'s figure is final)', 'Parent / guardian', 'Phone', 'Email', 'Notes']);
            foreach ($sheet['lines'] as $l) {
                $p = $l['parents'][0] ?? ['name' => '', 'phone' => '', 'email' => ''];
                fputcsv($h, [$l['name'], $l['ref'], $l['date_of_birth'], $l['age_label'], $l['registered_hours'], $catLabel[$l['hours_category']] ?? '',
                    $statusLabel[$l['status']] ?? $l['status'], $l['attended_days'], $l['attended_hours'], number_format($l['parent_fee'], 2, '.', ''),
                    number_format($l['supplemental_fees'], 2, '.', ''), $l['fee_cap'] === null ? '' : number_format($l['fee_cap'], 2, '.', ''),
                    $l['preschool_grant'] === null ? '' : number_format($l['preschool_grant'], 2, '.', ''),
                    $l['estimated_grant'] === null ? '' : number_format($l['estimated_grant'], 2, '.', ''),
                    $p['name'], $p['phone'], $p['email'], implode(' ', $l['flags'])]);
            }
            fputcsv($h, []);
            fputcsv($h, ['Estimated grant total', number_format($sheet['totals']['estimated_total'], 2, '.', ''), 'Estimate - the portal\'s figure is final']);
            foreach (AlbertaAffordability::unconfirmed($s) as $label) fputcsv($h, ['To be confirmed', $label]);
            fputcsv($h, ['Source', $s['source']]);
            rewind($h);
            $csv = stream_get_contents($h);

            return response("\u{FEFF}" . $csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="' . $file . '.csv"']);
        }

        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $logo = $agency->brand_logo_url ?? ($agency->logo_url ?? null);
        if ($logo && ! preg_match('~^https?://~i', (string) $logo)) $logo = 'https://app.kiddietrac.com/' . ltrim((string) $logo, '/');
        $html = view('pdf.ab-affordability-claim', ['sheet' => $sheet, 'centre' => $c, 'agency' => $agency, 'logo' => $logo, 'tz' => $tz,
            'monthLabel' => Carbon::parse($month . '-01')->format('F Y'), 'catLabel' => $catLabel, 'statusLabel' => $statusLabel,
            'unconfirmed' => AlbertaAffordability::unconfirmed($s), 'source' => $s['source']])->render();
        $dompdf = new \App\Support\KtDompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'landscape');
        $dompdf->render();

        return response($dompdf->output(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . $file . '.pdf"']);
    }

    // ---- Schedule A fees and approved absences (Anthony, 2026-12-05) -------------------------------------------------

    public function schedule(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $c = $this->centre($request, $agencyId, $scope);
        $hist = DB::table('ab_schedule_fees as f')->leftJoin('users as u', 'u.id', '=', 'f.set_by_id')->where('f.agency_id', $agencyId)
            ->where('f.centre_id', $c->id)->orderByDesc('f.effective_from')->orderByDesc('f.id')->limit(200)
            ->get(['f.age_category', 'f.full_time_fee', 'f.part_time_fee', 'f.effective_from', 'f.created_at', 'u.first_name', 'u.last_name']);

        return response()->json([
            'centre' => ['id' => (int) $c->id, 'name' => $c->name, 'preschool' => $c->license_type === 'ab_preschool'],
            'categories' => array_diff_key(AlbertaAffordability::AGE_CATEGORIES, ['school' => 1]),
            'in_force' => AlbertaAffordability::scheduleFees((int) $c->id, Carbon::now($tz)->toDateString()),
            'history' => $hist->map(fn ($r) => ['category' => $r->age_category, 'full' => $r->full_time_fee, 'part' => $r->part_time_fee,
                'from' => $r->effective_from, 'by' => trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: null,
                'at' => Carbon::parse($r->created_at, 'UTC')->setTimezone($tz)->format('M j, Y')])->values(),
            'part_time_pct' => AlbertaAffordability::settings()['part_time_funding_pct'],
        ]);
    }

    public function saveSchedule(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'effective_from' => ['required', 'date_format:Y-m-d'],
            'fees' => ['required', 'array'], 'fees.*.full' => ['nullable', 'numeric', 'min:0', 'max:20000'], 'fees.*.part' => ['nullable', 'numeric', 'min:0', 'max:20000']]);
        $c = $this->centre($request, $agencyId, $scope);
        $cats = array_diff_key(AlbertaAffordability::AGE_CATEGORIES, ['school' => 1]);
        $rows = [];
        foreach ((array) $d['fees'] as $cat => $f) {
            abort_unless(isset($cats[$cat]), 422, 'Unknown age category.');
            $full = isset($f['full']) && $f['full'] !== '' ? round((float) $f['full'], 2) : null;
            $part = isset($f['part']) && $f['part'] !== '' ? round((float) $f['part'], 2) : null;
            if ($full === null && $part === null) continue;
            $rows[] = ['agency_id' => $agencyId, 'centre_id' => (int) $c->id, 'age_category' => $cat, 'full_time_fee' => $full, 'part_time_fee' => $part,
                'effective_from' => $d['effective_from'], 'set_by_id' => $request->user()?->id, 'created_at' => now(), 'updated_at' => now()];
        }
        abort_unless($rows, 422, 'Enter at least one fee.');
        DB::table('ab_schedule_fees')->insert($rows);

        return response()->json(['ok' => true, 'message' => 'Schedule A fees saved from ' . Carbon::parse($d['effective_from'])->format('M j, Y') . '.']);
    }

    public function setAbsence(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $d = $request->validate(['centre_id' => ['required', 'integer'], 'child_id' => ['required', 'integer'],
            'note' => ['required', 'string', 'max:500'], 'approval_ref' => ['nullable', 'string', 'max:80']]);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $this->enrolledHere((int) $c->id, (int) $d['child_id']);
        DB::table('ab_claim_absences')->updateOrInsert(
            ['child_id' => (int) $d['child_id'], 'centre_id' => (int) $c->id, 'month' => $month],
            ['agency_id' => $agencyId, 'note' => trim($d['note']), 'approval_ref' => $d['approval_ref'] ?? null, 'set_by_id' => $request->user()?->id,
                'updated_at' => now(), 'created_at' => now()]
        );

        return response()->json(['ok' => true, 'message' => 'Approved absence saved for ' . Carbon::parse($month . '-01')->format('F Y') . '.']);
    }

    public function clearAbsence(Request $request): JsonResponse
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $request->validate(['centre_id' => ['required', 'integer'], 'child_id' => ['required', 'integer']]);
        $c = $this->centre($request, $agencyId, $scope);
        $month = $this->month($request, $tz);
        $n = DB::table('ab_claim_absences')->where('agency_id', $agencyId)->where('centre_id', $c->id)
            ->where('child_id', (int) $request->input('child_id'))->where('month', $month)->delete();
        abort_unless($n, 404, 'No approved absence recorded for that month.');

        return response()->json(['ok' => true, 'message' => 'Approved absence removed.']);
    }

    private function enrolledHere(int $centreId, int $childId): void
    {
        $ok = DB::table('enrollments as e')->join('rooms as r', 'r.id', '=', 'e.room_id')->join('children as ch', 'ch.id', '=', 'e.child_id')
            ->where('r.centre_id', $centreId)->where('e.child_id', $childId)->whereNull('ch.deleted_at')->exists();
        abort_unless($ok, 404, 'That child is not enrolled at this location.');
    }

    /** [workforce data, month] for the screen and the CSV. */
    private function workforceData(Request $request): array
    {
        [$agencyId, $scope, $tz] = $this->ctx($request);
        $month = $this->month($request, $tz);
        $ids = $request->filled('centre_id') ? [(int) $this->centre($request, $agencyId, $scope)->id]
            : $this->centres($agencyId, $scope)->pluck('id')->map(fn ($v) => (int) $v)->all();

        return [AlbertaAffordability::workforce($agencyId, $ids, $month, $tz), $month];
    }

    public function workforce(Request $request): JsonResponse
    {
        [$w, $month] = $this->workforceData($request);

        return response()->json($w + ['month' => $month, 'month_label' => Carbon::parse($month . '-01')->format('F Y')]);
    }

    public function workforceExport(Request $request)
    {
        [$w, $month] = $this->workforceData($request);
        $h = fopen('php://temp', 'r+');
        fputcsv($h, ['ECE Workforce Supports - hours worked', Carbon::parse($month . '-01')->format('F Y')]);
        fputcsv($h, ['Name', 'ECE level', 'ECE certificate number', 'Hours worked', 'Shifts',
            'Meets ' . $w['min_hours'] . ' hours' . ($w['min_confirmed'] ? '' : ' (figure to be confirmed)'), 'Notes']);
        foreach ($w['rows'] as $r) fputcsv($h, [$r['name'], $r['ece_label'] ?? 'None on file', $r['certificate'], number_format($r['hours'], 2, '.', ''),
            $r['shifts'], $r['meets_hours'] ? 'Yes' : 'No', implode(' ', $r['flags'])]);
        rewind($h);

        return response("\u{FEFF}" . stream_get_contents($h), 200, ['Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="workforce-hours-' . $month . '.csv"']);
    }

    // ---- Platform admins: the figures ---------------------------------------------------------------------------------

    public function settingsShow(): JsonResponse
    {
        return response()->json(['settings' => $this->publicSettings(AlbertaAffordability::settings())]);
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        $rules = ['kindergarten_age_by' => ['nullable', 'regex:/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/'], 'confirmed' => ['nullable', 'array']];
        foreach (AlbertaAffordability::NUMBERS as $k) $rules[$k] = ['nullable', 'numeric', 'min:0', 'max:100000'];
        $d = $request->validate($rules);
        $s = AlbertaAffordability::settings();
        foreach (AlbertaAffordability::NUMBERS as $k) if (isset($d[$k])) $s[$k] = in_array($k, ['full_time_hours', 'part_time_hours', 'workforce_min_hours', 'part_time_funding_pct'], true) ? (int) round((float) $d[$k]) : round((float) $d[$k], 2);
        if (! empty($d['kindergarten_age_by'])) $s['kindergarten_age_by'] = $d['kindergarten_age_by'];
        foreach ((array) ($d['confirmed'] ?? []) as $k => $v) if (array_key_exists($k, AlbertaAffordability::DEFAULTS['confirmed'])) $s['confirmed'][$k] = (bool) $v;
        abort_if($s['part_time_hours'] >= $s['full_time_hours'], 422, 'Part time must start below full time.');
        $s['updated_at'] = now()->toIso8601String();
        $s['updated_by'] = $request->user()?->id;
        PlatformSettings::set(AlbertaAffordability::SETTINGS_KEY, json_encode($s));

        return response()->json(['ok' => true, 'settings' => $this->publicSettings(AlbertaAffordability::settings()), 'message' => 'Alberta funding figures saved.']);
    }
}
