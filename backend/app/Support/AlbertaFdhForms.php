<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ALBERTA FAMILY DAY HOME MONITORING (2026-12-04, Anthony: "continue to build for alberta" - report must-have #5).
 *
 * The agency's own checklists for the monitoring cycle the Family Day Home Standards Manual asks of an agency:
 *   ab_home_visit         a home visit, at least 6 a year and one every 2 months (agency Standard 2)
 *   ab_safety_inspection  a home and safety inspection, 2 a year (agency Standard 2, Program Standards 4 and 10B)
 *   ab_initial_screening  the initial screening of a new educator, kept on file (agency Standard 4)
 *   ab_annual_assessment  the yearly performance assessment + written training plan (agency Standards 4 and 5A)
 *   ab_contact            a record of any contact with a home (agency Standard 5)
 *
 * They are built from the manual's required items and say so on every page: they are NOT the ministry's forms
 * (the manual asks for "Ministry approved" forms - whether these need approval is the agency's call with its
 * licensing officer). They ride the home-visitor inspection-forms machinery (HccFormSchemas block types, the
 * hcc_inspection_forms table, screen-hcc-forms.js, HccFormRenderer), so filing, drafts, edit history, PDFs and the
 * reviewer email are the same as the Ontario forms.
 *
 * cycle() works out, for each home, when each periodic one was last filed and when the next is due - the
 * Inspection forms screen shows it and kt:ab-incident-deadlines rings the bell when one is due soon or overdue.
 */
final class AlbertaFdhForms
{
    public const KEYS = ['ab_home_visit', 'ab_safety_inspection', 'ab_initial_screening', 'ab_annual_assessment', 'ab_contact'];

    private const NOT_GOV = 'Agency monitoring record — our own checklist, built from the Alberta Family Day Home Standards Manual. Not a government form.';

    public static function label(string $key): ?string
    {
        return [
            'ab_home_visit'        => 'Home Visit Checklist (Alberta family day home)',
            'ab_safety_inspection' => 'Home and Safety Inspection (Alberta family day home)',
            'ab_initial_screening' => 'Initial Screening Checklist — new educator (Alberta)',
            'ab_annual_assessment' => 'Yearly Assessment and Training Plan (Alberta family day home)',
            'ab_contact'           => 'Contact Record (Alberta family day home)',
        ][$key] ?? null;
    }

    public static function short(string $key): ?string
    {
        return ['ab_home_visit' => 'Home visit', 'ab_safety_inspection' => 'Safety inspection', 'ab_initial_screening' => 'Initial screening',
            'ab_annual_assessment' => 'Yearly assessment', 'ab_contact' => 'Contact'][$key] ?? null;
    }

    /** Does this agency run the Alberta day home cycle? Alberta jurisdiction and at least one open day home. */
    public static function applies(?int $agencyId): bool
    {
        if (! $agencyId || Jurisdictions::codeFor($agencyId) !== 'CA-AB') return false;
        $only = self::rules()['only'] ?? ['ab_fdh_home'];

        return Live::centres(DB::table('centres'))->where('agency_id', $agencyId)->whereIn('license_type', $only)->exists();
    }

    public static function rules(): array
    {
        return (array) (Jurisdictions::profile('CA-AB')['monitoring'] ?? []);
    }

    public static function schemas(): array
    {
        return [
            'ab_home_visit'        => self::homeVisit(),
            'ab_safety_inspection' => self::safety(),
            'ab_initial_screening' => self::screening(),
            'ab_annual_assessment' => self::assessment(),
            'ab_contact'           => self::contact(),
        ];
    }

    /** The open day homes this agency monitors, optionally limited to some centre ids (null = all). */
    public static function homes(int $agencyId, ?array $only = null): array
    {
        $types = self::rules()['only'] ?? ['ab_fdh_home'];
        $q = Live::centres(DB::table('centres'))->where('agency_id', $agencyId)->whereIn('license_type', $types);
        if ($only !== null) $q->whereIn('id', $only ?: [0]);

        return $q->orderBy('name')->get(['id', 'name', 'created_at'])->all();
    }

    /**
     * Per home: last filed, how many in the last 12 months, next due, state (ok | due_soon | overdue | missing).
     * Dates are agency-local calendar dates (visit_date is a date).
     */
    public static function cycle(int $agencyId, ?array $only = null): array
    {
        $rules = self::rules();
        $forms = (array) ($rules['forms'] ?? []);
        $soon = (int) ($rules['due_soon_days'] ?? 14);
        $tz = AgencyTime::tz($agencyId) ?: 'America/Edmonton';
        $today = Carbon::now($tz)->startOfDay();
        $yearAgo = $today->copy()->subYear();
        $homes = self::homes($agencyId, $only);
        $ids = array_map(fn ($h) => (int) $h->id, $homes);

        $filed = DB::table('hcc_inspection_forms')->where('agency_id', $agencyId)->whereIn('centre_id', $ids ?: [0])
            ->whereIn('form_type', array_keys($forms))->where('status', 'submitted')->whereNull('deleted_at')
            ->orderBy('visit_date')->get(['centre_id', 'form_type', 'visit_date', 'answers']);
        $by = [];
        foreach ($filed as $f) $by[(int) $f->centre_id][$f->form_type][] = $f;

        $out = [];
        foreach ($homes as $h) {
            $start = Carbon::parse($h->created_at, 'UTC')->setTimezone($tz)->startOfDay();
            $items = [];
            foreach ($forms as $key => $r) {
                $list = $by[(int) $h->id][$key] ?? [];
                $last = $list ? Carbon::parse(end($list)->visit_date, $tz)->startOfDay() : null;
                $n12 = count(array_filter($list, fn ($f) => Carbon::parse($f->visit_date, $tz)->gte($yearAgo)));
                $item = ['key' => $key, 'label' => $r['label'] ?? $key, 'rule' => $r['rule'] ?? '', 'last' => $last?->toDateString(),
                    'count_12m' => $n12, 'per_year' => $r['per_year'] ?? null, 'next_due' => null, 'state' => 'ok'];
                if ($key === 'ab_home_visit') {
                    $item['unscheduled_12m'] = count(array_filter($list, function ($f) use ($tz, $yearAgo) {
                        $a = json_decode((string) $f->answers, true) ?: [];
                        return ($a['visit_kind'] ?? '') === 'Unscheduled' && Carbon::parse($f->visit_date, $tz)->gte($yearAgo);
                    }));
                }
                if (! empty($r['log'])) {
                    $item['state'] = 'log';
                } elseif (! empty($r['once'])) {
                    $item['state'] = $last ? 'ok' : 'missing';
                } else {
                    $due = ($last ?: $start)->copy()->addMonthsNoOverflow((int) $r['every_months']);
                    $item['next_due'] = $due->toDateString();
                    $item['state'] = $today->gt($due) ? 'overdue' : ($today->diffInDays($due, false) <= $soon ? 'due_soon' : 'ok');
                    $item['days'] = (int) $today->diffInDays($due, false);
                }
                $items[$key] = $item;
            }
            $out[] = ['centre_id' => (int) $h->id, 'name' => $h->name, 'items' => $items];
        }

        return $out;
    }

    /** Who hears about a home's cycle: its home visitors (role at the home or a room assigned there), its directors, the agency admins. */
    public static function recipients(int $agencyId, int $centreId): array
    {
        $rooms = DB::table('rooms')->where('centre_id', $centreId)->pluck('id')->all();
        $hv = DB::table('role_assignments')->where('active', true)->where('role', 'home_visitor')->where('agency_id', $agencyId)
            ->where(function ($q) use ($centreId, $rooms) {
                $q->where('centre_id', $centreId)
                  ->orWhereIn('user_id', DB::table('educator_rooms')->whereIn('room_id', $rooms ?: [0])->select('user_id'));
            })->pluck('user_id')->all();
        $others = AlbertaIncidents::recipients($agencyId, $centreId);

        return array_values(array_unique(array_map('intval', array_merge($hv, $others))));
    }

    /** The day homes a home visitor looks after: the centre on their role, or a room assigned to them there. */
    public static function visitorHomes(int $agencyId, int $userId): array
    {
        $role = DB::table('role_assignments')->where('active', true)->where('role', 'home_visitor')->where('user_id', $userId)
            ->where('agency_id', $agencyId)->whereNotNull('centre_id')->pluck('centre_id')->all();
        $rooms = DB::table('educator_rooms as er')->join('rooms as r', 'r.id', '=', 'er.room_id')->where('er.user_id', $userId)
            ->pluck('r.centre_id')->all();

        return array_values(array_unique(array_map('intval', array_merge($role, $rooms))));
    }

    // ── the checklists ──────────────────────────────────────────────────

    private static function ck(string $desc, array $extra = []): array
    {
        return array_merge(['desc' => $desc], $extra);
    }

    private static function base(string $key, string $title, string $title2): array
    {
        return ['key' => $key, 'brand' => 'agency', 'title' => $title, 'title2' => $title2, 'confidential' => self::NOT_GOV,
            'accent' => '#1F6080', 'needs_centre' => true];
    }

    private static function nonCompliance(string $key): array
    {
        return ['key' => $key, 'bar' => 'dark', 'title' => 'NON-COMPLIANCES FOUND', 'blocks' => [
            ['type' => 'intro', 'text' => 'Record every non-compliance, even one fixed during the visit, and how and when it will be put right.'],
            ['type' => 'table', 'columns' => [
                ['id' => 'standard', 'label' => 'Standard'],
                ['id' => 'found', 'label' => 'What was found', 'w' => 'wide'],
                ['id' => 'action', 'label' => 'Action required', 'w' => 'wide'],
                ['id' => 'due', 'label' => 'Due by'],
                ['id' => 'resolved', 'label' => 'Resolved on'],
            ], 'rows' => 4],
        ]];
    }

    private static function homeVisit(): array
    {
        return self::base('ab_home_visit', 'Home Visit Checklist', 'Family day home monitoring visit') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Educator / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'visit_kind', 'label' => 'Visit', 'type' => 'select', 'options' => ['Scheduled', 'Unscheduled'], 'w' => 'quarter'],
                    ['id' => 'purpose', 'label' => 'Reason', 'type' => 'select', 'options' => ['Regular monitoring visit', 'Follow-up visit', 'After a leave or a change in circumstances', 'Complaint follow-up'], 'w' => 'quarter'],
                    ['id' => 'time_in', 'label' => 'Time in', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'time_out', 'label' => 'Time out', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'children_present', 'label' => 'Children present (number and ages)', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'adults_present', 'label' => 'Other adults or children in the home during care', 'type' => 'text', 'w' => 'full'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => '1 — PHYSICAL FACILITY: INDOOR AND OUTDOOR SPACE, TOYS, FURNISHINGS, EQUIPMENT', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Residence in good repair, clean and comfortable', ['ref' => 'PS 4A']),
                    self::ck('Adequate heat, light and ventilation; windows in every room used by children', ['ref' => 'PS 4A']),
                    self::ck('Enough space for the children\'s activities', ['ref' => 'PS 4A']),
                    self::ck('Toys, equipment and materials age-appropriate, enough of them, organised so children can choose', ['ref' => 'PS 4B']),
                    self::ck('Furniture and equipment meet product safety rules and are used as the maker recommends (cribs, gates, high chairs, car seats)', ['ref' => 'PS 4B']),
                    self::ck('Play pens are not used for unsupervised sleep', ['ref' => 'PS 4B']),
                    self::ck('Diapering on a change table or individual pad, where other children can still be supervised', ['ref' => 'PS 4B']),
                    self::ck('Outdoor play space securely enclosed (or an exemption on file), or within a safe walking distance', ['ref' => 'PS 4C']),
                ]],
            ]],
            ['key' => 's2', 'bar' => 'dark', 'title' => '2 — PROGRAM PERFORMANCE', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Children supervised at all times', ['ref' => 'PS 8']),
                    self::ck('Activities and daily routine suit the children\'s ages and needs', ['ref' => 'PS 7']),
                    self::ck('Child guidance is positive and appropriate', ['ref' => 'PS 9']),
                    self::ck('Written permission on file for transporting children; parents told in writing about outings', ['ref' => 'PS 5']),
                    self::ck('Meals and snacks meet the children\'s needs', ['ref' => 'PS 12']),
                ]],
            ]],
            ['key' => 's3', 'bar' => 'dark', 'title' => '3 — SAFETY, HEALTH AND EMERGENCY PROVISIONS', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Written emergency evacuation plan and route; children know the meeting place', ['ref' => 'PS 10B']),
                    self::ck('Fire drill practised and recorded this month', ['ref' => 'PS 10B']),
                    self::ck('Working telephone; emergency numbers readily available', ['ref' => 'PS 10B']),
                    self::ck('Medications and vitamins locked away; emergency medication stored as planned', ['ref' => 'PS 10B / 10E']),
                    self::ck('Chemicals, alcohol, cannabis, smoking/vaping items and cleaning products out of children\'s reach', ['ref' => 'PS 10B']),
                    self::ck('Illness procedures followed; plans in place for children\'s medical conditions', ['ref' => 'PS 10C / 10D']),
                    self::ck('No smoking or vaping where children are in care', ['ref' => 'PS 11']),
                    self::ck('Animals in the home safe around children', ['ref' => 'PS 10F']),
                    self::ck('Incidents since the last visit recorded and reported', ['ref' => 'PS 10A']),
                ]],
            ]],
            ['key' => 's4', 'bar' => 'dark', 'title' => '4 — HOME ENVIRONMENT', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Other children or adults in the home during care have a good influence on the program'),
                    self::ck('Every adult resident\'s criminal record check (with vulnerable sector search) is current', ['ref' => 'Std 3']),
                    self::ck('New residents or long-term visitors reported to the agency and to parents', ['ref' => 'Std 4']),
                    self::ck('Any significant change in the educator\'s circumstances noted (birth, marriage or separation, serious illness)', ['ref' => 'Std 2']),
                ]],
            ]],
            ['key' => 's5', 'bar' => 'dark', 'title' => '5 — CHILDREN\'S DEVELOPMENT AND BEHAVIOUR', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Interactions between children are positive'),
                    self::ck('Interactions between the educator and each child are warm and responsive'),
                    self::ck('Children\'s development is observed; concerns shared with parents'),
                    self::ck('Children who need extra support are included'),
                ]],
            ]],
            ['key' => 's6', 'bar' => 'dark', 'title' => '6 — NUMBERS, AGES AND RECORDS', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('No more than 6 children, within the limits for children under 3 and under 2 (the educator\'s own young children count toward those limits)',['ref' => 'PS 6']),
                    self::ck('Children\'s information records and portable emergency records up to date', ['ref' => 'PS 2 / 3']),
                    self::ck('ECE certification current', ['ref' => 'PS 14']),
                ]],
            ]],
            self::nonCompliance('nc'),
            ['key' => 'support', 'bar' => 'dark', 'title' => 'SUPPORT GIVEN AND FOLLOW-UP', 'blocks' => [
                ['type' => 'textareas', 'items' => [
                    ['id' => 'support_given', 'label' => 'Advice, training or resources given during the visit:', 'rows' => 3],
                    ['id' => 'follow_up', 'label' => 'Follow-up needed (what, by whom, by when):', 'rows' => 3],
                ]],
            ]],
            ['key' => 'sign', 'bar' => 'dark', 'title' => 'SIGNATURES', 'blocks' => [
                ['type' => 'sign', 'columns' => [
                    ['id' => 'educator_sig', 'label' => 'Educator', 'type' => 'text'],
                    ['id' => 'educator_sig_date', 'label' => 'Date', 'type' => 'date'],
                    ['id' => 'hv_sig', 'label' => 'Home visitor', 'type' => 'text'],
                    ['id' => 'hv_sig_date', 'label' => 'Date', 'type' => 'date'],
                ]],
            ]],
        ]];
    }

    private static function safety(): array
    {
        return self::base('ab_safety_inspection', 'Home and Safety Inspection', 'Family day home — twice a year') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Educator / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'visit_kind', 'label' => 'Inspection', 'type' => 'select', 'options' => ['Scheduled', 'Unscheduled'], 'w' => 'quarter'],
                    ['id' => 'time_in', 'label' => 'Time', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'areas', 'label' => 'Rooms and outdoor areas inspected', 'type' => 'text', 'w' => 'full'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'EMERGENCIES (PROGRAM STANDARD 10B)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Written emergency plan for evacuation, with an evacuation route'),
                    self::ck('Children who are able know the meeting place outside the home'),
                    self::ck('Fire drills practised and recorded every month (smoke alarm sounded is recommended)', ['prompts' => ['Last drill recorded']]),
                    self::ck('Smoke alarms work'),
                    self::ck('A working telephone at all times; the educator knows how to call for help'),
                    self::ck('Telephone numbers readily available', ['subs' => ['Emergency medical service / ambulance', 'Fire department', 'Police', 'Poison control centre', 'Nearest hospital or emergency medical facility', 'Child abuse hotline']]),
                ]],
            ]],
            ['key' => 's2', 'bar' => 'dark', 'title' => 'STORAGE (PROGRAM STANDARDS 10B AND 10E)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('All medications and vitamins kept under lock and key'),
                    self::ck('Emergency medication (e.g. an auto-injector) stored as Program Standard 10E requires'),
                    self::ck('Inaccessible to children', ['subs' => ['Chemicals and household cleaning products', 'Alcohol and cannabis products', 'Smoking and vaping products', 'Personal care products']]),
                ]],
            ]],
            ['key' => 's3', 'bar' => 'dark', 'title' => 'THE RESIDENCE (PROGRAM STANDARD 4A)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('In good repair'),
                    self::ck('Windows in every room used by children'),
                    self::ck('Adequate heat, light and ventilation'),
                    self::ck('Clean, comfortable surroundings'),
                    self::ck('Enough space for the children\'s activities'),
                ]],
            ]],
            ['key' => 's4', 'bar' => 'dark', 'title' => 'FURNISHINGS AND EQUIPMENT (PROGRAM STANDARD 4B)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Meet federal and provincial product safety rules and are used as the maker recommends', ['subs' => ['Cribs, beds, mats and bedding', 'Safety gates', 'Play pens (not for unsupervised sleep)', 'High chairs, toilet seats and potties', 'Strollers and carriages', 'Car seats and booster seats']]),
                    self::ck('Change table or individual change pad for each child'),
                ]],
            ]],
            ['key' => 's5', 'bar' => 'dark', 'title' => 'OUTDOOR PLAY SPACE (PROGRAM STANDARD 4C)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Children have access to outdoor play space'),
                    self::ck('At the residence: securely enclosed — or an exemption form on file and parents told at enrolment'),
                    self::ck('Away from the residence: within a safe and easy walking distance'),
                    self::ck('Outdoor space and equipment free of hazards'),
                ]],
            ]],
            self::nonCompliance('nc'),
            ['key' => 'sign', 'bar' => 'dark', 'title' => 'SIGNATURES', 'blocks' => [
                ['type' => 'sign', 'columns' => [
                    ['id' => 'educator_sig', 'label' => 'Educator', 'type' => 'text'],
                    ['id' => 'educator_sig_date', 'label' => 'Date', 'type' => 'date'],
                    ['id' => 'hv_sig', 'label' => 'Inspected by', 'type' => 'text'],
                    ['id' => 'hv_sig_date', 'label' => 'Date', 'type' => 'date'],
                ]],
            ]],
        ]];
    }

    private static function screening(): array
    {
        return self::base('ab_initial_screening', 'Initial Screening Checklist', 'New family day home educator') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Applicant', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'visit1_date', 'label' => 'First home visit', 'type' => 'date', 'w' => 'quarter'],
                    ['id' => 'visit2_date', 'label' => 'Second home visit', 'type' => 'date', 'w' => 'quarter'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'BEFORE APPROVAL AND BEFORE ANY CHILD IS CARED FOR (AGENCY STANDARD 4)', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Applicant is at least 18 years old'),
                    self::ck('Criminal record check with vulnerable sector search for the applicant, dated no more than 6 months before starting', ['prompts' => ['Date of check']]),
                    self::ck('Criminal record check with vulnerable sector search for everyone 18 or older who lives in the home or is there regularly during care hours'),
                    self::ck('Signed statement disclosing any prior criminal involvement of anyone under 18 who lives in the home'),
                    self::ck('Three satisfactory personal references from non-relatives', ['subs' => ['Reference 1', 'Reference 2', 'Reference 3']]),
                    self::ck('Early Childhood Educator Level 1 certification — or certification to be obtained within 6 months of approval', ['prompts' => ['Level / date, or the date it is due']]),
                    self::ck('Child Intervention record check (required by this agency for day home educators)', ['prompts' => ['Date of check']]),
                    self::ck('First aid certification — required within 3 months of starting', ['ref' => 'Std 5A', 'prompts' => ['Date, or the date it is due']]),
                ]],
            ]],
            ['key' => 's2', 'bar' => 'dark', 'title' => 'THE TWO HOME VISITS', 'blocks' => [
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('Two in-person visits to the residence before approval'),
                    self::ck('Every resident met at least once over the two visits (a resident away for an extended time may meet by video)'),
                    self::ck('Any secondary or basement suite: whether it is a separate legal residence is settled, and its residents checked if it is not'),
                    self::ck('Home and safety inspection completed (see the Home and Safety Inspection)'),
                    self::ck('The applicant understands the standards, the maximum of 6 children and the age limits'),
                ]],
                ['type' => 'intro', 'text' => 'People living in the home (adults 18 and older need a criminal record check):'],
                ['type' => 'table', 'columns' => [
                    ['id' => 'person', 'label' => 'Name', 'w' => 'wide'],
                    ['id' => 'relationship', 'label' => 'Relationship'],
                    ['id' => 'adult', 'label' => '18 or older?', 'w' => 'narrow'],
                    ['id' => 'check', 'label' => 'Check received (date)'],
                    ['id' => 'met', 'label' => 'Met on visit', 'w' => 'narrow'],
                ], 'rows' => 6],
            ]],
            ['key' => 's3', 'bar' => 'dark', 'title' => 'DECISION', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'decision', 'label' => 'Decision', 'type' => 'select', 'options' => ['Approved', 'Not approved', 'Still pending'], 'w' => 'half'],
                    ['id' => 'approval_date', 'label' => 'Approval date', 'type' => 'date', 'w' => 'half'],
                ]],
                ['type' => 'textareas', 'items' => [
                    ['id' => 'decision_notes', 'label' => 'Reasons, conditions, or what is still needed:', 'rows' => 3],
                ]],
                ['type' => 'sign', 'columns' => [
                    ['id' => 'applicant_sig', 'label' => 'Applicant', 'type' => 'text'],
                    ['id' => 'applicant_sig_date', 'label' => 'Date', 'type' => 'date'],
                    ['id' => 'hv_sig', 'label' => 'Home visitor / coordinator', 'type' => 'text'],
                    ['id' => 'hv_sig_date', 'label' => 'Date', 'type' => 'date'],
                ]],
            ]],
        ]];
    }

    private static function assessment(): array
    {
        $topics = ['First aid certification (within 3 months of starting)', 'Cleaning and sanitizing', 'Hand washing', 'Diapering', 'Poison control',
            'Sleeping and Sudden Infant Death Syndrome (SIDS)', 'Child development', 'Child abuse and neglect', 'Child guidance',
            'The dynamics of family violence and its impact on children', 'Behaviour management', 'Managing serious incidents',
            'Cultural training: respectful work with Indigenous children and families, and families from various cultural backgrounds',
            'Inclusive practice with children who need extra support', 'Community resources', 'Working with parents', 'Ethics and professionalism'];

        return self::base('ab_annual_assessment', 'Yearly Assessment and Training Plan', 'Family day home performance assessment') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Educator / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'period_from', 'label' => 'Year from', 'type' => 'date', 'w' => 'quarter'],
                    ['id' => 'period_to', 'label' => 'to', 'type' => 'date', 'w' => 'quarter'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'PERFORMANCE ASSESSMENT (AGENCY STANDARD 4)', 'blocks' => [
                ['type' => 'intro', 'text' => 'Yes = satisfactory; No = a concern (say what in the comments).'],
                ['type' => 'checklist', 'ministry' => false, 'items' => [
                    self::ck('History of compliance with the standards this year (non-compliances and how they were put right)'),
                    self::ck('Training and professional development completed'),
                    self::ck('Parent satisfaction', ['prompts' => ['How it was gathered']]),
                    self::ck('History of complaints'),
                    self::ck('History of incidents'),
                    self::ck('ECE certification current', ['prompts' => ['Level']]),
                    self::ck('First aid certification current', ['prompts' => ['Expires']]),
                    self::ck('Criminal record checks renewed within 3 years — educator and adult residents'),
                ]],
                ['type' => 'head', 'fields' => [
                    ['id' => 'approval', 'label' => 'Approval status', 'type' => 'select', 'options' => ['Maintain approval', 'Maintain with conditions', 'Do not maintain approval'], 'w' => 'half'],
                ]],
                ['type' => 'textareas', 'items' => [
                    ['id' => 'strengths', 'label' => 'Strengths:', 'rows' => 2],
                    ['id' => 'conditions', 'label' => 'Areas to work on, or conditions:', 'rows' => 3],
                ]],
            ]],
            ['key' => 's2', 'bar' => 'dark', 'title' => 'WRITTEN TRAINING PLAN (AGENCY STANDARD 5A)', 'blocks' => [
                ['type' => 'intro', 'text' => 'Developed with the educator. Yes = done or current; No = still needed; N/A = not applicable.'],
                ['type' => 'checklist', 'ministry' => false, 'items' => array_map(fn ($t) => self::ck($t, ['prompts' => ['Done on', 'Planned for']]), $topics)],
                ['type' => 'table', 'intro' => 'Other training planned this year:', 'columns' => [
                    ['id' => 'topic', 'label' => 'Topic', 'w' => 'wide'],
                    ['id' => 'how', 'label' => 'How (course, workshop, visit)', 'w' => 'wide'],
                    ['id' => 'by', 'label' => 'By'],
                ], 'rows' => 3],
            ]],
            ['key' => 'sign', 'bar' => 'dark', 'title' => 'SIGNATURES', 'blocks' => [
                ['type' => 'sign', 'columns' => [
                    ['id' => 'educator_sig', 'label' => 'Educator', 'type' => 'text'],
                    ['id' => 'educator_sig_date', 'label' => 'Date', 'type' => 'date'],
                    ['id' => 'hv_sig', 'label' => 'Home visitor / coordinator', 'type' => 'text'],
                    ['id' => 'hv_sig_date', 'label' => 'Date', 'type' => 'date'],
                ]],
            ]],
        ]];
    }

    private static function contact(): array
    {
        return self::base('ab_contact', 'Contact Record', 'Family day home — any contact with the home') + ['sections' => [
            ['key' => 'details', 'bar' => 'none', 'blocks' => [
                ['type' => 'head', 'fields' => [
                    ['id' => 'provider_name', 'label' => 'Educator / home', 'type' => 'text', 'w' => 'half'],
                    ['id' => 'time_in', 'label' => 'Time', 'type' => 'time', 'w' => 'quarter'],
                    ['id' => 'contact_kind', 'label' => 'How', 'type' => 'select', 'options' => ['Home visit', 'Phone call', 'Video call', 'Email', 'Text message', 'At the agency office', 'Group gathering'], 'w' => 'quarter'],
                    ['id' => 'started_by', 'label' => 'Who started it', 'type' => 'select', 'options' => ['Agency', 'Educator', 'Parent', 'Someone else'], 'w' => 'half'],
                ]],
            ]],
            ['key' => 's1', 'bar' => 'dark', 'title' => 'WHAT IT WAS ABOUT', 'blocks' => [
                ['type' => 'checkgroup', 'intro' => 'Purpose (check all that apply)', 'cols' => 2, 'other' => true, 'boxes' => [
                    'Support', 'Training', 'Monitoring', 'Problem solving', 'Complaint follow-up', 'Incident follow-up', 'Paperwork or approval', 'Parent concern',
                ]],
                ['type' => 'textareas', 'items' => [
                    ['id' => 'discussed', 'label' => 'What was discussed:', 'rows' => 4],
                    ['id' => 'advice', 'label' => 'Advice, training or resources given:', 'rows' => 2],
                    ['id' => 'follow_up', 'label' => 'Follow-up needed (what, by whom, by when):', 'rows' => 2],
                ]],
            ]],
        ]];
    }
}
