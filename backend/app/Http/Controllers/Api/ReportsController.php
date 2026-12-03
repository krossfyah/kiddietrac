<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\XlsxExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * v22p58 — Custom report builder. Saved-report objects with filters,
 * columns, sort order, favorites, run count tracking.
 *
 * Report types map to the existing list-data sources (users, families,
 * children, invoices, payments, observations, attendance, etc).
 */
final class ReportsController extends Controller
{
    private const REPORT_TYPES = [
        'users' => 'Users',
        'families' => 'Families',
        'children' => 'Children',
        'invoices' => 'Invoices',
        'payments' => 'Payments',
        'observations' => 'Observations',
        'background_checks' => 'Background checks',
        'time_punches' => 'Time clock punches',
        'tour_bookings' => 'Tour bookings',
    ];

    /** Builder sources that are also canned reports (money, the family directory) follow REPORT_ROLES. */
    private function builderAllowed(Request $request, string $type): bool
    {
        return ! isset(self::REPORT_ROLES[$type]) || ! in_array($type, ['invoices', 'payments', 'families'], true)
            || $this->mayRun($request, $type);
    }

    public function listMine(Request $request): JsonResponse
    {
        $u = $request->user();
        $agencyId = $this->resolveAgencyId($request);
        $rows = DB::table('saved_reports')
            ->where(function ($q) use ($u, $agencyId) {
                $q->where('user_id', $u->id)
                  ->orWhere(function ($q) use ($agencyId) {
                      $q->where('agency_id', $agencyId)->where('is_shared', 1);
                  });
            })
            ->orderByDesc('is_favorite')
            ->orderByDesc('last_run_at')
            ->orderByDesc('created_at')
            ->get();
        $rows = $rows->filter(fn ($r) => $this->builderAllowed($request, (string) $r->report_type))->values();
        $favourites = $rows->where('is_favorite', 1)->take(10)->values();
        $recent = $rows->whereNotNull('last_run_at')->sortByDesc('last_run_at')->take(10)->values();
        return response()->json([
            'data' => $rows,
            'favorites' => $favourites,
            'recent' => $recent,
            'report_types' => array_filter(self::REPORT_TYPES, fn ($k) => $this->builderAllowed($request, $k), ARRAY_FILTER_USE_KEY),
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        $data = $request->validate([
            'report_type' => 'required|string|in:' . implode(',', array_keys(self::REPORT_TYPES)),
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:1000',
            'filters' => 'nullable|array',
            'columns' => 'nullable|array',
            'sort_column' => 'nullable|string|max:60',
            'sort_direction' => 'nullable|in:asc,desc',
            'is_shared' => 'nullable|boolean',
        ]);
        abort_unless($this->builderAllowed($request, $data['report_type']), 403, 'That report is not available for your role.');
        $u = $request->user();
        $agencyId = $this->resolveAgencyId($request);
        $id = DB::table('saved_reports')->insertGetId([
            'agency_id' => $agencyId,
            'user_id' => $u->id,
            'report_type' => $data['report_type'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'filters' => isset($data['filters']) ? json_encode($data['filters']) : null,
            'columns' => isset($data['columns']) ? json_encode($data['columns']) : null,
            'sort_column' => $data['sort_column'] ?? null,
            'sort_direction' => $data['sort_direction'] ?? 'asc',
            'is_shared' => !empty($data['is_shared']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $row = DB::table('saved_reports')->where('id', $id)->where('user_id', $request->user()->id)->first();
        abort_unless($row, 404);
        $data = $request->validate([
            'name' => 'nullable|string|max:120',
            'description' => 'nullable|string|max:1000',
            'filters' => 'nullable|array',
            'columns' => 'nullable|array',
            'sort_column' => 'nullable|string|max:60',
            'sort_direction' => 'nullable|in:asc,desc',
            'is_favorite' => 'nullable|boolean',
            'is_shared' => 'nullable|boolean',
        ]);
        $payload = ['updated_at' => now()];
        foreach (['name', 'description', 'sort_column', 'sort_direction'] as $k) {
            if (array_key_exists($k, $data)) $payload[$k] = $data[$k];
        }
        if (isset($data['filters'])) $payload['filters'] = json_encode($data['filters']);
        if (isset($data['columns'])) $payload['columns'] = json_encode($data['columns']);
        if (isset($data['is_favorite'])) $payload['is_favorite'] = $data['is_favorite'] ? 1 : 0;
        if (isset($data['is_shared'])) $payload['is_shared'] = $data['is_shared'] ? 1 : 0;
        DB::table('saved_reports')->where('id', $id)->update($payload);
        return response()->json(['status' => 'updated']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $row = DB::table('saved_reports')->where('id', $id)->where('user_id', $request->user()->id)->first();
        abort_unless($row, 404);
        DB::table('saved_reports')->where('id', $id)->delete();
        return response()->json(['status' => 'deleted']);
    }

    public function run(Request $request, int $id): JsonResponse
    {
        $row = DB::table('saved_reports')->where('id', $id)
            ->where(function ($q) use ($request) {
                $q->where('user_id', $request->user()->id)
                  ->orWhere('is_shared', 1);
            })->first();
        abort_unless($row, 404);
        abort_unless($this->builderAllowed($request, (string) $row->report_type), 403, 'That report is not available for your role.');
        DB::table('saved_reports')->where('id', $id)->update([
            'last_run_at' => now(),
            'run_count' => DB::raw('run_count + 1'),
        ]);
        $filters = json_decode($row->filters ?? '{}', true) ?: [];
        $columns = json_decode($row->columns ?? '[]', true) ?: [];
        $agencyId = $this->resolveAgencyId($request);
        $data = $this->execute($row->report_type, $filters, $columns, $row->sort_column, $row->sort_direction, $agencyId,
            5000, \App\Support\CentreScope::ids($request, (int) $agencyId));
        return response()->json([
            'name' => $row->name,
            'report_type' => $row->report_type,
            'columns' => $columns,
            'rows' => $data,
            'count' => $data->count(),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'report_type' => 'required|string|in:' . implode(',', array_keys(self::REPORT_TYPES)),
            'filters' => 'nullable|array',
            'columns' => 'nullable|array',
            'sort_column' => 'nullable|string',
            'sort_direction' => 'nullable|in:asc,desc',
            'limit' => 'nullable|integer|min:1|max:1000',
        ]);
        abort_unless($this->builderAllowed($request, $data['report_type']), 403, 'That report is not available for your role.');
        $agencyId = $this->resolveAgencyId($request);
        $rows = $this->execute(
            $data['report_type'],
            $data['filters'] ?? [],
            $data['columns'] ?? [],
            $data['sort_column'] ?? null,
            $data['sort_direction'] ?? 'asc',
            $agencyId,
            $data['limit'] ?? 100,
            \App\Support\CentreScope::ids($request, (int) $agencyId)
        );
        return response()->json(['rows' => $rows, 'count' => $rows->count()]);
    }

    private function execute(string $type, array $filters, array $columns, ?string $sortColumn, ?string $sortDir, int $agencyId, int $limit = 5000, ?array $scope = null)
    {
        $q = match ($type) {
            'users' => DB::table('users as u')
                ->join('role_assignments as ra', 'ra.user_id', '=', 'u.id')
                ->where('ra.agency_id', $agencyId)->where('ra.active', 1)
                ->whereNull('u.deleted_at')
                ->select('u.id', 'u.first_name', 'u.last_name', 'u.email', 'u.phone', 'ra.role', 'u.last_login_at', 'u.status'),
            'families' => DB::table('families as f')
                ->join('centres as c', 'c.id', '=', 'f.centre_id')
                ->where('c.agency_id', $agencyId)->whereNull('f.deleted_at')
                ->select('f.id', 'f.family_name', 'f.primary_email', 'f.primary_phone',
                    'f.address_line1', 'f.city', 'f.province', 'c.name as centre_name',
                    'f.autopay_enabled', 'f.cwelcc_enrolled', 'f.created_at'),
            'children' => DB::table('children as ch')
                ->join('families as f', 'f.id', '=', 'ch.family_id')
                ->join('centres as c', 'c.id', '=', 'f.centre_id')
                ->where('c.agency_id', $agencyId)->whereNull('ch.deleted_at')
                ->select('ch.id', 'ch.first_name', 'ch.last_name', 'ch.date_of_birth',
                    'ch.enrollment_status', 'ch.enrolled_at', 'f.family_name', 'c.name as centre_name'),
            'invoices' => DB::table('invoices as i')
                ->join('families as f', 'f.id', '=', 'i.family_id')
                ->join('centres as c', 'c.id', '=', 'i.centre_id')
                ->where('c.agency_id', $agencyId)
                ->select('i.id', 'i.invoice_number', 'i.issued_at', 'i.due_at',
                    'i.total', 'i.amount_paid', 'i.balance_due', 'i.status',
                    'f.family_name', 'c.name as centre_name'),
            'payments' => DB::table('payments as p')
                ->join('families as f', 'f.id', '=', 'p.family_id')
                ->join('centres as c', 'c.id', '=', 'f.centre_id')
                ->where('c.agency_id', $agencyId)
                ->select('p.id', 'p.paid_at', 'p.amount', 'p.method', 'p.reference_number',
                    'p.status', 'p.stripe_payment_id', 'f.family_name'),
            'observations' => DB::table('observations as o')
                ->join('children as ch', 'ch.id', '=', 'o.child_id')
                ->join('families as f', 'f.id', '=', 'ch.family_id')
                ->join('centres as c', 'c.id', '=', 'f.centre_id')
                ->where('c.agency_id', $agencyId)
                ->select('o.id', 'o.observed_at', 'o.framework', 'o.domain', 'o.title',
                    DB::raw("CONCAT(ch.first_name,' ',ch.last_name) as child_name")),
            'background_checks' => DB::table('background_checks as bc')
                ->join('users as u', 'u.id', '=', 'bc.user_id')
                ->where('bc.agency_id', $agencyId)
                ->select('bc.id', 'bc.check_type', 'bc.reference', 'bc.issued_at', 'bc.expires_at',
                    DB::raw("CONCAT(u.first_name,' ',u.last_name) as user_name")),
            'time_punches' => DB::table('time_punches as tp')
                ->join('users as u', 'u.id', '=', 'tp.user_id')
                ->join('centres as c', 'c.id', '=', 'tp.centre_id')
                ->where('c.agency_id', $agencyId)
                ->select('tp.id', 'tp.punched_in_at', 'tp.punched_out_at',
                    DB::raw("CONCAT(u.first_name,' ',u.last_name) as user_name"),
                    'c.name as centre_name'),
            'tour_bookings' => DB::table('tour_bookings')
                ->where('agency_id', $agencyId)
                ->select('id', 'parent_name', 'parent_email', 'parent_phone',
                    'tour_at', 'status', 'created_at'),
            default => throw new \RuntimeException('unknown report type'),
        };

        /* A CENTRE DIRECTOR'S CUSTOM REPORT COVERS THEIR CENTRES (2026-10-05).
           Every type above is bounded by the agency only, so a director's builder report
           read the whole agency. $scope comes from CentreScope (null = agency-wide). */
        if ($scope !== null) {
            $ids = $scope ?: [0];
            match ($type) {
                'users' => $q->whereIn('ra.centre_id', $ids),
                'background_checks' => $q->whereIn('bc.user_id', DB::table('role_assignments')
                    ->where('active', 1)->whereIn('centre_id', $ids)->pluck('user_id')->all() ?: [0]),
                'tour_bookings' => $q->whereIn('centre_id', $ids),
                default => $q->whereIn('c.id', $ids),
            };
        }

        foreach ($filters as $col => $val) {
            if ($val === null || $val === '') continue;
            if (is_array($val) && isset($val['op'])) {
                $op = $val['op'];
                $v = $val['value'] ?? null;
                if ($op === 'between' && is_array($v) && count($v) === 2) {
                    $q->whereBetween($col, $v);
                } elseif ($op === 'in' && is_array($v)) {
                    $q->whereIn($col, $v);
                } elseif (in_array($op, ['=', '!=', '<', '<=', '>', '>=', 'like'], true)) {
                    $q->where($col, $op, $op === 'like' ? "%{$v}%" : $v);
                }
            } else {
                $q->where($col, $val);
            }
        }
        if ($sortColumn) $q->orderBy($sortColumn, $sortDir ?: 'asc');
        return $q->limit($limit)->get();
    }

    // SECURITY (v22p94): the X-Active-Agency-Id header is user-controlled. Only
    // honour it for platform_admin (any agency) or when the user actually holds
    // an active role for that agency — otherwise an admin of one agency could
    // export another agency's full PII/financials by forging the header.
    /* ============================ Canned reports ============================
       Ready-to-run reports with date-range + centre filtering, returned with
       agency + centre branding so the UI can render a branded, zebra-striped,
       printable document. */

    /**
     * The canned reports an educator may run at all (2026-08-30).
     *
     * Everything else in cannedDefs() - payments, invoices, the family directory,
     * enrolment, the waitlist, tours - is agency business, not classroom business,
     * and stays out of reach whatever the caller asks for.
     */
    private const EDUCATOR_TYPES = ['attendance', 'staff_hours', 'observations', 'incidents', 'headcounts', 'provider_daily'];

    /* WHO MAY RUN WHICH REPORT (2026-11-04). Anthony: "balances by payer report should only be accessible by
       admins/directors - make sure reports section is audited to what the user role can see or run".
       Money and the family directory (contact + billing details) are agency admin and centre director only - not
       auditors (his choice) and never educators. Every other report: admins, directors, auditors, and educators for
       EDUCATOR_TYPES (room-scoped by educatorScope()). A type missing from this map is admin/director only, so a
       report added later is closed until someone decides who sees it. */
    private const ADMIN_DIRECTOR = ['platform_admin', 'agency_admin', 'centre_director'];
    private const REPORT_ROLES = [
        'payments'          => self::ADMIN_DIRECTOR,
        'invoices'          => self::ADMIN_DIRECTOR,
        'balances_by_payer' => self::ADMIN_DIRECTOR,
        'families'          => self::ADMIN_DIRECTOR,
        'attendance'        => ['platform_admin', 'agency_admin', 'centre_director', 'auditor', 'educator'],
        'provider_daily'    => ['platform_admin', 'agency_admin', 'centre_director', 'auditor', 'educator'],
        'staff_hours'       => ['platform_admin', 'agency_admin', 'centre_director', 'auditor', 'educator'],
        'observations'      => ['platform_admin', 'agency_admin', 'centre_director', 'auditor', 'educator'],
        'incidents'         => ['platform_admin', 'agency_admin', 'centre_director', 'auditor', 'educator'],
        'headcounts'        => ['platform_admin', 'agency_admin', 'centre_director', 'auditor', 'educator'],
        'enrollment'        => ['platform_admin', 'agency_admin', 'centre_director', 'auditor'],
        'waitlist'          => ['platform_admin', 'agency_admin', 'centre_director', 'auditor'],
        'immunizations'     => ['platform_admin', 'agency_admin', 'centre_director', 'auditor'],
        'tours'             => ['platform_admin', 'agency_admin', 'centre_director', 'auditor'],
        'compliance'        => ['platform_admin', 'agency_admin', 'centre_director', 'auditor'],
        'attendance_fees'   => self::ADMIN_DIRECTOR,   // fees: money
        'attendance_fees_family' => self::ADMIN_DIRECTOR,
        'occms_roa'         => self::ADMIN_DIRECTOR,   // OCCMS reporting: Ontario agencies only (occmsRows)
        'occms_cwelcc'      => self::ADMIN_DIRECTOR,
        'occms_capacity'    => self::ADMIN_DIRECTOR,
    ];

    /** The roles this request acts as. A platform admin previewing a role ("View as", X-View-As-Role) gets that
     *  role's reports, so the preview shows what the role really can run. It only ever narrows. */
    private function reportRoles(Request $request): array
    {
        $roles = \App\Support\AgencyRole::names($request);
        $view = (string) $request->header('X-View-As-Role', '');
        if ($view !== '' && in_array('platform_admin', $roles, true)) {
            return [$view];
        }
        return $roles;
    }

    private function mayRun(Request $request, string $type): bool
    {
        return (bool) array_intersect($this->reportRoles($request), self::REPORT_ROLES[$type] ?? self::ADMIN_DIRECTOR);
    }

    private function guardRole(Request $request, string $type): void
    {
        abort_unless($this->mayRun($request, $type), 403, 'That report is not available for your role.');
    }

    /**
     * How far a caller may see inside their own agency - null means "the whole
     * agency", which is what a director, agency_admin, platform_admin or auditor
     * has always had.
     *
     * WHY THIS EXISTS. Until 2026-08-30 the canned reports were role-BLIND: the
     * routes carried no role middleware and this controller checked nothing but the
     * agency, so any authenticated token could pull the agency-wide attendance log,
     * staff hours, payments and family directory. The routes are gated now, and
     * educators are deliberately still allowed in - but through here, which cuts
     * what they get down to:
     *
     *   - the rooms they are assigned to (educator_rooms), and
     *   - their own clock-ins, never a colleague's.
     *
     * An educator with NO room assignment gets NOTHING here — no rooms, no report
     * cards, just a line telling them to ask their director to assign their room(s)
     * (Anthony, 2026-08-30: "the report should only be available to the room the
     * educator is assigned to and not all centres"). This deliberately does NOT
     * follow the centre-wide fallback the rest of the app uses for an unassigned
     * educator (EducatorRoomsController, EducatorSelfController::children): seeing
     * a roster you work with is one thing, exporting a centre's whole attendance
     * history is another. 14 of 25 active educators were unassigned when this
     * landed, so expect "my reports are empty" until directors assign rooms —
     * that is the intended state, not a bug.
     *
     * @return array{user_id:int,room_ids:array<int,int>}|null
     */
    private function educatorScope(Request $request, int $agencyId): ?array
    {
        $roles = \App\Support\AgencyRole::names($request);

        foreach (['platform_admin', 'agency_admin', 'centre_director', 'auditor'] as $full) {
            if (in_array($full, $roles, true)) {
                return null;
            }
        }
        // Belt and braces behind the route middleware. If a new route ever forgets the
        // gate, the answer here is still no rather than the whole agency.
        if (! in_array('educator', $roles, true)) {
            abort(403, 'Reports are not available for this role.');
        }

        $userId = (int) $request->user()->id;

        // The agency bound is on every branch on purpose: a user with roles in two
        // agencies must not drag the other one's rooms into the report they are
        // running here. See the standing tenant-isolation rule.
        $roomIds = DB::table('educator_rooms as er')
            ->join('rooms as r', 'r.id', '=', 'er.room_id')
            ->join('centres as c', 'c.id', '=', 'r.centre_id')
            ->where('er.user_id', $userId)
            ->where('c.agency_id', $agencyId)
            ->pluck('r.id')->map(fn ($v) => (int) $v)->all();

        // No fallback. An empty room_ids reaches cannedRows() as [0] and matches
        // nothing, which is the whole point.
        return ['user_id' => $userId, 'room_ids' => array_values(array_unique($roomIds))];
    }

    /**
     * Refuse a report type this caller is not scoped for. Called by every entry point
     * - screen, PDF and XLSX - because each takes its own `type` off the query string
     * and the export routes are just as reachable as the one the UI uses.
     */
    private function guardScopedType(?array $scope, string $type): void
    {
        if ($scope !== null && ! in_array($type, self::EDUCATOR_TYPES, true)) {
            abort(403, 'That report is not available for your role.');
        }
    }

    /**
     * The centre a non-educator report may cover (2026-10-02).
     *
     * educatorScope() returns null for a centre_director, which every entry point read
     * as "the whole agency". Visibility says otherwise — a centre director is
     * CENTRE_SCOPED, like an educator — and the Help text says a director "sees
     * everything for their centre". A Sunny Meadows director's enrolment roster listed
     * all 43 children of the agency, Little Explorers and Maple Grove included, with
     * dates of birth.
     *
     * Agency-wide callers (agency_admin, auditor, platform_admin) keep any centre or the
     * whole agency. Everyone else: a centre of their own is honoured; with exactly one
     * centre, that is the report; with several and none chosen, they are asked to pick,
     * because cannedRows() filters on a single centre and "all of the agency" is not
     * theirs. Fails closed — no centres means no report.
     */
    private function centreScopedCentre(Request $request, int $agencyId, ?int $centreId): ?int
    {
        $roles = \App\Support\AgencyRole::names($request);
        foreach (['platform_admin', 'agency_admin', 'auditor'] as $wide) {
            if (in_array($wide, $roles, true)) {
                return $centreId;
            }
        }
        $mine = \App\Support\Visibility::centreIds($agencyId, $request->user());
        if (! $mine) {
            abort(403, 'No centre is assigned to you, so there is nothing to report on.');
        }
        if ($centreId) {
            abort_unless(in_array($centreId, $mine, true), 403, 'That centre is not one of yours.');
            return $centreId;
        }
        if (count($mine) === 1) {
            return $mine[0];
        }
        abort(422, 'Choose one of your centres to run this report.');
    }

    private static function cannedDefs(): array
    {
        return [
            /* MONTHLY ATTENDANCE & FEES (2026-11-13): the same sheet as OCCMS reporting's tab (App\Support\MonthlyAttendance),
               for every agency. The month is the one the From date falls in (this month when none is picked). */
            'attendance_fees' => ['title' => 'Monthly attendance & fees', 'icon' => '📅', 'desc' => 'One row per child: hours in care each day of the month, total hours, parent, government and total fees, space type and a parent signature column.', 'dated' => true],
            /* BY FAMILY (2026-11-13, Anthony: "we need the report to be able to be produced per family/parent vs a whole
               holistic view"). The same sheet, one family at a time (family_id) or every family in turn with its own total
               line and parent signature - the page a parent signs. The whole-centre sheet above stays as it was. */
            'attendance_fees_family' => ['title' => 'Monthly attendance & fees by family', 'icon' => '👪', 'desc' => 'The monthly attendance & fees sheet for one family, or every family in turn with a family total and the parent to sign.', 'dated' => true],
            /* OCCMS REPORTING AS REPORTS (2026-11-13, Anthony: "can the OCCMS reporting have its own screen vs redirecting
               to produce the data like how other reports are being produced?"). The OCCMS screen's sheets, run here like
               every other report, from the same builders (App\Support\OccmsRoa) - so the numbers match that screen,
               including a month already signed off (its frozen copy). Ontario agencies only; their own section on the
               Reports screen. Correcting a code, operating capacity and sign-off stay on the OCCMS reporting screen. */
            'occms_roa' => ['title' => 'Record of Attendance', 'icon' => '🧾', 'section' => 'occms', 'desc' => 'The fee subsidy ROA for the month: each subsidized child with case number, a code for every day, code totals and absences against the allowance.', 'dated' => true],
            'occms_cwelcc' => ['title' => 'CWELCC monthly summary', 'icon' => '💵', 'section' => 'occms', 'desc' => 'Children enrolled by age group for the month: CWELCC eligible, not eligible, date of birth missing and families enrolled in CWELCC.', 'dated' => true],
            'occms_capacity' => ['title' => 'Capacity & vacancies', 'icon' => '🪑', 'section' => 'occms', 'desc' => 'Licensed and operating capacity, enrolment, fee subsidy spaces and vacancies by age group, as OCCMS asks for them.', 'dated' => true],
            'attendance'  => ['title' => 'Attendance log',        'icon' => '🕘', 'desc' => 'Daily child check-in / check-out for the period.',  'dated' => true],
            'provider_daily' => ['title' => 'Daily overview', 'icon' => '🗓️', 'desc' => 'Per-child daily summary: attendance + meals, naps, diapers, activities.', 'dated' => true],
            'enrollment'  => ['title' => 'Enrollment roster',     'icon' => '👶', 'desc' => 'Every child with status, family and centre.',       'dated' => false],
            'payments'    => ['title' => 'Payments received',     'icon' => '💳', 'desc' => 'Payments collected in the period.',                 'dated' => true],
            'invoices'    => ['title' => 'Invoices & balances',   'icon' => '🧾', 'desc' => 'Invoices issued, amounts paid and owing.',          'dated' => true],
            'balances_by_payer' => ['title' => 'Balances by payer (aging)', 'icon' => '⏳', 'desc' => 'What each payer owes - each guardian of a split family on their own line - by how overdue it is.', 'dated' => true],
            'families'    => ['title' => 'Family directory',      'icon' => '👪', 'desc' => 'Families with contact and billing details.',        'dated' => false],
            'staff_hours' => ['title' => 'Staff hours',           'icon' => '⏱️', 'desc' => 'Educator clock-in / clock-out hours worked.',       'dated' => true],
            'waitlist'    => ['title' => 'Waitlist',              'icon' => '📝', 'desc' => 'Children waiting for a spot, oldest first.',         'dated' => false],
            'immunizations' => ['title' => 'Immunizations',       'icon' => '💉', 'desc' => 'What each child has on file and what is due.',    'dated' => false],
            'incidents'   => ['title' => 'Incidents & injuries',  'icon' => '🩹', 'desc' => 'Logged incidents / injuries in the period.',        'dated' => true],
            'observations'=> ['title' => 'Observations',          'icon' => '🔭', 'desc' => 'Learning-story observations recorded.',            'dated' => true],
            'tours'       => ['title' => 'Tour bookings',         'icon' => '🚪', 'desc' => 'Prospective-family tour requests.',                 'dated' => true],
            /* A DAY'S HEADCOUNTS (2026-10-15, Anthony: "make a new head count report that can
               be pulled each day"). Pick one day for the daily log, or schedule it Daily. */
            'headcounts'  => ['title' => 'Headcounts',            'icon' => '👀', 'desc' => 'Every headcount taken: room or outing, expected vs counted, anyone not seen and the follow-up. Pick a single day for the daily log.', 'dated' => true],
            'compliance'  => ['title' => 'Out of compliance',     'icon' => '⚠️', 'desc' => 'Children not signed in or out, staff who never clocked out, and the records the system had to close itself.', 'dated' => true],
        ];
    }

    public function cannedList(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId($request);
        $scope = $this->educatorScope($request, $agencyId);

        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $brand  = $agency ? ['name' => $agency->name, 'logo' => $agency->brand_logo_url ?: $agency->logo_url, 'color' => $agency->brand_primary_color ?: '#1F6080'] : null;

        // ── Educator: rooms, never centres ───────────────────────────────────
        if ($scope !== null) {
            $rooms = $scope['room_ids']
                ? DB::table('rooms as r')->join('centres as c', 'c.id', '=', 'r.centre_id')
                    ->whereIn('r.id', $scope['room_ids'])
                    ->orderBy('c.name')->orderBy('r.name')
                    ->get(['r.id', 'r.name', 'c.name as centre_name'])
                : collect();

            // Unassigned: no cards at all, and a line saying why. Handing them an
            // empty report with a centre picker would read as a broken screen.
            if ($rooms->isEmpty()) {
                return response()->json([
                    'reports' => [], 'centres' => [], 'rooms' => [],
                    'agency' => $brand, 'can_schedule' => false, 'scope_empty' => true,
                    'scope_note' => 'No rooms are assigned to you yet. Ask your director to assign your room(s) and your reports will cover the children in them.',
                ]);
            }

            $reports = [];
            foreach (self::cannedDefs() as $k => $d) {
                if (in_array($k, self::EDUCATOR_TYPES, true) && $this->mayRun($request, $k)) {
                    $reports[] = ['type' => $k] + $d;
                }
            }

            return response()->json([
                'reports' => $reports,
                'centres' => [],            // an educator picks a room, never a centre
                'rooms'   => $rooms,
                'agency'  => $brand,
                // The screen asks the server what it may show rather than reading the
                // role off the body class: scheduling posts to admin-only routes, so an
                // educator rendering that panel would only be handed a 403 by it.
                'can_schedule' => false,
                'scope_empty'  => false,
                'scope_note'   => $rooms->count() === 1
                    ? 'Limited to ' . $rooms[0]->name . ' and your own clock-ins.'
                    : 'Limited to your ' . $rooms->count() . ' rooms and your own clock-ins.',
            ]);
        }

        $centres = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')
            ->orderBy('name')->get(['id', 'name', 'logo_url', 'brand_color']);
        // A centre director picks from their own centres only. See centreScopedCentre().
        $wide = (bool) array_intersect(\App\Support\AgencyRole::names($request), ['platform_admin', 'agency_admin', 'auditor']);
        if (! $wide) {
            $mine = \App\Support\Visibility::centreIds((int) $agencyId, $request->user());
            $centres = $centres->filter(fn ($c) => in_array((int) $c->id, $mine, true))->values();
        }

        $reports = [];
        $occms = \App\Support\OccmsRoa::applies((int) $agencyId);
        foreach (self::cannedDefs() as $k => $d) {
            if (! $this->mayRun($request, $k)) continue;
            if (str_starts_with($k, 'occms_') && ! $occms) continue;   // Ontario agencies only
            if ($occms && str_starts_with($k, 'attendance_fees')) $d['section'] = 'occms';   // the OCCMS screen's third sheet
            $reports[] = ['type' => $k] + $d;
        }

        return response()->json([
            'reports' => $reports,
            'centres' => $centres,
            'agency'  => $brand,
            'can_schedule' => true,
            'scope_empty'  => false,
            'scope_note'   => null,
        ]);
    }

    public function canned(Request $request): JsonResponse
    {
        $type = (string) $request->query('type', '');
        $defs = self::cannedDefs();
        abort_unless(isset($defs[$type]), 404, 'Unknown report type.');
        $this->guardRole($request, $type);
        $from = $request->query('from') ?: null;
        $to   = $request->query('to') ?: null;
        $agencyId = $this->resolveAgencyId($request);
        $centreId = $request->query('centre_id') ? (int) $request->query('centre_id') : null;
        if ($centreId && ! DB::table('centres')->where('id', $centreId)->where('agency_id', $agencyId)->exists()) {
            $centreId = null;
        }
        $scope = $this->educatorScope($request, $agencyId);
        $this->guardScopedType($scope, $type);
        if ($scope !== null) {
            // An educator narrows by ROOM. centre_id is ignored outright rather than
            // validated: honouring it would let a caller widen a room-scoped report
            // back out to a centre, which is exactly what this scope exists to stop.
            $centreId = null;
            $roomId = (int) $request->query('room_id');
            if ($roomId && in_array($roomId, $scope['room_ids'], true)) {
                $scope['room_ids'] = [$roomId];
            }
        } else {
            $centreId = $this->centreScopedCentre($request, $agencyId, $centreId);
        }

        [$columns, $rows] = $this->cannedRows($type, $agencyId, $centreId, $from, $to,
            $request->query('status'), $request->query('balance'), $scope);

        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $centre = $centreId ? DB::table('centres')->where('id', $centreId)->first() : null;

        return response()->json([
            'type'      => $type,
            'title'     => $defs[$type]['title'],
            'icon'      => $defs[$type]['icon'],
            'date_from' => $from,
            'date_to'   => $to,
            'agency'    => $agency ? ['name' => $agency->name, 'logo' => $agency->brand_logo_url ?: $agency->logo_url, 'color' => $agency->brand_primary_color ?: '#1F6080'] : null,
            'centre'    => $centre ? ['name' => $centre->name, 'logo' => $centre->logo_url, 'color' => $centre->brand_color ?: '#1F6080'] : null,
            'columns'   => $columns,
            // Only when the answer was zero: where the records for this report actually
            // are. Turns "try widening the range" — guess until it works — into a fact.
            'available_range' => (empty($rows) && $scope === null) ? $this->availableRange($type, $agencyId, $centreId) : null,
            'rows'      => $rows,
            'count'     => count($rows),
            'family_options' => $type === 'attendance_fees_family' ? $this->familyOptions : null,
        ]);
    }

    /**
     * Attendance and timekeeping records that nobody completed.
     *
     * Five findings, all evidence from records that EXIST — this deliberately does not
     * try to infer who was "expected" and never turned up. A child booked for Tuesday who
     * simply stayed home is not a compliance failure, and a report that cannot tell those
     * apart would cry wolf until it was ignored.
     *
     *   1. a child signed out by the nightly job, because no educator did it
     *   2. a child signed IN and never signed out (past days only)
     *   3. a child signed OUT with no sign-in on record
     *   4. a staff punch the nightly job had to close
     *   5. a staff punch still open from an earlier day
     *
     * WHO IS NAMED. For rows 1 and 4 the "recorded by" is the SYSTEM, never a person.
     * AutoSignOffCommand has to put a real user id in by_user_id/recorded_by_id because
     * the column is NOT NULL, so those rows carry the id of whichever educator last
     * touched the room — naming them here would accuse somebody of a sign-out they did
     * not do, which is the exact confusion App\Support\SystemAction exists to end.
     *
     * PAIRING BY TIME, NOT BY DATE. A day is matched with an 18-hour window from the
     * sign-in rather than by calendar date, because timestamps are stored UTC while the
     * agency runs on its own clock: a 7pm Toronto sign-out is already tomorrow in UTC, so
     * a DATE() comparison would report a properly signed-out child as never collected.
     *
     * Times render in the AGENCY's timezone.
     */
    /**
     * The clock a report is written in.
     *
     * Not the server's. app.timezone is UTC and the timestamps are stored UTC, but a
     * report is read by people standing in the centre — and by an inspector asking what
     * time a child left. Printing 1:38 PM for a 9:38 AM sign-in is not a formatting
     * nicety, it is a wrong record.
     */
    private function tzFor(int $agencyId): string
    {
        return \App\Support\AgencyTime::tz($agencyId) ?: 'America/Toronto';
    }

    /** A stored UTC datetime in the agency's zone. */
    private function local(?string $utc, string $tz): ?\Illuminate\Support\Carbon
    {
        return $utc ? \Illuminate\Support\Carbon::parse((string) $utc, 'UTC')->setTimezone($tz) : null;
    }

    /**
     * The agency-local DATE of a stored UTC datetime.
     *
     * Only ever call this on a datetime column. A column that is genuinely DATE
     * (invoices.issued_at, children.date_of_birth) carries no time and no zone — parsing
     * one as UTC and converting west of Greenwich moves it to the day before, which is
     * the bug this project has already been bitten by more than once.
     */
    private function localDate(?string $utc, string $tz): string
    {
        $c = $this->local($utc, $tz);

        return $c ? $c->toDateString() : '—';
    }

    /** The agency-local time of a stored UTC datetime. */
    private function localTime(?string $utc, string $tz): string
    {
        $c = $this->local($utc, $tz);

        return $c ? $c->format('g:i A') : '—';
    }

    /**
     * The UTC instants bounding an agency-local date range.
     *
     * The picker hands over local dates; the columns are UTC. Comparing them directly
     * shifts the window by the offset — four hours for Toronto — so a report headed
     * "1st to 7th" included part of the 8th and omitted part of the 1st.
     */
    private function utcBounds(?string $from, ?string $to, string $tz): array
    {
        return [
            $from ? \Illuminate\Support\Carbon::parse($from . ' 00:00:00', $tz)->utc()->toDateTimeString() : null,
            $to ? \Illuminate\Support\Carbon::parse($to . ' 23:59:59', $tz)->utc()->toDateTimeString() : null,
        ];
    }

    private function complianceRows(int $agencyId, ?int $centreId, ?string $from, ?string $to): array
    {
        $tz = \App\Support\AgencyTime::tz($agencyId) ?: 'America/Toronto';
        $todayStart = \Illuminate\Support\Carbon::now($tz)->startOfDay()->utc()->toDateTimeString();

        $fmt = function ($utc) use ($tz) {
            return $utc ? \Illuminate\Support\Carbon::parse((string) $utc, 'UTC')->setTimezone($tz) : null;
        };
        $rows = [];
        $push = function (array $r) use (&$rows) { $rows[] = $r; };

        // Applies the centre + date window every branch shares.
        $window = function ($q, string $col) use ($centreId, $from, $to, $tz) {
            if ($centreId) { $q->where('c.id', $centreId); }
            /* The range the user picked is agency-local; the column is UTC. Converting the
               EDGES keeps a report that says "1st to 7th" from quietly including four hours
               of the 8th. */
            if ($from) { $q->where($col, '>=', \Illuminate\Support\Carbon::parse($from . ' 00:00:00', $tz)->utc()->toDateTimeString()); }
            if ($to) { $q->where($col, '<=', \Illuminate\Support\Carbon::parse($to . ' 23:59:59', $tz)->utc()->toDateTimeString()); }

            return $q;
        };

        $childBase = fn () => DB::table('check_events as ce')
            ->join('rooms as r', 'r.id', '=', 'ce.room_id')
            ->join('centres as c', 'c.id', '=', 'r.centre_id')
            ->join('children as ch', 'ch.id', '=', 'ce.child_id')
            ->where('c.agency_id', $agencyId);

        $childCols = ['ce.occurred_at', 'ce.notes', 'ce.is_automatic', 'r.name as room', 'c.name as centre',
            DB::raw("TRIM(CONCAT(ch.first_name,' ',COALESCE(ch.last_name,''))) as child")];

        // ── 1. signed out by the nightly job ──────────────────────────────────
        $q = $window($childBase()->where('ce.event_type', 'check_out'), 'ce.occurred_at')
            ->where(function ($w) { $w->where('ce.is_automatic', 1)->orWhere('ce.notes', 'like', '%auto sign-off%'); });
        foreach ($q->orderByDesc('ce.occurred_at')->limit(2000)->get($childCols) as $e) {
            $at = $fmt($e->occurred_at);
            $push([
                'Date' => $at->toDateString(), 'Centre' => $e->centre, 'Room' => $e->room,
                'Category' => 'Child sign-out', 'Person' => $e->child,
                'What happened' => 'Signed out automatically at ' . $at->format('g:i A') . ' — no educator recorded a sign-out',
                'Recorded by' => 'System (auto sign-off)', 'Closed by system' => 'Yes',
                '_sort' => (string) $e->occurred_at,
            ]);
        }

        // ── 2. signed in, never signed out ────────────────────────────────────
        $q = $window($childBase()->where('ce.event_type', 'check_in'), 'ce.occurred_at')
            ->where('ce.occurred_at', '<', $todayStart)   // today's children are simply still here
            ->whereRaw("NOT EXISTS (SELECT 1 FROM check_events co WHERE co.child_id = ce.child_id
                 AND co.event_type = 'check_out' AND co.occurred_at >= ce.occurred_at
                 AND co.occurred_at < DATE_ADD(ce.occurred_at, INTERVAL 18 HOUR))")
            ->leftJoin('users as ru', 'ru.id', '=', DB::raw('COALESCE(ce.recorded_by_id, ce.by_user_id)'));
        foreach ($q->orderByDesc('ce.occurred_at')->limit(2000)->get(array_merge($childCols,
            [DB::raw("TRIM(CONCAT(COALESCE(ru.first_name,''),' ',COALESCE(ru.last_name,''))) as recorder")])) as $e) {
            $at = $fmt($e->occurred_at);
            $push([
                'Date' => $at->toDateString(), 'Centre' => $e->centre, 'Room' => $e->room,
                'Category' => 'Child sign-out', 'Person' => $e->child,
                'What happened' => 'Signed in at ' . $at->format('g:i A') . ' and never signed out',
                'Recorded by' => trim((string) $e->recorder) ?: '—', 'Closed by system' => 'No',
                '_sort' => (string) $e->occurred_at,
            ]);
        }

        // ── 3. signed out with no sign-in ─────────────────────────────────────
        $q = $window($childBase()->where('ce.event_type', 'check_out'), 'ce.occurred_at')
            ->where(function ($w) { $w->whereNull('ce.is_automatic')->orWhere('ce.is_automatic', 0); })
            ->whereRaw("NOT EXISTS (SELECT 1 FROM check_events ci WHERE ci.child_id = ce.child_id
                 AND ci.event_type = 'check_in' AND ci.occurred_at <= ce.occurred_at
                 AND ci.occurred_at > DATE_SUB(ce.occurred_at, INTERVAL 18 HOUR))")
            ->leftJoin('users as ru', 'ru.id', '=', DB::raw('COALESCE(ce.recorded_by_id, ce.by_user_id)'));
        foreach ($q->orderByDesc('ce.occurred_at')->limit(2000)->get(array_merge($childCols,
            [DB::raw("TRIM(CONCAT(COALESCE(ru.first_name,''),' ',COALESCE(ru.last_name,''))) as recorder")])) as $e) {
            $at = $fmt($e->occurred_at);
            $push([
                'Date' => $at->toDateString(), 'Centre' => $e->centre, 'Room' => $e->room,
                'Category' => 'Child sign-in', 'Person' => $e->child,
                'What happened' => 'Signed out at ' . $at->format('g:i A') . ' with no sign-in on record',
                'Recorded by' => trim((string) $e->recorder) ?: '—', 'Closed by system' => 'No',
                '_sort' => (string) $e->occurred_at,
            ]);
        }

        // ── 4 & 5. staff punches ──────────────────────────────────────────────
        // time_punches has no is_automatic column, so the job's marker in `notes` is the
        // only signal here — SystemAction::isAutoRow() falls back to it for exactly this.
        $q = $window(DB::table('time_punches as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->join('centres as c', 'c.id', '=', 't.centre_id')
            ->where('c.agency_id', $agencyId), 't.punched_in_at')
            ->where(function ($w) use ($todayStart) {
                $w->where('t.notes', 'like', '%auto sign-off%')
                  ->orWhere(function ($o) use ($todayStart) {
                      $o->whereNull('t.punched_out_at')->where('t.punched_in_at', '<', $todayStart);
                  });
            });
        foreach ($q->orderByDesc('t.punched_in_at')->limit(2000)->get(['t.punched_in_at', 't.punched_out_at',
            't.notes', 'c.name as centre', DB::raw("TRIM(CONCAT(u.first_name,' ',COALESCE(u.last_name,''))) as staff")]) as $p) {
            $in = $fmt($p->punched_in_at);
            $auto = \App\Support\SystemAction::isAutoRow($p);
            $out = $fmt($p->punched_out_at);
            $push([
                'Date' => $in->toDateString(), 'Centre' => $p->centre, 'Room' => '—',
                'Category' => 'Staff clock-out', 'Person' => $p->staff,
                'What happened' => $auto
                    ? 'Clocked in at ' . $in->format('g:i A') . ' — never clocked out, closed automatically'
                        . ($out ? ' at ' . $out->format('g:i A') : '')
                    : 'Clocked in at ' . $in->format('g:i A') . ' and is still shown as on the floor',
                'Recorded by' => $auto ? 'System (auto sign-off)' : '—',
                'Closed by system' => $auto ? 'Yes' : 'No',
                '_sort' => (string) $p->punched_in_at,
            ]);
        }

        usort($rows, fn ($a, $b) => strcmp($b['_sort'], $a['_sort']));
        foreach ($rows as &$r) { unset($r['_sort']); }

        return [['Date', 'Centre', 'Room', 'Category', 'Person', 'What happened', 'Recorded by', 'Closed by system'], $rows];
    }

    /**
     * The span of dates this report has records for, ignoring the requested window.
     *
     * Deliberately narrow: a map of the dated reports to the table and column their date
     * filter uses, rather than re-running each report's full query unbounded. A report not
     * listed here simply gets no hint, which is the same as today.
     */
    private function availableRange(string $type, int $agencyId, ?int $centreId): ?array
    {
        // type => [table, alias, date column, how it reaches a centre]
        $map = [
            // Mirrored invoices count towards "where the data is" too, or the hint on an
            // empty report would point at the wrong fortnight.
            'invoices'   => ['invoices',     'i',  'issued_at',   'centre_id'],
            'invoices_external' => ['external_invoices', 'x', 'issued_at', 'agency_direct'],
            'payments'   => ['payments',     'p',  'paid_at',     'via_invoice'],
            'attendance' => ['check_events', 'ce', 'occurred_at', 'via_room'],
        ];
        if (! isset($map[$type])) {
            return null;
        }
        [$table, $alias, $col, $reach] = $map[$type];

        // Invoices live in two places; the hint should span both.
        if ($type === 'invoices' && \Illuminate\Support\Facades\Schema::hasTable('external_invoices')) {
            $native = $this->rangeOf('invoices', 'i', 'issued_at', 'centre_id', $agencyId, $centreId);
            $mirror = $this->rangeOf('external_invoices', 'x', 'issued_at', 'agency_direct', $agencyId, $centreId);
            $count = ($native['count'] ?? 0) + ($mirror['count'] ?? 0);
            if (! $count) {
                return ['count' => 0, 'from' => null, 'to' => null];
            }
            $froms = array_filter([$native['from'] ?? null, $mirror['from'] ?? null]);
            $tos = array_filter([$native['to'] ?? null, $mirror['to'] ?? null]);

            return ['count' => $count, 'from' => $froms ? min($froms) : null, 'to' => $tos ? max($tos) : null];
        }

        return $this->rangeOf($table, $alias, $col, $reach, $agencyId, $centreId);
    }

    /** The min/max of one table's date column, scoped to the agency. */
    private function rangeOf(string $table, string $alias, string $col, string $reach, int $agencyId, ?int $centreId): ?array
    {
        try {
            $q = DB::table($table . ' as ' . $alias);
            if ($reach === 'agency_direct') {
                // external_invoices carries agency_id itself — no join needed, and joining
                // through families would drop any invoice whose family link has gone.
                $q->where($alias . '.agency_id', $agencyId);
                if ($centreId) {
                    $q->join('families as f', 'f.id', '=', $alias . '.family_id')->where('f.centre_id', $centreId);
                }
                $row = $q->selectRaw("MIN({$alias}.{$col}) mn, MAX({$alias}.{$col}) mx, COUNT(*) n")->first();

                return (! $row || ! $row->n)
                    ? ['count' => 0, 'from' => null, 'to' => null]
                    : ['count' => (int) $row->n, 'from' => substr((string) $row->mn, 0, 10), 'to' => substr((string) $row->mx, 0, 10)];
            }
            if ($reach === 'centre_id') {
                $q->join('centres as c', 'c.id', '=', $alias . '.centre_id');
            } elseif ($reach === 'via_room') {
                $q->join('rooms as r', 'r.id', '=', $alias . '.room_id')
                  ->join('centres as c', 'c.id', '=', 'r.centre_id');
            } else {
                $q->join('invoices as inv', 'inv.id', '=', $alias . '.invoice_id')
                  ->join('centres as c', 'c.id', '=', 'inv.centre_id');
            }
            $q->where('c.agency_id', $agencyId);
            if ($centreId) {
                $q->where('c.id', $centreId);
            }

            $row = $q->selectRaw("MIN({$alias}.{$col}) mn, MAX({$alias}.{$col}) mx, COUNT(*) n")->first();
            if (! $row || ! $row->n) {
                return ['count' => 0, 'from' => null, 'to' => null];
            }

            return [
                'count' => (int) $row->n,
                'from' => substr((string) $row->mn, 0, 10),
                'to' => substr((string) $row->mx, 0, 10),
            ];
        } catch (\Throwable $e) {
            // A hint is not worth failing a report over.
            return null;
        }
    }

    /**
     * @param  array{user_id:int,room_ids:array<int,int>}|null  $scope  Educator scope;
     *         null = the whole agency. See educatorScope().
     */
    /**
     * VISIBLE REFERENCE IDS IN EVERY CANNED REPORT (2026-10-14, App\Support\RefCode).
     * The builders below tag rows with _child_id / _family_id / _user_id; this turns the tags
     * into "Child ID" / "Family ID" / "Staff ID" columns beside the name and strips them, so
     * the screen table, the PDF, the CSV and the scheduled email all carry the same IDs.
     */
    private function cannedRows(string $type, int $agencyId, ?int $centreId, ?string $from, ?string $to, ?string $statusCsv = null, ?string $balance = null, ?array $scope = null): array
    {
        [$columns, $rows] = $this->cannedRowsRaw($type, $agencyId, $centreId, $from, $to, $statusCsv, $balance, $scope);
        if ($rows) {
            foreach ([['_child_id', 'Child', 'Child ID'], ['_family_id', 'Family', 'Family ID'], ['_user_id', 'Staff', 'Staff ID']] as [$tag, $after, $label]) {
                $ids = [];
                foreach ($rows as $r) { if (! empty($r[$tag])) $ids[] = (int) $r[$tag]; }
                if (! $ids || in_array($label, $columns, true)) continue;
                $map = $tag === '_child_id' ? \App\Support\RefCode::children($ids)
                    : ($tag === '_family_id' ? \App\Support\RefCode::families($ids) : \App\Support\RefCode::users($ids, $agencyId, 'S'));
                foreach ($rows as &$r) { $r[$label] = $map[(int) ($r[$tag] ?? 0)] ?? '—'; }
                unset($r);
                $pos = array_search($after, $columns, true);
                if ($pos === false) array_unshift($columns, $label); else array_splice($columns, $pos + 1, 0, [$label]);
            }
            foreach ($rows as &$r) {
                foreach (array_keys($r) as $k) { if (is_string($k) && $k !== '' && $k[0] === '_') unset($r[$k]); }
            }
            unset($r);
        }

        return [$columns, $rows];
    }

    private function cannedRowsRaw(string $type, int $agencyId, ?int $centreId, ?string $from, ?string $to, ?string $statusCsv = null, ?string $balance = null, ?array $scope = null): array
    {
        // Nothing below reaches this function without guardScopedType() having run, but
        // a report type added later would arrive here scoped and unhandled - and would
        // then return agency-wide rows to an educator. Fail closed instead.
        if ($scope !== null && ! in_array($type, self::EDUCATOR_TYPES, true)) {
            abort(403, 'That report is not available for your role.');
        }
        // An educator with no rooms and no centre matches nothing. Spelled out so the
        // whereIns below cannot degenerate into "no constraint" on an empty array.
        $scopeRooms = $scope === null ? null : ($scope['room_ids'] ?: [0]);
        // The children of those rooms, as a subquery rather than a plucked id list: a
        // centre-fallback educator can cover several hundred, and end_date is NOT
        // filtered on purpose - a child who has since moved on was still in this
        // educator's room during the period the report covers.
        $scopedChildIds = function ($q) use ($scopeRooms) {
            $q->from('enrollments')->select('child_id')->whereIn('room_id', $scopeRooms);
        };

        /* Reports print the AGENCY's clock, and filter on it too. See tzFor(). */
        $tz = $this->tzFor($agencyId);
        [$fromUtc, $toUtc] = $this->utcBounds($from, $to, $tz);

        switch ($type) {
            case 'attendance_fees':
            case 'attendance_fees_family':
                return $this->attendanceFeesRows($type === 'attendance_fees_family', $agencyId, $centreId, $from);
            case 'occms_roa':
            case 'occms_cwelcc':
            case 'occms_capacity':
                return $this->occmsRows($type, $agencyId, $centreId, $from);
            case 'attendance':
                $q = DB::table('check_events as ce')
                    ->join('rooms as r', 'r.id', '=', 'ce.room_id')
                    ->join('centres as c', 'c.id', '=', 'r.centre_id')
                    ->join('children as ch', 'ch.id', '=', 'ce.child_id')
                    ->leftJoin('users as bu', 'bu.id', '=', 'ce.by_user_id')
                    ->leftJoin('authorized_pickups as ap', 'ap.id', '=', 'ce.by_pickup_id')
                    ->where('c.agency_id', $agencyId);
                // A check event carries its own room, so an educator's slice is exact
                // and historical - no "who is enrolled today" guesswork.
                if ($scopeRooms !== null) $q->whereIn('ce.room_id', $scopeRooms);
                if ($centreId) $q->where('c.id', $centreId);
                if ($from) $q->where('ce.occurred_at', '>=', $fromUtc);
                if ($to) $q->where('ce.occurred_at', '<=', $toUtc);
                $events = $q->select('ce.child_id', 'ce.event_type', 'ce.occurred_at', 'r.name as room', 'c.name as centre', 'ce.kiosk_source',
                        DB::raw("TRIM(CONCAT(ch.first_name,' ',COALESCE(ch.last_name,''))) as child"),
                        DB::raw("TRIM(CONCAT(COALESCE(bu.first_name,''),' ',COALESCE(bu.last_name,''))) as by_user"),
                        'ap.full_name as by_pickup', 'ce.notes')
                    ->orderBy('ce.occurred_at')->limit(4000)->get();
                /* ONE ROW PER VISIT (2026-11-05). A child signed in and out twice in a
                   day showed the first in and the LAST out on one row, so the time away
                   in the middle vanished from the attendance record. Events are paired
                   into visits (ChildVisits); the first visit keeps the child|date key the
                   absence merge below looks for, later ones are noted "Visit 2 of 2". */
                $evDay = [];
                foreach ($events as $e) {
                    $d = $this->localDate($e->occurred_at, $tz);
                    $evDay[$e->child_id . '|' . $d][] = $e;
                }
                $byDay = [];
                foreach ($evDay as $key => $list) {
                    $f = $list[0];
                    $d = substr($key, strpos($key, '|') + 1);
                    $visits = \App\Support\ChildVisits::pair($list);
                    $n = count($visits);
                    foreach ($visits as $i => $v) {
                        $row = ['_child_id' => (int) $f->child_id, 'Date' => $d, 'Child' => $f->child, 'Room' => ($v['in'] ?? $v['out'])->room, 'Centre' => $f->centre, 'Status' => 'Present', 'Check in' => '—', 'Checked in by' => '—', 'Check out' => '—', 'Checked out by' => '—', 'Absence reason' => '—', 'Reported by' => '—', 'Note' => $n > 1 ? 'Visit ' . ($i + 1) . ' of ' . $n : ''];
                        foreach (['in' => ['Check in', 'Checked in by'], 'out' => ['Check out', 'Checked out by']] as $side => [$tc, $wc]) {
                            $e = $v[$side];
                            if (! $e) continue;
                            $t = $this->localTime($e->occurred_at, $tz);
                            /* An automatic overnight close is not a person. by_user_id holds
                               a borrowed id, so without this the report attributes the
                               sign-out to an educator who had already gone home. */
                            $isAuto = \App\Support\SystemAction::isAuto($e->notes ?? null);
                            if ($isAuto) { $t .= ' (auto)'; }
                            $row[$tc] = $t;
                            $row[$wc] = $isAuto
                                ? 'System (auto sign-off)'
                                : (trim((string) $e->by_user) ?: (trim((string) $e->by_pickup) ?: ($e->kiosk_source ? 'Kiosk' : '—')));
                        }
                        $byDay[$i === 0 ? $key : $key . '|' . ($i + 1)] = $row;
                    }
                }
                // Who was NOT there, and why. Built from check_events alone, this report
                // simply had no row for a child who never arrived — so "was my child in on
                // the 12th, and if not why not" could not be answered from it, even though
                // child_absences has held the reason and the note all along.
                $abs = DB::table('child_absences as a')
                    ->join('children as ch', 'ch.id', '=', 'a.child_id')
                    ->join('families as f', 'f.id', '=', 'ch.family_id')
                    ->join('centres as c', 'c.id', '=', 'f.centre_id')
                    ->leftJoin('users as ru', 'ru.id', '=', 'a.reported_by_id')
                    ->where('c.agency_id', $agencyId);
                // An absence has no room of its own - it is the child who is placed -
                // so this one has to come back through the enrolment.
                if ($scopeRooms !== null) $abs->whereIn('a.child_id', $scopedChildIds);
                if ($centreId) $abs->where('c.id', $centreId);
                if ($from) $abs->whereDate('a.absent_on', '>=', $from);
                if ($to) $abs->whereDate('a.absent_on', '<=', $to);
                $absences = $abs->select('a.child_id', 'a.absent_on', 'a.reason', 'a.note', 'c.name as centre',
                        DB::raw("TRIM(CONCAT(ch.first_name,' ',COALESCE(ch.last_name,''))) as child"),
                        // No room: a child is not attached to one directly — the link
                        // runs through enrolments — and an absence needs the date, the
                        // reason and who said so, not a room. Days that also have check
                        // events keep the room those events carry.
                        DB::raw("TRIM(CONCAT(COALESCE(ru.first_name,''),' ',COALESCE(ru.last_name,''))) as reported_by"))
                    ->limit(4000)->get();

                foreach ($absences as $a) {
                    $d = substr((string) $a->absent_on, 0, 10);
                    $key = $a->child_id . '|' . $d;
                    // A blank reason is normal — the absence screen makes the note the
                    // required part — so fall back to the note rather than showing nothing.
                    $reason = trim((string) ($a->reason ?? ''));
                    $reason = $reason !== '' ? ucfirst(str_replace('_', ' ', $reason)) : '—';
                    // reported_by_id is null when the system inferred the absence rather
                    // than a person recording it; say so instead of leaving a blank.
                    $by = trim((string) $a->reported_by) ?: 'Recorded automatically';

                    if (isset($byDay[$key])) {
                        // Marked absent AND checked in. Both facts are kept: this is a
                        // discrepancy somebody should see, not something to tidy away.
                        $byDay[$key]['Status'] = 'Absence recorded (but signed in)';
                    } else {
                        $byDay[$key] = ['_child_id' => (int) $a->child_id, 'Date' => $d, 'Child' => $a->child, 'Room' => '—', 'Centre' => $a->centre,
                            'Status' => 'Absent', 'Check in' => '—', 'Checked in by' => '—',
                            'Check out' => '—', 'Checked out by' => '—'];
                    }
                    $byDay[$key]['Absence reason'] = $reason;
                    $byDay[$key]['Reported by'] = $by;
                    $byDay[$key]['Note'] = implode(' · ', array_filter([trim((string) ($a->note ?? '')), (string) ($byDay[$key]['Note'] ?? '')]));
                }

                $rows = array_values($byDay);
                usort($rows, fn ($a, $b) => [$b['Date'], $a['Child']] <=> [$a['Date'], $b['Child']]);
                return [['Date', 'Child', 'Room', 'Centre', 'Status', 'Check in', 'Checked in by', 'Check out', 'Checked out by', 'Absence reason', 'Reported by', 'Note'], $rows];

            case 'enrollment':
                $q = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
                    ->join('centres as c', 'c.id', '=', 'f.centre_id')->where('c.agency_id', $agencyId)->whereNull('ch.deleted_at');
                if ($centreId) $q->where('c.id', $centreId);
                $data = $q->select('ch.id as child_id', 'f.id as family_id', 'ch.first_name', 'ch.last_name', 'ch.date_of_birth', 'ch.enrollment_status', 'ch.enrolled_at', 'f.family_name', 'c.name as centre')
                    ->orderBy('c.name')->orderBy('ch.first_name')->limit(5000)->get();
                $rows = array_map(fn ($r) => [
                    '_child_id' => (int) $r->child_id, '_family_id' => (int) $r->family_id,
                    'Child' => trim($r->first_name . ' ' . ($r->last_name ?? '')), 'DOB' => $r->date_of_birth ?: '—',
                    'Status' => ucfirst((string) $r->enrollment_status), 'Family' => $r->family_name, 'Centre' => $r->centre,
                    'Enrolled' => $r->enrolled_at ?: '—',
                ], $data->all());
                return [['Child', 'DOB', 'Status', 'Family', 'Centre', 'Enrolled'], $rows];

            case 'payments':
                $q = DB::table('payments as p')->join('families as f', 'f.id', '=', 'p.family_id')
                    ->join('centres as c', 'c.id', '=', 'f.centre_id')->where('c.agency_id', $agencyId);
                if ($centreId) $q->where('c.id', $centreId);
                if ($from) $q->where('p.paid_at', '>=', $fromUtc);
                if ($to) $q->where('p.paid_at', '<=', $toUtc);
                $data = $q->select('f.id as family_id', 'p.paid_at', 'p.amount', 'p.method', 'p.reference_number', 'f.family_name', 'c.name as centre', 'p.payer_guardian_id')
                    ->orderByDesc('p.paid_at')->limit(5000)->get();
                // Split billing: who paid (the guardian), or the family as one.
                $payerNames = \App\Support\BillingSplit::names($data->pluck('payer_guardian_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all());
                $rows = array_map(fn ($r) => [
                    '_family_id' => (int) $r->family_id, 'Date' => $this->localDate($r->paid_at, $tz), 'Family' => $r->family_name, 'Centre' => $r->centre,
                    'Amount' => '$' . number_format((float) $r->amount, 2), 'Method' => ucfirst((string) $r->method), 'Reference' => $r->reference_number ?: '—',
                    'Paid by' => $r->payer_guardian_id ? ($payerNames[(int) $r->payer_guardian_id] ?? 'Guardian') : 'Family',
                    'Source' => 'KiddieTrac',
                ], $data->all());

                // Payments taken on the platform the agency actually bills on. iLearn's
                // are all of this kind — 188 invoices carrying $33k — and reading only the
                // native table is why this report came back empty for the one agency with
                // real money in it. Same fault as "Invoices & balances", same fix.
                //
                // A mirrored invoice records the amount PAID, not each payment against it,
                // so a settled invoice is one row. The Source column keeps the two
                // reconcilable rather than quietly blending them.
                if (\Illuminate\Support\Facades\Schema::hasTable('external_invoices')) {
                    $xq = DB::table('external_invoices as x')
                        ->leftJoin('families as f', 'f.id', '=', 'x.family_id')
                        ->leftJoin('centres as c', 'c.id', '=', 'f.centre_id')
                        ->where('x.agency_id', $agencyId)
                        ->where('x.amount_paid', '>', 0);
                    if ($centreId) {
                        $xq->where('c.id', $centreId);
                    }
                    // Dated on when it was settled where that is known, and on the issue
                    // date otherwise — a payment with no date at all would drop out of
                    // every range and never be reported.
                    if ($from) {
                        $xq->whereDate(DB::raw('COALESCE(x.external_updated_at, x.issued_at)'), '>=', $from);
                    }
                    if ($to) {
                        $xq->whereDate(DB::raw('COALESCE(x.external_updated_at, x.issued_at)'), '<=', $to);
                    }
                    $ext = $xq->select('f.id as family_id', 'x.number', 'x.amount_paid', 'x.issued_at', 'x.external_updated_at',
                        'x.source_label', 'x.external_source', 'f.family_name', 'c.name as centre')
                        ->orderByDesc(DB::raw('COALESCE(x.external_updated_at, x.issued_at)'))
                        ->limit(5000)->get();

                    foreach ($ext as $r) {
                        $when = $r->external_updated_at ?: $r->issued_at;
                        $rows[] = [
                            'Date' => $when ? substr((string) $when, 0, 10) : '—',
                            'Family' => $r->family_name ?: '—',
                            'Centre' => $r->centre ?: '—',
                            'Amount' => '$' . number_format((float) $r->amount_paid, 2),
                            '_family_id' => (int) ($r->family_id ?? 0),
                            'Method' => 'Invoice settled',
                            'Paid by' => 'Family',
                            'Reference' => $r->number ?: '—',
                            'Source' => $r->source_label ?: ucfirst((string) ($r->external_source ?: 'External')),
                        ];
                    }

                    // Newest first across both sources, not one list appended to another.
                    usort($rows, fn ($a, $b) => strcmp((string) $b['Date'], (string) $a['Date']));
                }

                return [['Date', 'Family', 'Centre', 'Amount', 'Method', 'Reference', 'Paid by', 'Source'], $rows];

            case 'balances_by_payer':
                /* AR AGING BY PAYER (2026-10-30, split billing): each guardian of a split family is their own line with their own
                   balance; everyone else is the family as one payer. Aged on the due date as of the end of the period. */
                $todayStr = \App\Support\AgencyTime::todayDate($agencyId)->toDateString();
                $asOf = ($to && $to < $todayStr) ? $to : $todayStr;
                $B = ['Current', '1–30 days', '31–60 days', '61–90 days', '90+ days'];
                $bucket = function ($due) use ($asOf, $B) {
                    if (! $due) return $B[0];
                    $days = (int) \Illuminate\Support\Carbon::parse(substr((string) $due, 0, 10))->diffInDays(\Illuminate\Support\Carbon::parse($asOf), false);
                    return $days <= 0 ? $B[0] : ($days <= 30 ? $B[1] : ($days <= 60 ? $B[2] : ($days <= 90 ? $B[3] : $B[4])));
                };
                $acc = [];
                $add = function ($famId, $fam, $centre, $payer, $key, $due, $amt) use (&$acc, $bucket, $B) {
                    if ($amt <= 0.004) return;
                    $k = $famId . ':' . $key;
                    if (! isset($acc[$k])) $acc[$k] = ['_family_id' => (int) $famId, 'Family' => $fam ?: '—', 'Payer' => $payer, 'Centre' => $centre ?: '—'] + array_fill_keys($B, 0.0) + ['Total' => 0.0, 'Invoices' => 0];
                    $acc[$k][$bucket($due)] += $amt; $acc[$k]['Total'] += $amt; $acc[$k]['Invoices']++;
                };
                $q = DB::table('invoices as i')->join('families as f', 'f.id', '=', 'i.family_id')->join('centres as c', 'c.id', '=', 'i.centre_id')
                    ->where('c.agency_id', $agencyId)->whereNotIn('i.status', ['void', 'draft', 'paid'])->where('i.balance_due', '>', 0.004);
                if ($centreId) $q->where('c.id', $centreId);
                if ($to) $q->whereDate('i.issued_at', '<=', $to);
                foreach ($q->select('i.*', 'f.family_name', 'c.name as centre_name')->limit(5000)->get() as $inv) {
                    $sh = \App\Support\BillingSplit::shares($inv);
                    if ($sh) foreach ($sh as $s) $add($inv->family_id, $inv->family_name, $inv->centre_name, $s['name'], 'g' . $s['guardian_id'], $inv->due_at, (float) $s['balance']);
                    else $add($inv->family_id, $inv->family_name, $inv->centre_name, 'Family (one payer)', 'f', $inv->due_at, (float) $inv->balance_due);
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('external_invoices')) {
                    $xq = DB::table('external_invoices as x')->leftJoin('families as f', 'f.id', '=', 'x.family_id')->leftJoin('centres as c', 'c.id', '=', 'f.centre_id')
                        ->where('x.agency_id', $agencyId)->whereNotIn('x.status', ['void', 'cancelled', 'draft', 'paid'])->where('x.balance_due', '>', 0.004);
                    if ($centreId) $xq->where('c.id', $centreId);
                    if ($to) $xq->whereDate('x.issued_at', '<=', $to);
                    foreach ($xq->select('x.family_id', 'x.due_at', 'x.balance_due', 'f.family_name', 'c.name as centre_name')->limit(5000)->get() as $x)
                        $add($x->family_id ?: 0, $x->family_name, $x->centre_name, 'Family (one payer)', 'f', $x->due_at, (float) $x->balance_due);
                }
                $rows = array_values($acc);
                usort($rows, fn ($a, $b) => [$b['Total'], $a['Family']] <=> [$a['Total'], $b['Family']]);
                foreach ($rows as &$r) { foreach (array_merge($B, ['Total']) as $c) $r[$c] = '$' . number_format($r[$c], 2); }
                unset($r);
                return [array_merge(['Family', 'Payer', 'Centre'], $B, ['Total', 'Invoices']), $rows];

            case 'invoices':
                // Invoices raised IN KiddieTrac.
                $q = DB::table('invoices as i')->join('families as f', 'f.id', '=', 'i.family_id')
                    ->join('centres as c', 'c.id', '=', 'i.centre_id')->where('c.agency_id', $agencyId);
                if ($centreId) $q->where('c.id', $centreId);
                if ($from) $q->whereDate('i.issued_at', '>=', $from);
                if ($to) $q->whereDate('i.issued_at', '<=', $to);

                // Status and balance are asked separately because they answer different
                // questions: "which invoices are voided" is not the same as "who owes us
                // money", and an invoice can be Open with nothing outstanding. Applied to
                // BOTH sources below, or the filter would quietly mean "native only".
                $statuses = array_values(array_filter(array_map(
                    fn ($x) => strtolower(trim($x)),
                    explode(',', (string) $statusCsv)
                )));
                $balance = strtolower((string) $balance);
                if ($statuses) $q->whereIn('i.status', $statuses);
                if ($balance === 'owing') $q->where('i.balance_due', '>', 0);
                if ($balance === 'settled') $q->where('i.balance_due', '<=', 0);
                $data = $q->select('f.id as family_id', 'i.invoice_number', 'i.issued_at', 'i.due_at', 'i.total', 'i.amount_paid', 'i.balance_due', 'i.status', 'f.family_name', 'c.name as centre')
                    ->orderByDesc('i.issued_at')->limit(5000)->get();
                $rows = array_map(fn ($r) => [
                    '_family_id' => (int) $r->family_id, 'Invoice' => $r->invoice_number, 'Family' => $r->family_name, 'Centre' => $r->centre,
                    'Issued' => $r->issued_at ? substr((string) $r->issued_at, 0, 10) : '—', 'Due' => $r->due_at ? substr((string) $r->due_at, 0, 10) : '—',
                    'Total' => '$' . number_format((float) $r->total, 2), 'Paid' => '$' . number_format((float) $r->amount_paid, 2),
                    'Balance' => '$' . number_format((float) $r->balance_due, 2), 'Status' => ucfirst((string) $r->status),
                    'Source' => 'KiddieTrac',
                ], $data->all());

                // And invoices MIRRORED from the platform the agency actually bills on.
                // iLearn's live invoices are all of this kind — 422 of them — and reading
                // only the native table is why this report came back empty for the one
                // agency with real billing in it.
                if (\Illuminate\Support\Facades\Schema::hasTable('external_invoices')) {
                    $eq = DB::table('external_invoices as x')
                        ->leftJoin('families as f', 'f.id', '=', 'x.family_id')
                        ->leftJoin('centres as c', 'c.id', '=', 'f.centre_id')
                        ->where('x.agency_id', $agencyId);
                    if ($centreId) $eq->where('c.id', $centreId);
                    if ($from) $eq->whereDate('x.issued_at', '>=', $from);
                    if ($to) $eq->whereDate('x.issued_at', '<=', $to);
                    if ($statuses) $eq->whereIn('x.status', $statuses);
                    if ($balance === 'owing') $eq->where('x.balance_due', '>', 0);
                    if ($balance === 'settled') $eq->where('x.balance_due', '<=', 0);
                    $ext = $eq->select('f.id as family_id', 'x.number', 'x.issued_at', 'x.due_at', 'x.total', 'x.amount_paid',
                            'x.balance_due', 'x.status', 'x.source_label', 'x.external_source',
                            'f.family_name', 'c.name as centre')
                        ->orderByDesc('x.issued_at')->limit(5000)->get();

                    foreach ($ext as $r) {
                        // The mirrored status is whatever the source last pushed, and it
                        // goes stale the moment a due date passes without another sync.
                        // Derived here so a bill that IS overdue reads as overdue.
                        $status = (string) $r->status;
                        if (! in_array(strtolower($status), ['paid', 'void'], true)
                            && (float) $r->balance_due > 0
                            && $r->due_at && substr((string) $r->due_at, 0, 10) < now($tz)->toDateString()) {
                            $status = 'overdue';
                        }
                        $rows[] = [
                            '_family_id' => (int) ($r->family_id ?? 0),
                            'Invoice' => $r->number,
                            // A mirrored invoice can outlive the family link, so say so
                            // rather than printing a blank cell somebody has to interpret.
                            'Family' => $r->family_name ?: '—',
                            'Centre' => $r->centre ?: '—',
                            'Issued' => $r->issued_at ? substr((string) $r->issued_at, 0, 10) : '—',
                            'Due' => $r->due_at ? substr((string) $r->due_at, 0, 10) : '—',
                            'Total' => '$' . number_format((float) $r->total, 2),
                            'Paid' => '$' . number_format((float) $r->amount_paid, 2),
                            'Balance' => '$' . number_format((float) $r->balance_due, 2),
                            'Status' => ucfirst($status),
                            'Source' => $r->source_label ?: ucfirst((string) ($r->external_source ?: 'External')),
                        ];
                    }
                    // Newest first across BOTH sources, or the mirrored ones would all sit
                    // in a block underneath and the report would read as two reports.
                    usort($rows, fn ($a, $b) => strcmp((string) $b['Issued'], (string) $a['Issued']));
                }
                return [['Invoice', 'Family', 'Centre', 'Issued', 'Due', 'Total', 'Paid', 'Balance', 'Status', 'Source'], $rows];

            case 'families':
                $q = DB::table('families as f')->join('centres as c', 'c.id', '=', 'f.centre_id')
                    ->where('c.agency_id', $agencyId)->whereNull('f.deleted_at');
                if ($centreId) $q->where('c.id', $centreId);
                $data = $q->select('f.id as family_id', 'f.family_name', 'f.primary_email', 'f.primary_phone', 'f.city', 'c.name as centre', 'f.autopay_enabled')
                    ->orderBy('f.family_name')->limit(5000)->get();
                $rows = array_map(fn ($r) => [
                    '_family_id' => (int) $r->family_id, 'Family' => $r->family_name, 'Email' => $r->primary_email ?: '—', 'Phone' => $r->primary_phone ?: '—',
                    'City' => $r->city ?: '—', 'Centre' => $r->centre, 'Autopay' => $r->autopay_enabled ? 'Yes' : 'No',
                ], $data->all());
                return [['Family', 'Email', 'Phone', 'City', 'Centre', 'Autopay'], $rows];

            case 'compliance':
                return $this->complianceRows($agencyId, $centreId, $from, $to);

            case 'staff_hours':
                // Educator clock-in/out lives in `time_punches` (the live clock
                // system) — NOT the legacy `time_entries` table, which is why this
                // report was empty. Columns: punched_in_at / punched_out_at.
                $q = DB::table('time_punches as t')->join('users as u', 'u.id', '=', 't.user_id')
                    ->join('centres as c', 'c.id', '=', 't.centre_id')->where('c.agency_id', $agencyId);
                // An educator gets their OWN timesheet and no one else's. Room scope is
                // beside the point here - a colleague's pay is not classroom business.
                if ($scope !== null) $q->where('t.user_id', $scope['user_id']);
                if ($centreId) $q->where('c.id', $centreId);
                if ($from) $q->where('t.punched_in_at', '>=', $fromUtc);
                if ($to) $q->where('t.punched_in_at', '<=', $toUtc);
                $data = $q->select('t.user_id', 't.punched_in_at', 't.punched_out_at', 't.out_reason', 'c.name as centre',
                        DB::raw("TRIM(CONCAT(u.first_name,' ',COALESCE(u.last_name,''))) as staff"))
                    ->orderByDesc('t.punched_in_at')->limit(5000)->get();
                $rows = array_map(function ($r) use ($tz) {
                    if ($r->punched_out_at) {
                        $mins = (strtotime((string) $r->punched_out_at) - strtotime((string) $r->punched_in_at)) / 60;
                        $hrs = number_format(max(0, $mins) / 60, 2) . ' h';
                    } else {
                        $hrs = 'On floor';
                    }
                    return [
                        '_user_id' => (int) $r->user_id, 'Staff' => $r->staff, 'Centre' => $r->centre, 'Date' => $this->localDate($r->punched_in_at, $tz),
                        'Clock in' => $this->localTime($r->punched_in_at, $tz),
                        // " (lunch)" / " (break)": the row closed for a break, the day went on (StaffBreaks, 2026-11-05).
                        'Clock out' => $this->localTime($r->punched_out_at, $tz) . (in_array($r->out_reason ?? null, ['lunch', 'break'], true) ? ' (' . $r->out_reason . ')' : ''),
                        'Hours' => $hrs,
                    ];
                }, $data->all());
                return [['Staff', 'Centre', 'Date', 'Clock in', 'Clock out', 'Hours'], $rows];

            case 'provider_daily':
                // Provider Daily Overview report — per child per day: attendance
                // window plus a tally of care logged (meals, naps, diapers, activities).
                $ceq = DB::table('check_events as ce')
                    ->join('rooms as r', 'r.id', '=', 'ce.room_id')
                    ->join('centres as c', 'c.id', '=', 'r.centre_id')
                    ->join('children as ch', 'ch.id', '=', 'ce.child_id')
                    ->where('c.agency_id', $agencyId);
                if ($centreId) $ceq->where('c.id', $centreId);
                if ($scopeRooms !== null) $ceq->whereIn('ce.room_id', $scopeRooms);   // an educator's rooms only
                if ($from) $ceq->where('ce.occurred_at', '>=', $fromUtc);
                if ($to) $ceq->where('ce.occurred_at', '<=', $toUtc);
                $ceRows = $ceq->select('ce.child_id', 'ce.event_type', 'ce.occurred_at', 'c.name as centre',
                        'ce.notes',
                        DB::raw("TRIM(CONCAT(ch.first_name,' ',COALESCE(ch.last_name,''))) as child"))
                    ->orderBy('ce.occurred_at')->limit(6000)->get();

                $days = [];
                foreach ($ceRows as $e) {
                    $d = $this->localDate($e->occurred_at, $tz);
                    $key = $e->child_id . '|' . $d;
                    if (! isset($days[$key])) {
                        $days[$key] = ['Date' => $d, 'Child' => $e->child, 'Centre' => $e->centre, '_cid' => $e->child_id,
                            'Check in' => '—', 'Check out' => '—', 'Meals' => 0, 'Naps' => 0, 'Diapers' => 0, 'Activities' => 0];
                    }
                    $days[$key]['_ev'][] = $e;
                }
                /* Every visit, not first in / last out (2026-11-05): "8:02 AM, 1:10 PM" in
                   one cell and "10:15 AM, 5:30 PM" in the other, a pair per visit. */
                foreach ($days as $key => $row) {
                    $v = \App\Support\ChildVisits::pair($row['_ev']);
                    $ins = []; $outs = [];
                    foreach ($v as $one) {
                        $ins[] = $one['in'] ? $this->localTime($one['in']->occurred_at, $tz) : '—';
                        /* Mark it, or a midnight row reads as though the child was
                           collected at 12:00 AM rather than closed by the nightly job. */
                        $outs[] = $one['out'] ? $this->localTime($one['out']->occurred_at, $tz) . \App\Support\SystemAction::label($one['out']->notes ?? null) : '—';
                    }
                    $days[$key]['Check in'] = $ins ? implode(', ', $ins) : '—';
                    $days[$key]['Check out'] = $outs ? implode(', ', $outs) : '—';
                    unset($days[$key]['_ev']);
                }
                // Tally care events (daily_events) for the same child-days.
                $deq = DB::table('daily_events as de')
                    ->join('children as ch', 'ch.id', '=', 'de.child_id')
                    ->join('families as f', 'f.id', '=', 'ch.family_id')
                    ->join('centres as c', 'c.id', '=', 'f.centre_id')
                    ->where('c.agency_id', $agencyId)
                    ->whereNull('de.deleted_at');
                if ($centreId) $deq->where('c.id', $centreId);
                if ($from) $deq->where('de.occurred_at', '>=', $fromUtc);
                if ($to) $deq->where('de.occurred_at', '<=', $toUtc);
                $deRows = $deq->select('de.child_id', 'de.event_type', 'de.occurred_at')->limit(20000)->get();
                foreach ($deRows as $e) {
                    $key = $e->child_id . '|' . $this->localDate($e->occurred_at, $tz);
                    if (! isset($days[$key])) continue; // only annotate days the child was present
                    switch ($e->event_type) {
                        case 'meal': case 'snack': $days[$key]['Meals']++; break;
                        case 'nap_start': $days[$key]['Naps']++; break;
                        case 'diaper': $days[$key]['Diapers']++; break;
                        case 'activity': $days[$key]['Activities']++; break;
                    }
                }
                // The OTHER care table. The care screen writes daily_care_logs while the
                // roster quick-log writes daily_events; counting only the second has been
                // under-stating every one of these columns. Report cards had the same
                // fault and the same fix.
                if (\Illuminate\Support\Facades\Schema::hasTable('daily_care_logs')) {
                    $clq = DB::table('daily_care_logs as cl')
                        ->join('children as ch', 'ch.id', '=', 'cl.child_id')
                        ->join('families as f', 'f.id', '=', 'ch.family_id')
                        ->join('centres as c', 'c.id', '=', 'f.centre_id')
                        ->where('c.agency_id', $agencyId);
                    if ($centreId) $clq->where('c.id', $centreId);
                    if ($from) $clq->where('cl.occurred_at', '>=', $fromUtc);
                    if ($to) $clq->where('cl.occurred_at', '<=', $toUtc);
                    $clRows = $clq->select('cl.child_id', 'cl.log_type', 'cl.occurred_at')->limit(20000)->get();
                    foreach ($clRows as $e) {
                        $key = $e->child_id . '|' . $this->localDate($e->occurred_at, $tz);
                        if (! isset($days[$key])) continue;   // same rule: only days the child was present
                        switch ($e->log_type) {
                            case 'meal': case 'snack': case 'bottle': $days[$key]['Meals']++; break;
                            case 'nap': $days[$key]['Naps']++; break;
                            case 'diaper': case 'bathroom': $days[$key]['Diapers']++; break;
                            case 'sunscreen': $days[$key]['Activities']++; break;
                        }
                    }
                }

                $rows = array_map(function ($r) {
                    $r['_child_id'] = (int) $r['_cid'];
                    unset($r['_cid']);
                    return $r;
                }, array_values($days));
                usort($rows, fn ($a, $b) => [$b['Date'], $a['Child']] <=> [$a['Date'], $b['Child']]);
                return [['Date', 'Child', 'Centre', 'Check in', 'Check out', 'Meals', 'Naps', 'Diapers', 'Activities'], $rows];

            case 'waitlist':
                $q = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
                    ->join('centres as c', 'c.id', '=', 'f.centre_id')->where('c.agency_id', $agencyId)
                    ->where('ch.enrollment_status', 'waitlist')->whereNull('ch.deleted_at');
                if ($centreId) $q->where('c.id', $centreId);
                $data = $q->select('ch.id as child_id', 'f.id as family_id', 'ch.first_name', 'ch.last_name', 'ch.date_of_birth', 'ch.applied_at', 'ch.expected_start_date', 'f.family_name', 'c.name as centre')
                    ->orderBy('ch.applied_at')->limit(5000)->get();
                $rows = array_map(fn ($r) => [
                    '_child_id' => (int) $r->child_id, '_family_id' => (int) $r->family_id,
                    'Child' => trim($r->first_name . ' ' . ($r->last_name ?? '')), 'DOB' => $r->date_of_birth ?: '—',
                    'Family' => $r->family_name, 'Centre' => $r->centre,
                    'Applied' => $r->applied_at ?: '—', 'Preferred start' => $r->expected_start_date ?: '—',
                    'Status' => 'Waiting', 'Source' => 'KiddieTrac',
                ], $data->all());

                // Enquiries taken on the platform the agency actually recruits on. A
                // WAITING child has no `children` row yet — that is the point of waiting —
                // so reading enrollment_status alone returned nothing for the one agency
                // with a real waiting list. All nine of iLearn's live here.
                if (\Illuminate\Support\Facades\Schema::hasTable('external_waitlist')) {
                    $ext = DB::table('external_waitlist')
                        ->where('agency_id', $agencyId)
                        ->whereNull('deleted_at')
                        ->orderByRaw('COALESCE(desired_start, created_at)')
                        ->limit(5000)
                        ->get(['child_name', 'child_dob', 'parent_name', 'area_of_interest', 'age_group',
                               'desired_start', 'status', 'source', 'external_source', 'created_at']);

                    foreach ($ext as $r) {
                        $rows[] = [
                            // A name is not guaranteed on an enquiry; showing the parent is
                            // more use than an empty cell nobody can act on.
                            'Child' => $r->child_name ?: ($r->parent_name ? $r->parent_name . "'s child" : '—'),
                            'DOB' => $r->child_dob ? substr((string) $r->child_dob, 0, 10) : '—',
                            'Family' => $r->parent_name ?: '—',
                            'Centre' => $r->area_of_interest ?: ($r->age_group ?: '—'),
                            'Applied' => $r->created_at ? substr((string) $r->created_at, 0, 10) : '—',
                            'Preferred start' => $r->desired_start ? substr((string) $r->desired_start, 0, 10) : '—',
                            'Status' => ucfirst((string) ($r->status ?: 'waiting')),
                            'Source' => self::sourceLabel($r->external_source ?: $r->source),
                        ];
                    }

                    // Oldest enquiry first across both sources — the whole point of a
                    // waiting list is the order people joined it.
                    usort($rows, fn ($a, $b) => strcmp((string) $a['Applied'], (string) $b['Applied']));
                }

                return [['Child', 'DOB', 'Family', 'Centre', 'Applied', 'Preferred start', 'Status', 'Source'], $rows];

            case 'immunizations':
                $q = DB::table('children as ch')->join('families as f', 'f.id', '=', 'ch.family_id')
                    ->join('centres as c', 'c.id', '=', 'f.centre_id')->where('c.agency_id', $agencyId)
                    ->where('ch.enrollment_status', 'enrolled')->whereNull('ch.deleted_at');
                if ($centreId) {
                    $q->where('c.id', $centreId);
                }
                $kids = $q->orderBy('ch.first_name')->limit(5000)
                    ->get(['ch.id', 'ch.first_name', 'ch.last_name', 'ch.date_of_birth', 'c.name as centre']);

                // The agency's own schedule. Required items only: an optional vaccine is
                // not something to chase a family about.
                $schedule = \Illuminate\Support\Facades\Schema::hasTable('immunization_schedule')
                    ? DB::table('immunization_schedule')->where('agency_id', $agencyId)
                        ->where('active', 1)->where('is_required', 1)
                        ->orderBy('due_at_age_months')->get()
                    : collect();

                $shots = DB::table('immunizations')
                    ->whereIn('child_id', $kids->pluck('id'))
                    ->get(['child_id', 'vaccine', 'dose_label', 'administered_on', 'next_due_on', 'exempt', 'exemption_reason']);
                $byChild = $shots->groupBy('child_id');

                $today = now();
                $rows = [];
                foreach ($kids as $k) {
                    $mine = $byChild->get($k->id, collect());
                    $exempt = $mine->firstWhere('exempt', 1);

                    $ageMonths = $k->date_of_birth
                        ? (int) \Illuminate\Support\Carbon::parse($k->date_of_birth)->diffInMonths($today)
                        : null;

                    // A dose counts as held when the same vaccine and the same dose NUMBER
                    // appear with a date. Matching on vaccine alone would mark a whole
                    // course complete after one shot; matching the raw labels fails,
                    // because the schedule writes "4th dose (booster)" where a record
                    // writes "4th dose" and "1 dose" where a record writes "1st".
                    $held = $mine->filter(fn ($s) => $s->administered_on)
                        ->map(fn ($s) => self::doseKey($s->vaccine, $s->dose_label))
                        ->all();

                    $overdue = [];
                    $upcoming = [];
                    if ($ageMonths !== null) {
                        foreach ($schedule as $item) {
                            $key = self::doseKey($item->vaccine, $item->dose_label);
                            if (in_array($key, $held, true)) {
                                continue;
                            }
                            $label = trim($item->vaccine . ' ' . ($item->dose_label ?? ''));
                            if ($ageMonths >= (int) $item->due_at_age_months) {
                                $overdue[] = $label;
                            } elseif ((int) $item->due_at_age_months - $ageMonths <= 3) {
                                // Within three months is near enough to tell a family about.
                                $upcoming[] = $label;
                            }
                        }
                    }

                    // A recorded next_due_on beats anything inferred: somebody entered it
                    // from the actual record.
                    $nextRecorded = $mine->filter(fn ($s) => $s->next_due_on)
                        ->sortBy('next_due_on')->first();

                    $status = $exempt ? 'Exempt'
                        : ($mine->isEmpty() ? 'Nothing on file'
                        : ($overdue ? 'Overdue' : ($upcoming ? 'Due soon' : 'Up to date')));

                    $rows[] = [
                        '_child_id' => (int) $k->id,
                        'Child' => trim($k->first_name . ' ' . ($k->last_name ?? '')),
                        'Centre' => $k->centre,
                        'Age' => $ageMonths === null ? '—' : $ageMonths . ' mo',
                        'Status' => $status,
                        'On file' => (string) $mine->filter(fn ($s) => $s->administered_on)->count(),
                        'Last dose' => optional($mine->filter(fn ($s) => $s->administered_on)
                            ->sortByDesc('administered_on')->first())->administered_on ?: '—',
                        'Overdue' => $overdue ? implode(', ', array_slice($overdue, 0, 4))
                            . (count($overdue) > 4 ? ' +' . (count($overdue) - 4) : '') : '—',
                        'Due soon' => $upcoming ? implode(', ', array_slice($upcoming, 0, 3)) : '—',
                        'Next due' => $nextRecorded ? substr((string) $nextRecorded->next_due_on, 0, 10) : '—',
                        'Exemption' => $exempt ? ($exempt->exemption_reason ?: 'On record') : '—',
                    ];
                }

                // Worst first: a report read top-down should start with the children
                // somebody has to do something about.
                $rank = ['Overdue' => 0, 'Nothing on file' => 1, 'Due soon' => 2, 'Up to date' => 3, 'Exempt' => 4];
                usort($rows, fn ($a, $b) => [$rank[$a['Status']] ?? 9, $a['Child']] <=> [$rank[$b['Status']] ?? 9, $b['Child']]);

                return [['Child', 'Centre', 'Age', 'Status', 'On file', 'Last dose', 'Overdue', 'Due soon', 'Next due', 'Exemption'], $rows];

            case 'headcounts':
                /* Same scope as the Headcounts screen: an educator sees their rooms' counts
                   and any count they took themselves (an outing has no room). */
                $q = DB::table('headcounts as h')->join('centres as c', 'c.id', '=', 'h.centre_id')
                    ->leftJoin('rooms as r', 'r.id', '=', 'h.room_id')
                    ->leftJoin('field_trips as t', 't.id', '=', 'h.field_trip_id')
                    ->leftJoin('users as u', 'u.id', '=', 'h.taken_by')
                    ->where('h.agency_id', $agencyId)->where('c.agency_id', $agencyId);
                if ($scopeRooms !== null) {
                    $selfId = (int) ($scope['user_id'] ?? 0);
                    $q->where(fn ($w) => $w->whereIn('h.room_id', $scopeRooms)->orWhere('h.taken_by', $selfId));
                }
                if ($centreId) $q->where('h.centre_id', $centreId);
                if ($from) $q->where('h.taken_at', '>=', $fromUtc);
                if ($to) $q->where('h.taken_at', '<=', $toUtc);
                $data = $q->orderBy('h.taken_at')->limit(5000)->get(['h.taken_at', 'h.context', 'h.location', 'h.note', 'h.expected_count', 'h.counted_count',
                    'h.all_accounted', 'h.missing_child_ids', 'h.alerted_at', 'h.resolved_at', 'h.resolution_note',
                    'c.name as centre', 'r.name as room', 't.title as trip',
                    DB::raw("TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) as taken_by")]);
                $missIds = [];
                foreach ($data as $r) { foreach (json_decode((string) $r->missing_child_ids, true) ?: [] as $i) $missIds[] = (int) $i; }
                $kidNames = $missIds ? DB::table('children')->whereIn('id', array_unique($missIds))
                    ->get(['id', 'first_name', 'last_name'])
                    ->mapWithKeys(fn ($c) => [(int) $c->id => trim($c->first_name . ' ' . mb_substr((string) $c->last_name, 0, 1) . '.')])->all() : [];
                $moments = \App\Http\Controllers\Api\HeadcountController::CONTEXTS;
                $rows = array_map(function ($r) use ($tz, $kidNames, $moments) {
                    $miss = array_map(fn ($i) => $kidNames[(int) $i] ?? ('#' . $i), json_decode((string) $r->missing_child_ids, true) ?: []);
                    $follow = [];
                    if ($r->alerted_at) $follow[] = 'Alerted ' . $this->localTime($r->alerted_at, $tz);
                    if ($r->resolved_at) $follow[] = 'Found ' . $this->localTime($r->resolved_at, $tz) . ($r->resolution_note ? ' - ' . $r->resolution_note : '');
                    if (! $r->all_accounted && ! $r->resolved_at) $follow[] = 'OPEN';
                    return [
                        'Date' => $this->localDate($r->taken_at, $tz), 'Time' => $this->localTime($r->taken_at, $tz),
                        'Centre' => $r->centre, 'Room / outing' => $r->room ?: (($r->trip ?: 'Walk / outing') . ($r->location ? ' (' . $r->location . ')' : '')),
                        'Moment' => $moments[$r->context] ?? ucfirst(str_replace('_', ' ', (string) $r->context)),
                        'Expected' => (int) $r->expected_count, 'Counted' => (int) $r->counted_count,
                        'Result' => $r->all_accounted ? 'All accounted for' : 'Not all seen',
                        'Not seen' => $miss ? implode(', ', $miss) : '-',
                        'Counted by' => trim((string) $r->taken_by) ?: '-',
                        'Follow-up' => $follow ? implode('; ', $follow) : '-',
                        'Note' => $r->note ?: '-',
                    ];
                }, $data->all());
                return [['Date', 'Time', 'Centre', 'Room / outing', 'Moment', 'Expected', 'Counted', 'Result', 'Not seen', 'Counted by', 'Follow-up', 'Note'], $rows];

            case 'incidents':
                $q = DB::table('incidents as inc')->join('children as ch', 'ch.id', '=', 'inc.child_id')
                    ->join('families as f', 'f.id', '=', 'ch.family_id')->join('centres as c', 'c.id', '=', 'f.centre_id')
                    ->where('c.agency_id', $agencyId);
                if ($scopeRooms !== null) $q->whereIn('ch.id', $scopedChildIds);
                if ($centreId) $q->where('c.id', $centreId);
                if ($from) $q->where('inc.occurred_at', '>=', $fromUtc);
                if ($to) $q->where('inc.occurred_at', '<=', $toUtc);
                $data = $q->select('ch.id as child_id', 'inc.occurred_at', 'inc.incident_type', 'inc.severity', 'inc.location', 'inc.status',
                        DB::raw("TRIM(CONCAT(ch.first_name,' ',COALESCE(ch.last_name,''))) as child"), 'c.name as centre')
                    ->orderByDesc('inc.occurred_at')->limit(5000)->get();
                $rows = array_map(fn ($r) => [
                    '_child_id' => (int) $r->child_id, 'Date' => $this->localDate($r->occurred_at, $tz), 'Child' => $r->child, 'Centre' => $r->centre,
                    'Type' => ucfirst(str_replace('_', ' ', (string) $r->incident_type)), 'Severity' => ucfirst((string) $r->severity),
                    'Location' => $r->location ?: '—', 'Status' => ucfirst((string) ($r->status ?: 'open')),
                ], $data->all());
                return [['Date', 'Child', 'Centre', 'Type', 'Severity', 'Location', 'Status'], $rows];

            case 'observations':
                $q = DB::table('observations as o')->join('children as ch', 'ch.id', '=', 'o.child_id')
                    ->join('families as f', 'f.id', '=', 'ch.family_id')->join('centres as c', 'c.id', '=', 'f.centre_id')
                    ->leftJoin('users as u', 'u.id', '=', 'o.recorded_by_id')->where('c.agency_id', $agencyId);
                if ($scopeRooms !== null) $q->whereIn('ch.id', $scopedChildIds);
                if ($centreId) $q->where('c.id', $centreId);
                if ($from) $q->where('o.observed_at', '>=', $fromUtc);
                if ($to) $q->where('o.observed_at', '<=', $toUtc);
                $data = $q->select('ch.id as child_id', 'o.observed_at', 'o.domain', 'o.title', 'c.name as centre',
                        DB::raw("TRIM(CONCAT(ch.first_name,' ',COALESCE(ch.last_name,''))) as child"),
                        DB::raw("TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) as educator"))
                    ->orderByDesc('o.observed_at')->limit(5000)->get();
                $rows = array_map(fn ($r) => [
                    '_child_id' => (int) $r->child_id, 'Date' => $this->localDate($r->observed_at, $tz), 'Child' => $r->child,
                    'Domain' => ucfirst(str_replace('_', ' ', (string) $r->domain)), 'Title' => $r->title,
                    'Centre' => $r->centre, 'Educator' => trim((string) $r->educator) ?: '—',
                ], $data->all());
                return [['Date', 'Child', 'Domain', 'Title', 'Centre', 'Educator'], $rows];

            case 'tours':
                $q = DB::table('tour_bookings as t')->leftJoin('centres as c', 'c.id', '=', 't.centre_id')
                    ->where('t.agency_id', $agencyId);
                if ($centreId) $q->where('t.centre_id', $centreId);
                if ($from) $q->where('t.tour_at', '>=', $fromUtc);
                if ($to) $q->where('t.tour_at', '<=', $toUtc);
                $data = $q->select('t.tour_at', 't.parent_name', 't.parent_email', 't.parent_phone', 't.child_age_months', 't.status', 'c.name as centre')
                    ->orderByDesc('t.tour_at')->limit(5000)->get();
                $rows = array_map(fn ($r) => [
                    'Tour date' => $this->localDate($r->tour_at, $tz), 'Parent' => $r->parent_name ?: '—',
                    'Email' => $r->parent_email ?: '—', 'Phone' => $r->parent_phone ?: '—',
                    'Child age (mo)' => $r->child_age_months ?: '—', 'Centre' => $r->centre ?: '—',
                    'Status' => ucfirst((string) ($r->status ?: 'requested')),
                ], $data->all());
                return [['Tour date', 'Parent', 'Email', 'Phone', 'Child age (mo)', 'Centre', 'Status'], $rows];
        }
        return [[], []];
    }

    /** Families on a by-family sheet, for the screen's picker: [{id, name}]. Set by attendanceFeesRows(). */
    private array $familyOptions = [];

    /** "2 Mo" - a day column of the monthly attendance sheets. Printed as the day over its weekday. */
    private const DAY_COL = '/^(\d{1,2}) ([A-Z][a-z])$/';

    /**
     * Monthly attendance & fees (App\Support\MonthlyAttendance) as report rows: the whole sheet, or by family.
     * The month is the one $from falls in (this month without one). No centre: every open centre, with a Centre column.
     * By family: rows grouped family by family, each closed by a "Family total" line naming the parent who signs; a
     * family_id on the request narrows it to that family.
     */
    private function attendanceFeesRows(bool $byFamily, int $agencyId, ?int $centreId, ?string $from): array
    {
        $today = \Illuminate\Support\Carbon::parse(\App\Support\AgencyTime::today($agencyId))->format('Y-m');
        $month = $from && preg_match('/^\d{4}-\d{2}/', $from) ? substr($from, 0, 7) : $today;
        abort_if($month > $today, 422, 'That month has not started yet.');
        $familyId = $byFamily ? (int) request()->query('family_id', 0) : 0;
        // One centre, or every open centre of the agency (centreScopedCentre() already narrowed a director).
        $cids = $centreId ? [$centreId] : \App\Support\Live::centreIds($agencyId);
        $names = DB::table('centres')->whereIn('id', $cids ?: [0])->orderBy('name')->pluck('name', 'id')->all();
        $many = count($names) > 1;
        $dayCols = []; $kids = [];
        foreach ($names as $cid => $cname) {
            $b = \App\Support\MonthlyAttendance::build($agencyId, (int) $cid, $month);
            $cols = array_map(fn ($x) => $x['d'] . ' ' . $x['dow'], $b['days']);
            if (count($cols) > count($dayCols)) $dayCols = $cols;
            foreach ($b['children'] as $c) { $c['_centre'] = $cname; $c['_cols'] = $cols; $kids[] = $c; }
        }
        $row = function (array $c) use ($many) {
            $r = ($many ? ['Centre' => $c['_centre']] : []) + ['Parent signature' => '', 'Last' => $c['last_name'], 'First' => $c['first_name']];
            foreach ($c['_cols'] as $i => $col) $r[$col] = $c['cells'][$i];
            return $r + ['Hours' => $c['hours'], 'Parent fees' => number_format($c['parent_fees'], 2, '.', ''),
                'Gov. fees' => number_format($c['gov_fees'], 2, '.', ''), 'Total fees' => number_format($c['total_fees'], 2, '.', ''), 'Space type' => $c['space_type']];
        };
        $tail = ['Hours', 'Parent fees', 'Gov. fees', 'Total fees', 'Space type'];

        if (! $byFamily) {
            return [array_merge($many ? ['Centre'] : [], ['Parent signature', 'Last', 'First'], $dayCols, $tail), array_map($row, $kids)];
        }

        // Family name and the parent who signs (the primary guardian, else the first one on file).
        $famIds = array_values(array_unique(array_map(fn ($c) => (int) $c['family_id'], $kids)));
        $fams = DB::table('families')->whereIn('id', $famIds ?: [0])->pluck('family_name', 'id')->all();
        $parents = [];
        foreach (DB::table('guardians as g')->join('users as u', 'u.id', '=', 'g.user_id')->whereIn('g.family_id', $famIds ?: [0])
            ->orderByDesc('g.is_primary')->orderBy('g.id')->get(['g.family_id', 'u.first_name', 'u.last_name']) as $g) {
            $parents[(int) $g->family_id] ??= trim($g->first_name . ' ' . $g->last_name);
        }
        $refs = \App\Support\RefCode::families($famIds);
        $label = fn ($f) => trim((string) ($fams[$f] ?? '')) ?: ('Family ' . ($refs[$f] ?? ''));
        $this->familyOptions = collect($famIds)->map(fn ($f) => ['id' => $f, 'name' => $label($f) . (isset($parents[$f]) ? ' (' . $parents[$f] . ')' : '')])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
        if ($familyId) {
            abort_unless(in_array($familyId, $famIds, true), 404, 'That family has no children on this sheet for the month.');
            $kids = array_values(array_filter($kids, fn ($c) => (int) $c['family_id'] === $familyId));
        }
        $byFam = [];
        foreach ($kids as $c) $byFam[(int) $c['family_id']][] = $c;
        uksort($byFam, fn ($a, $b) => strnatcasecmp($label($a), $label($b)));
        $rows = [];
        foreach ($byFam as $f => $list) {
            foreach ($list as $c) $rows[] = ['Family' => $label($f), 'Parent / guardian' => $parents[$f] ?? ''] + $row($c);
            $sum = fn ($k) => array_sum(array_map(fn ($c) => (float) $c[$k], $list));
            $rows[] = ['Family' => $label($f), 'Parent / guardian' => $parents[$f] ?? '', 'Parent signature' => '', 'Last' => 'Family total',
                'Hours' => round($sum('hours'), 2), 'Parent fees' => number_format($sum('parent_fees'), 2, '.', ''),
                'Gov. fees' => number_format($sum('gov_fees'), 2, '.', ''), 'Total fees' => number_format($sum('total_fees'), 2, '.', '')];
        }

        return [array_merge(['Family', 'Parent / guardian'], $many ? ['Centre'] : [], ['Parent signature', 'Last', 'First'], $dayCols, $tail), $rows];
    }

    /**
     * OCCMS reporting's sheets as report rows (see cannedDefs): the month $from falls in (this month without one); one
     * centre, or every open centre with a Centre column (centreScopedCentre() already narrowed a director). The same
     * App\Support\OccmsRoa builders as the OCCMS screen and its CSVs, so the two never disagree.
     */
    private function occmsRows(string $type, int $agencyId, ?int $centreId, ?string $from): array
    {
        abort_unless(\App\Support\OccmsRoa::applies($agencyId), 404, 'OCCMS reporting is for Ontario agencies.');
        $today = \Illuminate\Support\Carbon::parse(\App\Support\AgencyTime::today($agencyId))->format('Y-m');
        $month = $from && preg_match('/^\d{4}-\d{2}/', $from) ? substr($from, 0, 7) : $today;
        abort_if($month > $today, 422, 'That month has not started yet.');
        $cids = $centreId ? [$centreId] : \App\Support\Live::centreIds($agencyId);
        $names = DB::table('centres')->whereIn('id', $cids ?: [0])->orderBy('name')->pluck('name', 'id')->all();
        $many = count($names) > 1;
        $lead = fn ($cname) => $many ? ['Centre' => $cname] : [];
        $cols = []; $rows = [];

        if ($type === 'occms_cwelcc') {
            $cols = array_merge($many ? ['Centre'] : [], ['Age group', 'Enrolled', 'CWELCC eligible', 'Not eligible', 'Date of birth missing', 'Family enrolled in CWELCC']);
            foreach ($names as $cid => $cname) {
                $c = \App\Support\OccmsRoa::cwelcc($agencyId, (int) $cid, $month);
                $line = fn ($label, $r) => $lead($cname) + ['Age group' => $label, 'Enrolled' => $r['enrolled'], 'CWELCC eligible' => $r['eligible'],
                    'Not eligible' => $r['not_eligible'], 'Date of birth missing' => $r['unknown'], 'Family enrolled in CWELCC' => $r['family_enrolled']];
                foreach ($c['rows'] as $r) $rows[] = $line($r['label'], $r);
                if ($c['rows']) $rows[] = $line('Total', $c['totals']);
            }

            return [$cols, $rows];
        }

        $codes = array_keys(\App\Support\OccmsRoa::CODES);
        foreach ($names as $cid => $cname) {
            $b = \App\Support\OccmsRoa::build($agencyId, (int) $cid, $month);
            if ($type === 'occms_capacity') {
                foreach ($b['capacity']['rows'] as $r) {
                    $rows[] = $lead($cname) + ['Age group' => $r['label'], 'Licensed capacity' => $r['licensed'], 'Operating capacity' => $r['operating'],
                        'Enrolled' => $r['enrolled'], 'Fee subsidy' => $r['subsidized'], 'Vacancies' => $r['vacancies'], 'As of' => $b['capacity']['as_of']];
                }
                continue;
            }
            $dayCols = array_map(fn ($x) => $x['d'] . ' ' . $x['dow'], $b['days']);
            if (count($dayCols) > count($cols)) $cols = $dayCols;
            $refs = \App\Support\RefCode::children(array_column($b['children'] ?? [], 'child_id'));
            foreach ($b['children'] as $c) {
                $r = $lead($cname) + ['Child' => $c['name'], 'Child ID' => $refs[(int) ($c['child_id'] ?? 0)] ?? '', 'Case / subsidy number' => (string) $c['case_number'],
                    'Date of birth' => (string) $c['dob'], 'Age group' => \App\Support\OccmsRoa::AGE_GROUPS[$c['age_group']] ?? ''];
                foreach ($dayCols as $i => $col) $r[$col] = $c['codes'][$i] ?? '';
                foreach ($codes as $k) $r[$k] = (int) ($c['totals'][$k] ?? 0);
                $rows[] = $r + ['Absences this month' => $c['absences_month'], 'Absences year to date' => $c['ytd_used'],
                    'Allowance' => $c['allowance'] ?? '', 'Remaining' => $c['remaining'] ?? ''];
            }
        }
        if ($type === 'occms_capacity') {
            return [array_merge($many ? ['Centre'] : [], ['Age group', 'Licensed capacity', 'Operating capacity', 'Enrolled', 'Fee subsidy', 'Vacancies', 'As of']), $rows];
        }

        return [array_merge($many ? ['Centre'] : [], ['Child', 'Child ID', 'Case / subsidy number', 'Date of birth', 'Age group'], $cols, $codes,
            ['Absences this month', 'Absences year to date', 'Allowance', 'Remaining']), $rows];
    }

    public function cannedPdf(Request $request)
    {
        $type = (string) $request->query('type', '');
        $defs = self::cannedDefs();
        abort_unless(isset($defs[$type]), 404, 'Unknown report type.');
        $this->guardRole($request, $type);
        $from = $request->query('from') ?: null;
        $to   = $request->query('to') ?: null;
        $agencyId = $this->resolveAgencyId($request);
        $centreId = $request->query('centre_id') ? (int) $request->query('centre_id') : null;
        if ($centreId && ! DB::table('centres')->where('id', $centreId)->where('agency_id', $agencyId)->exists()) {
            $centreId = null;
        }
        $scope = $this->educatorScope($request, $agencyId);
        $this->guardScopedType($scope, $type);
        if ($scope !== null) {
            // An educator narrows by ROOM. centre_id is ignored outright rather than
            // validated: honouring it would let a caller widen a room-scoped report
            // back out to a centre, which is exactly what this scope exists to stop.
            $centreId = null;
            $roomId = (int) $request->query('room_id');
            if ($roomId && in_array($roomId, $scope['room_ids'], true)) {
                $scope['room_ids'] = [$roomId];
            }
        } else {
            $centreId = $this->centreScopedCentre($request, $agencyId, $centreId);
        }
        [$columns, $rows] = $this->cannedRows($type, $agencyId, $centreId, $from, $to,
            $request->query('status'), $request->query('balance'), $scope);
        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $centre = $centreId ? DB::table('centres')->where('id', $centreId)->first() : null;
        $pdf = $this->reportPdf($defs[$type], $columns, $rows, $agency, $centre, $from, $to, $this->producedBy($request));
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $type . '-' . \App\Support\AgencyTime::today() . '.pdf"',
        ]);
    }

    public function cannedXlsx(Request $request, XlsxExportService $xlsx)
    {
        $type = (string) $request->query('type', '');
        $defs = self::cannedDefs();
        abort_unless(isset($defs[$type]), 404, 'Unknown report type.');
        $this->guardRole($request, $type);
        $from = $request->query('from') ?: null;
        $to   = $request->query('to') ?: null;
        $agencyId = $this->resolveAgencyId($request);
        $centreId = $request->query('centre_id') ? (int) $request->query('centre_id') : null;
        if ($centreId && ! DB::table('centres')->where('id', $centreId)->where('agency_id', $agencyId)->exists()) {
            $centreId = null;
        }
        $scope = $this->educatorScope($request, $agencyId);
        $this->guardScopedType($scope, $type);
        if ($scope !== null) {
            // An educator narrows by ROOM. centre_id is ignored outright rather than
            // validated: honouring it would let a caller widen a room-scoped report
            // back out to a centre, which is exactly what this scope exists to stop.
            $centreId = null;
            $roomId = (int) $request->query('room_id');
            if ($roomId && in_array($roomId, $scope['room_ids'], true)) {
                $scope['room_ids'] = [$roomId];
            }
        } else {
            $centreId = $this->centreScopedCentre($request, $agencyId, $centreId);
        }
        [$columns, $rows] = $this->cannedRows($type, $agencyId, $centreId, $from, $to,
            $request->query('status'), $request->query('balance'), $scope);
        $centre = $centreId ? DB::table('centres')->where('id', $centreId)->first() : null;

        // Column headers double as row keys (cannedRows keys rows by display header).
        // A monthly sheet's day column ("2 Mo") is headed by its day number, as on a hand-kept sheet.
        $cols = array_map(fn ($c) => ['header' => preg_match(self::DAY_COL, (string) $c, $dm) ? $dm[1] : $c, 'key' => $c], $columns);
        $title = $defs[$type]['title']
            . ($centre ? ' — ' . $centre->name : '')
            . (($from || $to) ? ' (' . ($from ?: '…') . ' to ' . ($to ?: '…') . ')' : '');
        $filename = $type . '-' . \App\Support\AgencyTime::today() . '.xlsx';

        return $xlsx->download($agencyId, $title, $filename, $cols, $rows, ['generated_by' => $this->producedBy($request)]);
    }

    /**
     * POST /exports/log {title, format: csv|print, row_count, screen} - an export or printout made ON THE DEVICE
     * (2026-12-03, "Lloydene is exporting a table but no idea which section or table"). A CSV is built in the browser
     * and a printout never reaches the server, so neither was in the audit log at all. Nothing is done here: the
     * request itself is the record (AuditActivity names it from the body: "Children · CSV · 245 rows · on Children").
     */
    public function exportLog(Request $request): \Illuminate\Http\Response
    {
        $request->validate([
            'title' => 'nullable|string|max:140',
            'format' => 'required|in:csv,print',
            'row_count' => 'nullable|integer|min:0|max:1000000',
            'screen' => 'nullable|string|max:120',
        ]);

        return response()->noContent();
    }

    /**
     * Generic table export used by the bottom CSV/PDF/Excel bar on any data
     * table. The frontend posts the table's headers + rows; we render a branded,
     * confidential .xlsx (PhpSpreadsheet) or .pdf (dompdf) — same look as the
     * canned reports.
     */
    public function tableExport(Request $request, XlsxExportService $xlsx)
    {
        $data = $request->validate([
            'title'   => 'nullable|string|max:140',
            'format'  => 'required|in:xlsx,pdf',
            'columns' => 'required|array|min:1|max:40',
            'rows'    => 'nullable|array|max:5000',
            'brand'   => 'nullable|in:platform',
        ]);
        $agencyId = $this->resolveAgencyId($request);
        /* KIDDIETRAC'S OWN FIGURES CARRY KIDDIETRAC'S BRAND (2026-11-01, Anthony: "the superadmin reports - why is
           it being produced with the ilearn logo as this is a kiddietrac report? - full sweep"). An export was
           always branded with the ACTIVE agency, so a superadmin working inside iLearn got iLearn's logo on the
           sales, leads, MRR and every other platform table. Platform and Sales screens now ask for the platform
           brand; it is honoured only for an active platform_admin (anyone else keeps their agency's). */
        $platform = ($data['brand'] ?? '') === 'platform' && $request->user()
            && DB::table('role_assignments')->where('user_id', $request->user()->id)->where('role', 'platform_admin')->where('active', 1)->exists();
        $columns  = array_values(array_map(fn ($h) => (string) $h, $data['columns']));
        $title    = trim($data['title'] ?? '') ?: 'Report';
        $keyed = [];
        foreach (($data['rows'] ?? []) as $row) {
            $row = array_values((array) $row);
            $r = [];
            foreach ($columns as $i => $h) { $r[$h] = isset($row[$i]) ? (string) $row[$i] : ''; }
            $keyed[] = $r;
        }
        $base = trim(preg_replace('/[^a-z0-9]+/i', '-', strtolower($title)), '-') ?: 'report';

        if ($data['format'] === 'xlsx') {
            $cols = array_map(fn ($h) => ['header' => $h, 'key' => $h], $columns);
            return $xlsx->download($agencyId, $title, $base . '-' . \App\Support\AgencyTime::today() . '.xlsx', $cols, $keyed, ['generated_by' => $this->producedBy($request), 'platform' => $platform]);
        }

        $agency = $platform
            ? (object) ['name' => 'KiddieTrac', 'brand_primary_color' => '#1F6080', 'brand_logo_url' => '/storage/logo-wordmark.png', 'logo_url' => null]
            : DB::table('agencies')->where('id', $agencyId)->first();
        $pdf = $this->reportPdf(['title' => $title, 'icon' => '📄'], $columns, $keyed, $agency, null, null, null, $this->producedBy($request));
        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $base . '-' . \App\Support\AgencyTime::today() . '.pdf"',
        ]);
    }

    /**
     * Build a canned report as PDF and/or CSV bytes for out-of-request use
     * (scheduled email delivery). Reuses the exact same data + branded layout
     * as the interactive canned reports.
     *
     * @return array{ok:bool,title:string,count:int,pdf:?string,csv:?string,filename_base:string}
     */
    public function buildScheduledReport(int $agencyId, string $type, ?int $centreId, ?string $from, ?string $to, string $by = 'Scheduled report'): array
    {
        $defs = self::cannedDefs();
        if (! isset($defs[$type])) {
            return ['ok' => false, 'title' => $type, 'count' => 0, 'pdf' => null, 'csv' => null, 'filename_base' => $type];
        }
        if ($centreId && ! DB::table('centres')->where('id', $centreId)->where('agency_id', $agencyId)->exists()) {
            $centreId = null;
        }
        [$columns, $rows] = $this->cannedRows($type, $agencyId, $centreId, $from, $to,
            null, null);   /* no $request here — this runs from the scheduler, not an HTTP
               call. These are the interactive screen's optional query-string
               filters; null means "no extra filter", which is what a whole
               agency's scheduled report wants. Referencing $request threw on
               every run, so these reports silently never sent. */
        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $centre = $centreId ? DB::table('centres')->where('id', $centreId)->first() : null;

        // PDF (same renderer as cannedPdf)
        $pdf = $this->reportPdf($defs[$type], $columns, $rows, $agency, $centre, $from, $to, $by);

        // CSV (rows are keyed by display header)
        $enc = fn ($v) => '"' . str_replace('"', '""', (string) $v) . '"';
        $csv = implode(',', array_map($enc, $columns)) . "\r\n";
        foreach ($rows as $r) {
            $csv .= implode(',', array_map(fn ($c) => $enc($r[$c] ?? ''), $columns)) . "\r\n";
        }

        return [
            'ok' => true,
            'title' => $defs[$type]['title'],
            'count' => count($rows),
            'pdf' => $pdf,
            'csv' => $csv,
            'filename_base' => $type . '-' . \App\Support\AgencyTime::today(),
        ];
    }

    private function producedBy(Request $request): string
    {
        $u = $request->user();
        if (! $u) return 'a signed-in user';
        $name = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
        return $name !== '' ? $name : ($u->email ?? 'a signed-in user');
    }

    /**
     * A REPORT PDF OF ANY LENGTH (2026-11-02, support ticket #209: iLearn's 30-day Attendance PDF - 482 rows, 29
     * pages - died four times with "Allowed memory size of 268435456 bytes exhausted").
     *
     * dompdf keeps every frame of the document in memory until output: measured ~0.3 MB per row here (482 rows =
     * 329 MB as one table, 191 MB split into short tables), so any report of a few months crossed the 256 MB limit
     * however the HTML was written. Now: up to PDF_BATCH rows render as before (one dompdf); more are rendered
     * PDF_BATCH rows at a time - each batch its own dompdf, freed before the next - and the parts are joined with
     * FPDI. Memory stays flat whatever the length. The header (logo, title, range, total rows) is on the first part,
     * the confidential footer on the last; every page repeats the column headings.
     */
    private const PDF_BATCH = 150;

    private function reportPdf(array $def, array $columns, array $rows, $agency, $centre, ?string $from, ?string $to, string $by = ''): string
    {
        $render = function (string $html): string {
            $dompdf = new \App\Support\KtDompdf(['isRemoteEnabled' => true, 'defaultFont' => 'DejaVu Sans']);
            $dompdf->setPaper('letter', 'landscape');
            $dompdf->loadHtml($html);
            $dompdf->render();
            $out = $dompdf->output();
            unset($dompdf);
            gc_collect_cycles();
            return $out;
        };
        $total = count($rows);
        if ($total <= self::PDF_BATCH) {
            return $render($this->cannedHtml($def, $columns, $rows, $agency, $centre, $from, $to, $by));
        }

        $chunks = array_chunk($rows, self::PDF_BATCH);
        $last = count($chunks) - 1;
        $merged = new \setasign\Fpdi\Fpdi();
        $tmp = [];
        try {
            foreach ($chunks as $i => $chunk) {
                $f = tempnam(sys_get_temp_dir(), 'ktrpt');
                $tmp[] = $f;
                file_put_contents($f, $render($this->cannedHtml($def, $columns, $chunk, $agency, $centre, $from, $to, $by,
                    ['first' => $i === 0, 'last' => $i === $last, 'total' => $total])));
                $pages = $merged->setSourceFile($f);
                for ($p = 1; $p <= $pages; $p++) {
                    $tpl = $merged->importPage($p);
                    $size = $merged->getTemplateSize($tpl);
                    $merged->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $merged->useTemplate($tpl);
                }
            }
            return $merged->Output('S');
        } finally {
            foreach ($tmp as $f) @unlink($f);
        }
    }

    /** $part (reportPdf batches): ['first' => bool, 'last' => bool, 'total' => int]; null = the whole report. */
    private function cannedHtml(array $def, array $columns, array $rows, $agency, $centre, ?string $from, ?string $to, string $by = '', ?array $part = null): string
    {
        $first = $part === null || ! empty($part['first']);
        $lastPart = $part === null || ! empty($part['last']);
        $totalRows = $part['total'] ?? count($rows);
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
        $color = ($agency && $agency->brand_primary_color) ? $agency->brand_primary_color : '#1F6080';
        $range = ($from || $to) ? (($from ?: '…') . ' to ' . ($to ?: '…')) : 'All dates';
        // Embed the agency's white-label logo as a base64 data URI read from the
        // local file — dompdf can't reliably fetch the relative /storage/... URL,
        // which is why logos were missing from the PDF. Falls back to an absolute
        // URL (dompdf has isRemoteEnabled) if the local file can't be located.
        $logoHtml = '';
        if ($agency) {
            $logo = $agency->brand_logo_url ?: $agency->logo_url;
            if ($logo) {
                $src = null;
                $rel = ltrim(parse_url($logo, PHP_URL_PATH) ?: $logo, '/');
                foreach ([public_path($rel), storage_path('app/public/' . preg_replace('#^storage/#', '', $rel))] as $fp) {
                    if (@is_file($fp) && ($bin = @file_get_contents($fp)) !== false) {
                        $mime = function_exists('mime_content_type') ? (@mime_content_type($fp) ?: 'image/png') : 'image/png';
                        $src = 'data:' . $mime . ';base64,' . base64_encode($bin);
                        break;
                    }
                }
                if (! $src) {
                    $src = (strpos($logo, 'http') === 0) ? $logo : ('https://app.kiddietrac.com' . ($logo[0] === '/' ? '' : '/') . $logo);
                }
                $logoHtml = '<img src="' . $e($src) . '" style="height:38px;vertical-align:middle;margin-right:8px;">';
            }
        }
        // The same palette the Reports screen uses (statusTint in screen-reports.js), in
        // the same order. A printed report that disagreed with the screen about which
        // invoices are overdue would be worse than printing no colour at all.
        $tint = function ($v) {
            $t = trim((string) $v);
            $map = [
                ['/^(paid|settled|complete|completed|approved|present|active)/i', '#DCFCE7', '#15803D'],
                ['/^(overdue|failed|declined|rejected|denied|absent|expired|breach)/i', '#FEE2E2', '#B91C1C'],
                ['/^(pending|awaiting|partial|partially|due|unpaid|draft|absence)/i', '#FEF3C7', '#B45309'],
                ['/^(open|sent|issued|scheduled|in progress|processing|invited)/i', '#E0F2FE', '#0369A1'],
                ['/^(void|cancelled|canceled|archived|closed|inactive|withdrawn)/i', '#F1F5F9', '#64748B'],
            ];
            foreach ($map as [$re, $bg, $fg]) {
                if (preg_match($re, $t)) {
                    return [$bg, $fg];
                }
            }

            return ['#EEF2F7', '#334155'];   // unrecognised stays neutral, implying nothing
        };

        $th = '';
        foreach ($columns as $c) $th .= preg_match(self::DAY_COL, (string) $c, $dm) ? '<th class="dc">' . $dm[1] . '<br>' . $dm[2] . '</th>' : '<th>' . $e($c) . '</th>';
        $tr = '';
        if ($rows) {
            $i = 0;
            foreach ($rows as $row) {
                $bg = ($i % 2) ? '#F5F8FB' : '#FFFFFF';
                $i++;
                $famTotal = ($row['Last'] ?? null) === 'Family total';   // the by-family sheet's closing line for a family
                if ($famTotal) $bg = '#EEF4F8';
                $tds = '';
                foreach ($columns as $c) {
                    $v = $row[$c] ?? '';
                    // Dompdf handles inline background on a span, so the pill survives
                    // into the PDF rather than flattening to plain text.
                    if ($v !== '' && preg_match('/status/i', (string) $c)) {
                        // Own names: reusing $bg here painted the whole ROW in the pill's colour.
                        [$pillBg, $pillFg] = $tint($v);
                        $tds .= '<td><span style="display:inline-block;padding:1px 6px;border-radius:9px;'
                            . 'font-weight:bold;background:' . $pillBg . ';color:' . $pillFg . ';">' . $e($v) . '</span></td>';
                    } elseif (preg_match(self::DAY_COL, (string) $c)) {
                        $tds .= '<td style="text-align:center;' . ($v === 'A' ? 'color:#B91C1C;font-weight:bold;' : '') . '">' . $e($v) . '</td>';
                    } else {
                        $tds .= '<td>' . $e($v) . '</td>';
                    }
                }
                $tr .= '<tr style="background:' . $bg . ';' . ($famTotal ? 'font-weight:bold;' : '') . '">' . $tds . '</tr>';
            }
        } else {
            $tr = '<tr><td colspan="' . count($columns) . '" style="text-align:center;padding:18px;color:#888;">No records for this selection.</td></tr>';
        }
        return '<html><head><meta charset="utf-8"><style>'
            . 'body{font-family:DejaVu Sans,sans-serif;font-size:10px;color:#1E293B;}'
            . '.hd{border-bottom:3px solid ' . $color . ';padding-bottom:6px;margin-bottom:8px;}'
            . '.name{font-size:15px;font-weight:bold;color:#0D1B2A;}'
            . '.sub{font-size:10px;color:#64748B;}'
            . 'table.data{width:100%;border-collapse:collapse;}'
            . 'table.data th{background:' . $color . ';color:#fff;text-align:left;padding:5px 7px;font-size:8.5px;text-transform:uppercase;}'
            . 'table.data td{padding:4px 7px;border-bottom:1px solid #E9EEF3;font-size:9px;}'
            // A monthly sheet is 30+ columns: tighter cells so it fits a landscape page (2026-11-13).
            . (count($columns) > 18 ? 'table.data th,table.data td{padding:3px 2px;font-size:7px;}table.data th.dc{text-align:center;}' : '')
            . '</style></head><body>'
            . (! $first ? '' : '<table style="width:100%;border:0;" class="hd"><tr>'
            . '<td style="border:0;">' . $logoHtml . '<span class="name">' . $e($agency->name ?? 'Agency') . '</span>'
            . '<div class="sub">' . $e($def['icon'] . ' ' . $def['title']) . '</div></td>'
            . '<td style="border:0;text-align:right;" class="sub">' . $e($centre ? $centre->name : 'All centres')
            . '<br>' . $e($range) . '<br>Generated ' . \App\Support\AgencyTime::today() . ' &middot; ' . $totalRows . ' rows</td>'
            . '</tr></table>')
            . '<table class="data"><thead><tr>' . $th . '</tr></thead><tbody>' . $tr . '</tbody></table>'
            . (! $lastPart ? '' : '<div style="margin-top:10px;border-top:1px solid #E5E9F0;padding-top:6px;font-size:8.5px;color:#64748B;">'
            . 'Generated ' . date('F j, Y \\a\\t g:i A') . ($by ? ' by ' . $e($by) : '') . ' &middot; ' . $e($agency->name ?? '')
            . '<br><span style="color:#B91C1C;font-weight:bold;">PRIVATE &amp; CONFIDENTIAL</span> — Contains sensitive information. Handle securely and do not distribute without authorisation.'
            . '</div>')
            . '</body></html>';
    }

    private function resolveAgencyId(Request $request): int
    {
        $user = $request->user();
        $isPlatform = DB::table('role_assignments')->where('user_id', $user->id)
            ->where('role', 'platform_admin')->where('active', true)->exists();
        $activeId = (int) $request->header('X-Active-Agency-Id');
        if ($isPlatform) {
            if ($activeId && DB::table('agencies')->where('id', $activeId)->whereNull('deleted_at')->exists()) return $activeId;
            $f = (int) DB::table('agencies')->whereNull('deleted_at')->orderBy('id')->value('id');
            abort_unless($f, 400);
            return $f;
        }
        if ($activeId) {
            $belongs = DB::table('role_assignments')->where('user_id', $user->id)->where('active', true)->where('agency_id', $activeId)->exists()
                || DB::table('role_assignments')->where('role_assignments.user_id', $user->id)->where('role_assignments.active', true)
                    ->join('centres', 'centres.id', '=', 'role_assignments.centre_id')->where('centres.agency_id', $activeId)->exists();
            if ($belongs) return $activeId;
        }
        $first = DB::table('role_assignments')
            ->where('user_id', $user->id)->where('active', true)
            ->value('agency_id');
        abort_unless($first, 400);
        return (int) $first;
    }

    /** A source is a product name, so it keeps its own capitalisation. */
    private static function sourceLabel(?string $raw): string
    {
        $key = strtolower(trim((string) $raw));
        $known = ['ilearn' => 'iLearn', 'kiddietrac' => 'KiddieTrac'];

        return $known[$key] ?? ($key === '' ? 'External' : ucfirst($key));
    }

    /**
     * Vaccine + dose reduced to something both sides can agree on.
     *
     * The schedule and the records are written by different people at different times:
     * "4th dose (booster)" against "4th dose", "1 dose" against "1st". Comparing raw
     * strings matched almost nothing, which reported children as overdue for doses they
     * had already had.
     */
    private static function doseKey(?string $vaccine, ?string $dose): string
    {
        $v = strtolower(trim((string) $vaccine));
        $v = preg_replace('/\s+/', ' ', $v);

        $d = strtolower(trim((string) $dose));
        $d = preg_replace('/\(.*?\)/', '', $d);      // "(booster)" is a description, not an identity
        $d = str_replace(['doses', 'dose'], '', $d);
        $d = preg_replace('/(\d+)\s*(st|nd|rd|th)\b/', '$1', $d);   // 4th -> 4
        $d = preg_replace('/[^a-z0-9]/', '', $d);

        return $v . '|' . $d;
    }
}
