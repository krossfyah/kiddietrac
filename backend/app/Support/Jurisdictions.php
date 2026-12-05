<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * WHERE AN AGENCY OPERATES, AND WHAT THAT MEANS (2026-10-09).
 *
 * Anthony: "start adding the gaps you found and reported for each province and state".
 * Phase 0 of the compliance gap analysis ("KiddieTrac compliance gap analysis — Ohio, US
 * states and Canadian provinces"): one registry, in the style of LearningFrameworks, that
 * says for each jurisdiction what the rest of the product needs to know — currency, default
 * timezone, licence types, ratio table, drill rules, certification and background-check
 * catalogues, immunization schedule, incident wording and deadline, retention floors and
 * terminology. The agency stores its code in agencies.jurisdiction (ISO 3166-2, e.g. CA-ON,
 * US-OH); centres.license_type picks one of the profile's licence types.
 *
 * ONLY VERIFIED VALUES. Every number here was confirmed in the 2026-10-09 research pass
 * (sources in the gap-analysis doc). Anything not confirmed is null with a note, so code that
 * reads it must treat null as "unknown — do not enforce", never as zero.
 *
 * The ratio tables are read by ratio engine v2 (App\Support\RatioRules; Ontario centres by
 * App\Support\OntarioRatios).
 */
final class Jurisdictions
{
    public const DEFAULT = 'CA-ON';

    /** Every jurisdiction requires CACFP-style 3 years + current for food-program records in the US. */
    private const US_CACFP_RETENTION_MONTHS = 48;

    public static function all(): array
    {
        return [
            'CA-ON' => [
                'label' => 'Ontario', 'country' => 'CA', 'currency' => 'CAD', 'timezone' => 'America/Toronto',
                'authority' => 'Ministry of Education — CCEYA, O. Reg. 137/15',
                'license_types' => [
                    'on_centre' => 'Licensed child care centre',
                    'on_hcc_agency' => 'Home child care agency',
                    'on_hcc_home' => 'Home child care (agency-affiliated home)',
                ],
                /* O. Reg. 137/15 Schedule 1, read from the e-Laws consolidation (amended to O. Reg.
                   197/26) on 2026-10-13. staff:children is the ratio ("3 to 10" for infants); group
                   is Column 4; qualified is Column 5 (proportion of employees that must be
                   qualified, s.54); reduced is the s.8(4) minimum from Licensing Manual Part 3.4
                   (never below two-thirds of the ratio; none for infants or junior school age).
                   Months; ranges overlap in the regulation (kindergarten is "in kindergarten").
                   Read by App\Support\OntarioRatios for locations licensed 'on_centre' only. */
                'ratios' => [
                    'engine' => 'ontario',
                    'centre' => [
                        ['band' => 'infant', 'label' => 'Infant', 'min_months' => 0, 'max_months' => 18, 'staff' => 3, 'children' => 10, 'ratio' => 3, 'group' => 10, 'qualified' => [1, 3], 'reduced' => null],
                        ['band' => 'toddler', 'label' => 'Toddler', 'min_months' => 18, 'max_months' => 30, 'staff' => 1, 'children' => 5, 'ratio' => 5, 'group' => 15, 'qualified' => [1, 3], 'reduced' => 8],
                        ['band' => 'preschool', 'label' => 'Preschool', 'min_months' => 30, 'max_months' => 72, 'staff' => 1, 'children' => 8, 'ratio' => 8, 'group' => 24, 'qualified' => [2, 3], 'reduced' => 12],
                        ['band' => 'kindergarten', 'label' => 'Kindergarten', 'min_months' => 44, 'max_months' => 84, 'staff' => 1, 'children' => 13, 'ratio' => 13, 'group' => 26, 'qualified' => [1, 2], 'reduced' => 20],
                        ['band' => 'primary_junior', 'label' => 'Primary/junior school age', 'min_months' => 68, 'max_months' => 156, 'staff' => 1, 'children' => 15, 'ratio' => 15, 'group' => 30, 'qualified' => [1, 2], 'reduced' => 23],
                        ['band' => 'junior', 'label' => 'Junior school age', 'min_months' => 108, 'max_months' => 156, 'staff' => 1, 'children' => 20, 'ratio' => 20, 'group' => 20, 'qualified' => [1, 1], 'reduced' => null],
                    ],
                    // s.8(3): younger children allowed in a group, percent of licensed capacity (Manual 3.3).
                    'mixed_age' => ['toddler' => 20, 'preschool' => 20, 'kindergarten' => 25, 'primary_junior' => 25, 'junior' => 25],
                    // s.8(4) + Manual 3.4; rest period up to 2 h for toddler/preschool (s.47).
                    'reduced_ratio' => ['long_program_minutes' => 360, 'arrival_max' => [90, 30], 'departure_max' => [60, 30],
                        'rest_max_minutes' => 120, 'rest_groups' => ['toddler', 'preschool'], 'never' => ['infant', 'junior', 'family']],
                    'supervisor' => ['full_below' => 5, 'half_upto' => 6],   // s.8(5)
                    'min_adults' => ['infant_group_at' => 4, 'others_at' => 6],   // s.8(6)
                    // s.8.1 + Schedule 4: [from months, to months, children per employee].
                    'family_group' => ['max' => 15, 'max_under_24m' => 6, 'bands' => [[0, 12, 3], [12, 24, 4], [24, 156, 8]]],
                    'nap_relief' => null, 'home' => null,
                ],
                'drills' => [
                    ['type' => 'fire', 'every' => 'month', 'label' => 'Fire drill — monthly'],
                ],
                'background_checks' => [
                    ['code' => 'vss', 'label' => 'Vulnerable sector check', 'renew_years' => 5],
                    ['code' => 'criminal', 'label' => 'Criminal record check', 'renew_years' => null],
                    ['code' => 'offence_declaration', 'label' => 'Offence declaration (yearly)', 'renew_years' => 1],
                    ['code' => 'driver', 'label' => 'Driver abstract', 'renew_years' => null],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'certifications' => [
                    ['code' => 'RECE', 'label' => 'RECE (Registered Early Childhood Educator)', 'within_days_of_hire' => null],
                    ['code' => 'ECE_Assistant', 'label' => 'ECE Assistant', 'within_days_of_hire' => null],
                    ['code' => 'First_Aid', 'label' => 'Standard First Aid', 'within_days_of_hire' => null],
                    ['code' => 'CPR', 'label' => 'CPR', 'within_days_of_hire' => null],
                    ['code' => 'Food_Handler', 'label' => 'Food Handler', 'within_days_of_hire' => null],
                    ['code' => 'VSC', 'label' => 'Vulnerable Sector Check', 'within_days_of_hire' => null],
                    ['code' => 'WHMIS', 'label' => 'WHMIS', 'within_days_of_hire' => null],
                    ['code' => 'Health_Card', 'label' => 'Health assessment / health card', 'within_days_of_hire' => null],
                    ['code' => 'Other', 'label' => 'Other', 'within_days_of_hire' => null],
                ],
                'pd_hours' => null,
                'immunization_schedule' => 'naci',
                'incident' => ['serious_label' => 'Serious occurrence', 'report_to' => 'the Ministry', 'deadline' => null],
                'retention_floor_months' => null,   // not covered by the research pass
                'terms' => ['registry' => null, 'subsidy' => 'CWELCC', 'quality_rating' => null],
            ],

            'US-OH' => [
                'label' => 'Ohio', 'country' => 'US', 'currency' => 'USD', 'timezone' => 'America/New_York',
                'authority' => 'Department of Children and Youth (DCY) — OAC 5180:2-12 (centers), 5180:2-13 (family homes)',
                'license_types' => [
                    'oh_center' => 'Child care center',
                    'oh_type_a' => 'Type A family child care home',
                    'oh_type_b' => 'Type B family child care home',
                ],
                'ratios' => [
                    // 5180:2-12-18 Appendix A (eff. 7/1/2026). Months; null max = open-ended.
                    'centre' => [
                        ['band' => 'infant_young', 'label' => 'Under 12 months', 'min_months' => 0, 'max_months' => 12, 'ratio' => 5, 'group' => 12],
                        ['band' => 'infant_older', 'label' => '12–18 months', 'min_months' => 12, 'max_months' => 18, 'ratio' => 6, 'group' => 12],
                        ['band' => 'toddler', 'label' => '18 months–2½ years', 'min_months' => 18, 'max_months' => 30, 'ratio' => 7, 'group' => 14],
                        ['band' => 'toddler_older', 'label' => '2½–3 years', 'min_months' => 30, 'max_months' => 36, 'ratio' => 8, 'group' => 16],
                        ['band' => 'preschool_3', 'label' => '3 years', 'min_months' => 36, 'max_months' => 48, 'ratio' => 12, 'group' => 24],
                        ['band' => 'preschool_4', 'label' => '4 years to school age', 'min_months' => 48, 'max_months' => null, 'ratio' => 14, 'group' => 28],
                        ['band' => 'school_age', 'label' => 'School-age', 'min_months' => null, 'max_months' => null, 'ratio' => 18, 'group' => 36],
                        ['band' => 'school_age_older', 'label' => '11–15 years', 'min_months' => 132, 'max_months' => 192, 'ratio' => 20, 'group' => 40],
                    ],
                    'mixed_age' => 'youngest',     // the youngest child present sets the ratio
                    'nap_relief' => ['max_hours' => 2, 'factor' => 2, 'no_infants' => true],   // 12-20(A)(7)
                    'second_adult_at' => 7,
                    // 5180:2-13-18 (eff. 7/1/2026), DCY Memo 25-069.
                    'home' => ['per_staff' => 7, 'max_under_2_per_staff' => 3, 'counts_own_under' => 6,
                        'type_b_max' => 7, 'type_a_max' => 14, 'type_a_second_staff' => true],
                ],
                'drills' => [
                    ['type' => 'fire', 'every' => 'month', 'label' => 'Fire drill — monthly, at varied times'],
                    ['type' => 'weather', 'every' => 'month', 'months' => [3, 4, 5, 6, 7, 8, 9], 'label' => 'Severe weather drill — monthly, March to September'],
                    ['type' => 'lockdown', 'every' => 'quarter', 'label' => 'Lockdown drill — quarterly'],
                    ['type' => 'vehicle_exit', 'every' => 'month', 'only_if' => 'transport', 'label' => 'Vehicle evacuation drill — monthly (programs that transport)'],
                ],
                'background_checks' => [
                    ['code' => 'bci', 'label' => 'BCI fingerprint check (Ohio)', 'renew_years' => 5],
                    ['code' => 'fbi', 'label' => 'FBI fingerprint check', 'renew_years' => 5],
                    ['code' => 'sex_offender_state', 'label' => 'Ohio sex offender registry', 'renew_years' => 5],
                    ['code' => 'sex_offender_national', 'label' => 'National sex offender registry', 'renew_years' => 5],
                    ['code' => 'sacwis', 'label' => 'Child welfare system check (SACWIS)', 'renew_years' => 5],
                    ['code' => 'driver', 'label' => 'Driver record', 'renew_years' => null],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'background_check_note' => 'Before day one, then every 5 years. Keep the DCY 01176 result notice. In homes, every adult resident is checked.',
                // Required of every staff member before day one (StaffCompliance). Household residents: same types.
                'checks_required' => ['bci', 'fbi', 'sex_offender_state', 'sex_offender_national', 'sacwis'],
                'household_checks' => true,
                'certifications' => [
                    ['code' => 'First_Aid', 'label' => 'First aid', 'within_days_of_hire' => 90],
                    ['code' => 'CPR', 'label' => 'CPR (with an in-person part)', 'within_days_of_hire' => 90],
                    ['code' => 'Child_Abuse_Training', 'label' => 'Child abuse prevention training', 'within_days_of_hire' => 60],
                    ['code' => 'Communicable_Disease', 'label' => 'Communicable disease training', 'within_days_of_hire' => null],
                    ['code' => 'Orientation', 'label' => 'Orientation', 'within_days_of_hire' => 30],
                    ['code' => 'OPIN', 'label' => 'Ohio Professional Registry (OPIN)', 'within_days_of_hire' => null],
                    ['code' => 'Food_Handler', 'label' => 'Food handler', 'within_days_of_hire' => null],
                    ['code' => 'Health_Card', 'label' => 'Staff health records (MMR, Tdap)', 'within_days_of_hire' => 30],
                    ['code' => 'Other', 'label' => 'Other', 'within_days_of_hire' => null],
                ],
                'pd_hours' => ['hours' => 6, 'year_starts_month' => 7],   // 6 hours per July–June year
                'immunization_schedule' => 'acip_ohio',
                'incident' => ['serious_label' => 'Serious incident', 'report_to' => 'DCY (Ohio licensing system)', 'deadline' => 'next business day',
                    'same_day_parent_notice' => ['first_aid', 'emergency_transport', 'head_injury', 'unusual_incident']],
                // Months. Minimums from the rules; KiddieTrac's defaults already exceed them.
                'retention_floor_months' => ['attendance' => 12, 'incidents' => 12, 'medication_permissions' => 12, 'trip_permissions' => 12,
                    'staff_records_after_leaving' => 36, 'substitute_days' => 18, 'cacfp' => self::US_CACFP_RETENTION_MONTHS],
                'terms' => ['registry' => 'Ohio Professional Registry (OPIN)', 'subsidy' => 'Publicly funded child care (PFCC)', 'quality_rating' => 'Step Up To Quality'],
            ],

            /* CALIFORNIA (2026-10-28, Anthony: "look for any US, california compliance related childcare items to be
               considered for this setup - full sweep"). Researched 2026-10-28 from the CCR Title 22 text (Cornell LII /
               Justia copies), the Health and Safety Code and CDSS / CDPH forms; sections cited per line. */
            'US-CA' => [
                'label' => 'California', 'country' => 'US', 'currency' => 'USD', 'timezone' => 'America/Los_Angeles',
                'authority' => 'Department of Social Services (CDSS), Community Care Licensing — CCR Title 22, Div. 12 (Ch. 1 centers, Ch. 3 family child care homes)',
                'license_types' => [
                    'ca_center' => 'Child care center (infant / preschool / school-age)',
                    'ca_small_fcch' => 'Small family child care home (up to 8)',
                    'ca_large_fcch' => 'Large family child care home (up to 14)',
                ],
                'ratios' => [
                    /* Teachers per child. Infant 1:4 (101416.5; 1 teacher may oversee 12 with aides; 12 sleeping infants
                       per teacher at nap); toddler program 18 months–3 years 1:6, group 12 (H&SC 1596.955 — optional
                       component; outside one, under-2s are infants and 2-year-olds preschool); preschool 1:12, or 1 teacher
                       + 1 aide per 15, or a qualified aide 1:18 (101216.3); school-age 1:14, 28 with an aide (101516.5).
                       Mixed ages: the youngest child sets the ratio (101516.5). The director counts only while teaching. */
                    'centre' => [
                        ['band' => 'infant', 'label' => 'Infant (under 18 months)', 'min_months' => 0, 'max_months' => 18, 'ratio' => 4, 'group' => 12],
                        ['band' => 'toddler', 'label' => 'Toddler program (18 months–3 years)', 'min_months' => 18, 'max_months' => 36, 'ratio' => 6, 'group' => 12],
                        ['band' => 'preschool', 'label' => 'Preschool (3 years to school age)', 'min_months' => 36, 'max_months' => null, 'ratio' => 12, 'group' => null],
                        ['band' => 'school_age', 'label' => 'School-age', 'min_months' => null, 'max_months' => null, 'ratio' => 14, 'group' => 28],
                    ],
                    'mixed_age' => 'youngest',
                    // 101230(c): one teacher (or an 18+ qualified aide) may supervise 24 napping children while the rest are on site.
                    'nap_relief' => ['max_hours' => null, 'factor' => 2, 'no_infants' => true],
                    'second_adult_at' => null,
                    /* Family child care homes (H&SC 1597.44 / 1597.465, 22 CCR 102416.5). Not a per-caregiver ratio: a
                       capacity table by infants (under 2). The provider's own children under 10 count. A large home needs
                       an assistant provider once it is past the small-home limits. */
                    'home' => ['engine' => 'ca_fcch', 'counts_own_under' => 10, 'infant_under_months' => 24,
                        'tiers' => [
                            'ca_small_fcch' => [
                                ['max' => 4, 'max_infants' => 4, 'staff' => 1],
                                ['max' => 6, 'max_infants' => 3, 'staff' => 1],
                                ['max' => 8, 'max_infants' => 2, 'staff' => 1, 'note' => '7–8 children only with a child in kindergarten or elementary school and another child at least 6, parents told in writing (and the owner\'s consent if rented)'],
                            ],
                            'ca_large_fcch' => [
                                ['max' => 4, 'max_infants' => 4, 'staff' => 1],
                                ['max' => 6, 'max_infants' => 3, 'staff' => 1],
                                ['max' => 8, 'max_infants' => 2, 'staff' => 1, 'note' => '7–8 children without an assistant only on the small-home conditions'],
                                ['max' => 12, 'max_infants' => 4, 'staff' => 2],
                                ['max' => 14, 'max_infants' => 3, 'staff' => 2, 'note' => '13–14 children only with a child in kindergarten or elementary school and another child at least 6, parents told in writing'],
                            ],
                        ]],
                ],
                // 101174(d) centers and 102417(g)(9)(A) homes: fire and disaster (earthquake, flood) drills at least every six months; keep the log 1 year.
                'drills' => [
                    ['type' => 'fire', 'every' => 'half_year', 'label' => 'Fire drill — at least every six months'],
                    ['type' => 'disaster', 'every' => 'half_year', 'label' => 'Disaster drill (earthquake / flood) — at least every six months'],
                ],
                'drill_note' => 'Your local fire authority (State Fire Marshal, Title 19) may ask for more. Keep the Emergency Disaster Plan (LIC 610) on site.',
                'background_checks' => [
                    // H&SC 1596.871: CDSS clearance (DOJ + FBI fingerprints by Live Scan) before first being present; DOJ sends subsequent arrest notices, so no renewal.
                    ['code' => 'livescan', 'label' => 'Criminal record clearance — DOJ + FBI fingerprints (Live Scan)', 'renew_years' => null],
                    // 22 CCR 101170.2 / 102370.2: Child Abuse Central Index check (LIC 198A) before working, living in or being present.
                    ['code' => 'caci', 'label' => 'Child Abuse Central Index (CACI, LIC 198A)', 'renew_years' => null],
                    ['code' => 'driver', 'label' => 'Driver record', 'renew_years' => null],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'background_check_note' => 'Clearance from CDSS before day one (Live Scan, plus the CACI form LIC 198A). In family child care homes every adult who lives there is cleared too. Arrests after clearance are reported to CDSS automatically.',
                'checks_required' => ['livescan', 'caci'],
                'household_checks' => true,
                'certifications' => [
                    // 101216(g): health screening incl. a TB test or risk assessment, no more than 1 year before to 7 days after hire (LIC 503).
                    ['code' => 'TB_Clearance', 'label' => 'Health screening + TB clearance (LIC 503)', 'within_days_of_hire' => 7],
                    // H&SC 1596.7995 (SB 792): influenza (yearly, or a signed declination), pertussis (Tdap) and measles (MMR), before starting.
                    ['code' => 'Staff_Immunizations', 'label' => 'Staff immunizations — flu, Tdap, MMR (SB 792)', 'within_days_of_hire' => 1],
                    // H&SC 1596.8662 (AB 1207): mandated reporter training within 90 days of hire, renewed every 2 years.
                    ['code' => 'Mandated_Reporter', 'label' => 'Mandated reporter training (renew every 2 years)', 'within_days_of_hire' => 90],
                    // H&SC 1596.866: at least one director or teacher per center (and each home licensee) holds the 15-hour EMSA course.
                    ['code' => 'Health_Safety_15', 'label' => '15-hour Preventive Health & Safety (EMSA) incl. nutrition + lead', 'within_days_of_hire' => null],
                    ['code' => 'First_Aid', 'label' => 'Pediatric first aid', 'within_days_of_hire' => null],
                    ['code' => 'CPR', 'label' => 'Pediatric CPR', 'within_days_of_hire' => null],
                    // 101216.1: teachers 12 ECE/CD units + experience; directors more (101215.1).
                    ['code' => 'ECE_Units', 'label' => 'ECE units (12 for a teacher)', 'within_days_of_hire' => null],
                    ['code' => 'CD_Permit', 'label' => 'Child Development Permit (CTC)', 'within_days_of_hire' => null],
                    ['code' => 'Food_Handler', 'label' => 'Food handler', 'within_days_of_hire' => null],
                    ['code' => 'Other', 'label' => 'Other', 'within_days_of_hire' => null],
                ],
                'pd_hours' => null,   // Title 22 sets no yearly hours (Child Development Permits renew on CTC hours instead)
                'immunization_schedule' => 'cdph_child_care',
                // H&SC 120325 + SB 277 (2016): no personal-belief exemptions for child care entry; medical exemptions only (CAIR-ME).
                'immunization_exemptions' => ['medical'],
                'immunization_note' => 'California: proof of every required dose for the child\'s age (CDPH IMM-230), within 30 days of each new age checkpoint. Only medical exemptions are accepted (SB 277). Report status to CDPH each fall.',
                // 101212(d): phone/fax licensing the next working day, written report (LIC 624) within 7 days; parent the same day.
                'incident' => ['serious_label' => 'Unusual incident / injury (LIC 624)', 'report_to' => 'Community Care Licensing (CDSS)', 'deadline' => 'next working day by phone, written LIC 624 within 7 days',
                    'same_day_parent_notice' => ['injury', 'medical_treatment', 'unusual_incident']],
                // 101221(g) children's records 3 years after leaving; 102416.1 personnel 3 years; 101174(d) drill log 1 year.
                'retention_floor_months' => ['children_records_after_leaving' => 36, 'staff_records_after_leaving' => 36, 'drills' => 12, 'cacfp' => self::US_CACFP_RETENTION_MONTHS],
                // 101229.1(a)(1): the adult signing a child in or out uses a full signature and the time.
                'sign_in' => ['full_signature' => true, 'note' => 'California: the adult dropping off or picking up signs in full, with the time (22 CCR 101229.1).'],
                // AB 2370 (2018): centers in buildings from before 2010 test drinking water for lead, then every 5 years.
                'facility_checks' => [
                    ['code' => 'lead_water', 'label' => 'Drinking water lead test (centers built before 2010, every 5 years — AB 2370)', 'every_years' => 5, 'only' => ['ca_center']],
                ],
                'terms' => ['registry' => null, 'registry_optional' => 'California ECE Workforce Registry', 'subsidy' => 'CDSS subsidized care (CalWORKs / Alternative Payment)', 'quality_rating' => 'Quality Counts California'],
            ],

            /* ALBERTA (2026-12-04, Anthony: family day homes first). Read from the Early Learning and Child Care
               Regulation (AR 143/2008, consolidated to AR 158/2025, 2025-09-30), the Family Day Home Program Standards
               Manual and the 2021 Family Day Home Agency handbook. Day homes are the enforced part; the facility rows
               are recorded for later and NOT enforced (engine 'alberta' has no evaluator yet, so facility rooms keep
               the room's own ratio exactly as before). */
            'CA-AB' => [
                'label' => 'Alberta', 'country' => 'CA', 'currency' => 'CAD', 'timezone' => 'America/Edmonton',
                'authority' => 'Early Learning and Child Care Act and Regulation (Alberta Children and Family Services)',
                'license_types' => [
                    'ab_centre' => 'Licensed facility-based program (day care)',
                    'ab_osc' => 'Out-of-school care program',
                    'ab_preschool' => 'Preschool program',
                    'ab_fdh_agency' => 'Family day home agency (office)',
                    'ab_fdh_home' => 'Family day home (agency-approved)',
                ],
                'ratios' => [
                    /* Facilities: App\Support\AlbertaRatios (2026-12-04). 'facility_mode' 'warn' = every shortfall is a warning and
                       "Check staffing" (no alerts; the room's own ratio still decides out of ratio); 'enforce' = these rows decide
                       the staff needed and the group size, so breach / over-group alerts follow them. Anthony's call to switch. */
                    'engine' => 'alberta',
                    'facility_mode' => 'warn',
                    // Regulation Schedule 1 s.27 (day care). Months; rest = ratio allowed while children rest.
                    'centre' => [
                        ['band' => 'infant', 'label' => 'Under 12 months', 'min_months' => 0, 'max_months' => 12, 'ratio' => 3, 'group' => 6, 'rest_ratio' => 6],
                        ['band' => 'young_toddler', 'label' => '12 to 19 months', 'min_months' => 12, 'max_months' => 19, 'ratio' => 4, 'group' => 8, 'rest_ratio' => 8],
                        ['band' => 'toddler', 'label' => '19 months to 3 years', 'min_months' => 19, 'max_months' => 36, 'ratio' => 6, 'group' => 12, 'rest_ratio' => 12],
                        ['band' => 'preschool', 'label' => '3 to 4 years', 'min_months' => 36, 'max_months' => 48, 'ratio' => 8, 'group' => 16, 'rest_ratio' => 16],
                        ['band' => 'preschool_older', 'label' => '4 years and older', 'min_months' => 48, 'max_months' => null, 'ratio' => 10, 'group' => 20, 'rest_ratio' => 20],
                    ],
                    'mixed_age' => 'majority',   // a mixed group uses the row for the age of most children (s.27)
                    'no_infants_in_mixed' => ['from' => '08:30', 'to' => '16:30', 'when_infants_at_least' => 3],
                    'osc' => ['ratio' => 15, 'group' => 30],                                   // s.27.1
                    'preschool_program' => [[19, 36, 6], [36, null, 12]],                      // s.27.2: [from, to, children per staff]
                    'min_two_adults_at' => 7,                                                   // s.28
                    'nap_relief' => null,
                    // FDH Program Standard 6: max 6 children (the educator's own children NOT counted in the 6),
                    // max 3 aged 36 months or younger and max 2 aged 24 months or younger (own children COUNTED).
                    // Visiting children count unless their own adult supervises them. Time-limited exemptions exist.
                    'home' => ['engine' => 'ab_fdh', 'max' => 6, 'max_at_or_under_36m' => 3, 'max_at_or_under_24m' => 2,
                        'own_children_in_max' => false, 'own_children_in_age_limits' => true],
                ],
                'drills' => [['type' => 'fire', 'every' => 'month', 'label' => 'Fire drill — monthly']],   // FDH Standard 10B
                // Schedule 1 s.25 / FDH Standard 3: criminal record check WITH a vulnerable sector search, dated no more than
                // 6 months before starting, renewed every 3 years; new staff have 8 weeks to provide it and no unsupervised
                // access to children until they do. Day homes: every adult 18+ living in the home too.
                'background_checks' => [
                    // 'before_start_months' / 'provide_within_weeks' (2026-12-04): StaffCompliance flags a check dated too long
                    // before the hire date, and counts the 8 weeks from hire when none is on file yet.
                    ['code' => 'vss', 'label' => 'Criminal record check with vulnerable sector search', 'renew_years' => 3,
                        'before_start_months' => 6, 'provide_within_weeks' => 8,
                        'rule' => 'Dated within 6 months before starting (8 weeks to provide it, no unsupervised access until then), then every 3 years'],
                    // Day home educators also need a Child Intervention record check (Anthony, 2026-12-04: required, tracked with
                    // expiry). 'applies_to' limits a requirement to people holding one of those roles at a home of those licence
                    // types (App\Support\StaffCompliance). Renewal assumed every 3 years, like the criminal record check.
                    ['code' => 'circ', 'label' => 'Child Intervention record check', 'renew_years' => 3,
                        'rule' => 'Day home educators: before caring for children, then every 3 years',
                        'applies_to' => ['roles' => ['educator'], 'license_types' => ['ab_fdh_home']]],
                    ['code' => 'criminal', 'label' => 'Criminal record check (no vulnerable sector search)', 'renew_years' => 3],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'checks_required' => ['vss', 'circ'],
                // Regulation s.13.1 certification levels. Level 1 within 6 months of hire (Sched. 1 s.29, s.30.2) and, for
                // day home educators, within 6 months of approval (FDH Standards 4, 14). Level 2/3 are mix rules for
                // facilities (s.26, s.30) — catalogue only for now.
                'certifications' => [
                    ['code' => 'AB_ECE_L1', 'label' => 'Level 1 Early Childhood Educator', 'within_days_of_hire' => null, 'within_months_of_hire' => 6,
                        'satisfied_by' => ['AB_ECE_L2', 'AB_ECE_L3']],
                    ['code' => 'AB_ECE_L2', 'label' => 'Level 2 Early Childhood Educator', 'within_days_of_hire' => null],
                    ['code' => 'AB_ECE_L3', 'label' => 'Level 3 Early Childhood Educator', 'within_days_of_hire' => null],
                    // Day home educators: current child care first aid before caring for children (Anthony, 2026-12-04);
                    // 'required' = due from the hire date, flagged when missing or expired.
                    ['code' => 'First_Aid', 'label' => 'Child care first aid', 'within_days_of_hire' => null, 'required' => true,
                        'rule' => 'Day home educators: before caring for children; keep it current',
                        'applies_to' => ['roles' => ['educator'], 'license_types' => ['ab_fdh_home']]],
                    ['code' => 'CPR', 'label' => 'CPR', 'within_days_of_hire' => null],
                    ['code' => 'Food_Handler', 'label' => 'Food Handler', 'within_days_of_hire' => null],
                    ['code' => 'Other', 'label' => 'Other', 'within_days_of_hire' => null],
                ],
                'pd_hours' => null,
                /* ECE CERTIFICATION LEVEL (2026-12-04): the highest of these certifications on file is the person's level, shown
                   with the Alberta certificate number (terms.registry, kept in users.registry_number). The number is asked
                   only of people with a level on file ('registry_needs_level'); Level 1 itself is the certification rule above. */
                'ece_levels' => ['AB_ECE_L1' => 1, 'AB_ECE_L2' => 2, 'AB_ECE_L3' => 3],
                /* STAFF ON DUTY IN A FACILITY (Schedule 1, day care programs; 2026-12-04) - warn, never block. Counted from the
                   staff on shift or clocked in at the location right now (educators and directors):
                     - during core hours, at least 1 in 3 of them certified Level 2 or higher;
                     - the program supervisor (the location's director) certified Level 3;
                     - someone with current child care first aid on duty whenever children are there;
                     - at least 1 in 2 of them with current first aid.
                   NEEDS CONFIRMATION: the core-hours window (09:00-16:00 here) and whether 1-in-2 first aid counts staff on
                   duty or all staff - see 'confirm'. Day homes are not covered (one educator; Standard 6 handles them). */
                'staff_mix' => ['only' => ['ab_centre', 'ab_osc', 'ab_preschool'], 'core_hours' => ['09:00', '16:00'],
                    'level2_one_in' => 3, 'supervisor_level' => 3, 'first_aid_one_in' => 2, 'first_aid_always' => true,
                    'first_aid_code' => 'First_Aid',
                    'confirm' => 'Core hours (09:00-16:00) and the 1-in-2 first aid count are set to be confirmed against the regulation.'],
                'immunization_schedule' => null,   // status recorded only
                /* FDH Standards 8 / 10A, FDH Agency handbook (2021), facility handbook: the program tells the parent and the
                   agency immediately; the agency reports to Child Care Connect immediately on learning (phone/email; within
                   24 hours if that is not possible) and sends the written Incident Report within 2 working days. If the
                   ministry asks the agency to investigate: inspect within 2–5 working days, final written report within 12
                   working days of the incident. */
                'incident' => ['serious_label' => 'Reportable incident', 'report_to' => 'Child Care Connect (Alberta)',
                    'deadline' => 'immediately (within 24 hours if not possible); written report within 2 working days',
                    'jurisdiction_engine' => 'ab',
                    'initial_hours' => 24, 'written_working_days' => 2,
                    'investigation' => ['inspect_working_days_min' => 2, 'inspect_working_days_max' => 5, 'final_working_days' => 12],
                    'contact' => ['phone' => '1-844-644-5165', 'email' => 'jet.childcareconnect@gov.ab.ca'],
                    'reportable_types' => [
                        'evacuation' => 'Emergency evacuation',
                        'unexpected_closure' => 'Unexpected program closure',
                        'intruder' => 'Intruder',
                        'serious_injury_illness' => 'Serious illness or injury needing emergency health care or an overnight hospital stay',
                        'medication_error' => 'Medication administration error',
                        'child_death' => 'Death of a child',
                        'missing_child' => 'Unexpected absence of a child (lost or missing)',
                        'non_custodial_removal' => 'Child removed by a non-custodial parent',
                        'abuse_allegation' => 'Allegation of abuse or neglect by an educator or resident',
                        'child_criminal_offence' => 'Criminal offence by a child',
                        'unattended_after_hours' => 'Child left unattended outside operating hours',
                    ],
                    // Contact police and/or Child Intervention Services immediately; the day home closes until inspected.
                    'police_or_cis_types' => ['serious_injury_illness', 'child_death', 'abuse_allegation'],
                    /* ON-SITE NOTICE (Alberta, since June 1, 2026): after a high-risk, possibly criminal incident the program
                       posts a notice where parents can see it within one business day. Announced for facilities; Anthony
                       (2026-12-04): build it for day homes too, labelled, and an agency marks it "not needed" when licensing
                       says it does not apply. */
                    'onsite_notice' => ['working_days' => 1,
                        'types' => ['abuse_allegation', 'intruder', 'non_custodial_removal', 'child_criminal_offence', 'child_death'],
                        'label' => 'On-site notice to families posted',
                        'rule' => 'Within 1 business day — Alberta\'s high-risk incident notice (since June 1, 2026)',
                        'note' => 'Alberta announced this notice for licensed facilities. If your licensing officer says it does not apply to your day homes, mark it "Not needed".'],
                    'communicable_disease_to' => 'Alberta Health Services'],
                // Months. Sched. 1 s.23(2)(c): attendance + staff records 2 years; FDH agency records 2 years (FDH 6C,
                // Program Standard 2); Affordability Grant claim records 6 years after the agreement ends.
                'retention_floor_months' => ['attendance' => 24, 'incidents' => 24, 'staff_records_after_leaving' => 24, 'grant_claims' => 72],
                'complaints' => ['monthly_record' => true, 'record_label' => 'Family Day Home Program Complaint Record', 'submit_to' => 'the ministry, monthly',
                    'only' => ['ab_fdh_agency', 'ab_fdh_home']],
                /* THE DAY HOME MONITORING CYCLE (Family Day Home Standards Manual, agency Standards 2, 4, 5 and 5A). Every
                   active home: at least six home visits a year, scheduled and unscheduled, and a visit every two months; two
                   home and safety inspections a year (may be done on one of the six visits); a yearly performance assessment
                   with a written training plan; the initial screening checklist kept on file; every contact documented.
                   Our own checklists, built from the manual's required items - not the ministry's forms. 'every_months' sets
                   the next due date from the last one filed; a home with none counts from the day it was added. */
                'monitoring' => ['only' => ['ab_fdh_home'], 'due_soon_days' => 14,
                    'forms' => [
                        'ab_home_visit' => ['every_months' => 2, 'per_year' => 6, 'label' => 'Home visit',
                            'rule' => 'At least 6 visits a year (scheduled and unscheduled), one every 2 months — agency Standard 2'],
                        'ab_safety_inspection' => ['every_months' => 6, 'per_year' => 2, 'label' => 'Home and safety inspection',
                            'rule' => '2 a year; may be done on one of the 6 visits — agency Standard 2 and Program Standard 10B'],
                        'ab_annual_assessment' => ['every_months' => 12, 'per_year' => 1, 'label' => 'Yearly assessment and training plan',
                            'rule' => 'A performance assessment at least once a year, and a written training plan — agency Standards 4 and 5A'],
                        'ab_initial_screening' => ['once' => true, 'label' => 'Initial screening checklist',
                            'rule' => 'Kept on file for every approved educator — agency Standard 4'],
                        'ab_contact' => ['log' => true, 'label' => 'Contact record',
                            'rule' => 'Every contact with a home is documented — agency Standard 5'],
                    ]],
                /* LICENSING NOTICES (FDH Standards 6D, 7D; ELCC Act s.18.921 / 18.922, Reg. s.6.4): a Statutory Director's
                   report, a variation / condition / provision, an order to remedy, a probationary licence, a cancellation or
                   an administrative penalty goes to the affected educators within 2 days and the parents within 3 days of the
                   agency receiving it; parents by email or text when a portal is used; the agency keeps proof it was sent. */
                'licensing_notices' => ['educators_days' => 2, 'parents_days' => 3,
                    'rule' => 'Educators within 2 days and parents within 3 days of receiving it, with a copy of any report; keep proof it was sent - FDH Standards 6D and 7D'],
                /* Affordability Grant monthly claims + ECE Workforce Supports hours (2026-12-04): the rates, caps and thresholds
                   are the platform setting 'ab_affordability' (App\Support\AlbertaAffordability), not here, so a platform admin
                   can correct them without a deploy. Present = the Funding claims screen shows for the agency. */
                'affordability' => ['claims' => 'Child Care Licensing Portal', 'records_years_after_agreement' => 6],
                'privacy_note' => 'Alberta PIPA s.13.1: tell families about service providers outside Canada.',
                'terms' => ['registry' => 'Alberta ECE certificate number', 'registry_needs_level' => true, 'subsidy' => 'Affordability grant', 'quality_rating' => null],
            ],

            'CA-BC' => [
                'label' => 'British Columbia', 'country' => 'CA', 'currency' => 'CAD', 'timezone' => 'America/Vancouver',
                'authority' => 'Community Care and Assisted Living Act — Child Care Licensing Regulation',
                'license_types' => ['bc_centre' => 'Licensed group child care', 'bc_family' => 'Licensed family child care'],
                'ratios' => ['centre' => [
                    ['band' => 'infant', 'label' => 'Infant/toddler', 'ratio' => 4, 'group' => null],
                    ['band' => 'preschool', 'label' => 'Preschool', 'ratio' => 8, 'group' => null],
                ], 'mixed_age' => null, 'nap_relief' => null, 'home' => null],
                'drills' => [['type' => 'fire', 'every' => 'month', 'label' => 'Fire drill — monthly']],
                'background_checks' => [
                    ['code' => 'criminal', 'label' => 'Criminal Records Review Program', 'renew_years' => 5],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'certifications' => null,
                'pd_hours' => null,
                'immunization_schedule' => null,   // status recorded only
                'incident' => ['serious_label' => 'Reportable incident', 'report_to' => null, 'deadline' => null],
                'retention_floor_months' => null,
                'terms' => ['registry' => null, 'subsidy' => 'ChildCareBC / ACCB', 'quality_rating' => null],
            ],

            /* NOVA SCOTIA (2026-12-05, Anthony: centres first). Sources, all read 2026-12-04:
                 - Early Learning and Child Care Regulations, novascotia.ca/just/regulations/regs/elcc.htm - an UNOFFICIAL
                   consolidation current to N.S. Reg. 165/2020 (Oct 27, 2020). Later amendments not found: confirm.
                 - Licensee Manual Section A (rev. Sept 1, 2020); Section E Family Home Child-Care (May 2021); Section G
                   Family Communications Plan (May 2020) - childcarenovascotia.ca/resources/ministerial-requirements.
               Unclear or conflicting rules are recorded here with a 'confirm' note and never enforced. Ratios are warnings
               only (App\Support\NsRatios), like Alberta. */
            'CA-NS' => [
                'label' => 'Nova Scotia', 'country' => 'CA', 'currency' => 'CAD', 'timezone' => 'America/Halifax',
                'authority' => 'Early Learning and Child Care Act and Early Learning and Child Care Regulations (Department of Education and Early Childhood Development)',
                'license_types' => [
                    'ns_centre_full' => 'Full-day program (licensed facility)',
                    'ns_centre_part' => 'Part-day program (licensed facility)',
                    'ns_school_age' => 'School-age program (licensed facility)',
                    'ns_fh_agency' => 'Family home child care agency (office)',
                    'ns_fh_home' => 'Family child-care home (agency-approved)',
                    'ns_centre' => 'Licensed child care facility (older setting - pick full-day, part-day or school-age)',
                ],
                'ratios' => [
                    'engine' => 'ns',   // App\Support\NsRatios - warnings only
                    // Reg. s.2 age groups; s.34(1) staff-to-children ratios; s.34(3) most children in one indoor room. Full-day.
                    'centre' => [
                        ['band' => 'infant', 'label' => 'Infant (under 18 months)', 'min_months' => 0, 'max_months' => 18, 'ratio' => 4, 'group' => 10],
                        ['band' => 'toddler', 'label' => 'Toddler (18 to 35 months)', 'min_months' => 18, 'max_months' => 36, 'ratio' => 6, 'group' => 18],
                        ['band' => 'preschool', 'label' => 'Preschooler (36 months and older, not in school)', 'min_months' => 36, 'max_months' => null, 'ratio' => 8, 'group' => 24],
                    ],
                    // Full-day: preschoolers together with toddlers over 30 months 1:7, group 24; any other mix uses the youngest child.
                    'mixed_toddler_over_months' => 30, 'mixed_preschool_toddler' => ['ratio' => 7, 'group' => 24],
                    'mixed_age' => 'youngest',
                    // Part-day: toddlers over 30 months and preschoolers 1:12, group 24.
                    'part_day' => ['ratio' => 12, 'group' => 24, 'min_months' => 30],
                    // School-age: 1:15 (group 30); 1:12 with 8 or more pre-primary children, or pre-primary only; s.34(2A) 1:10 on
                    // school closure days when pre-primary children attend (we cannot tell closure days: noted, not checked).
                    'school_age' => ['ratio' => 15, 'group' => 30, 'pre_primary_ratio' => 12, 'pre_primary_at_least' => 8, 'closure_day_pre_primary_ratio' => 10],
                    'min_staff_age' => 16,   // s.36(1): only staff 16 or older count - not checked (no birth dates for staff)
                    'nap_relief' => null,
                    /* Family child-care home, s.15A and s.34(1): at most 7 children INCLUDING the provider's own; with 4 to 7
                       children no more than 3 under 3 years, and no more than 2 of those infants; school-age only: up to 9;
                       at most 3 infants, and then no other children. */
                    'home' => ['engine' => 'ns_fhcc', 'max' => 7, 'own_children_in_max' => true, 'own_children_in_age_limits' => true,
                        'under_3_from_total' => 4, 'max_under_3' => 3, 'max_infants_with_others' => 2, 'max_infants' => 3, 'school_age_only_max' => 9,
                        'infant_under_months' => 18, 'under_3_months' => 36,
                        // Own children count only while they are in the home (Anthony, 2026-12-05): a recorded own child marked
                        // away for today (at school, with family) is left out (App\Support\OwnChildren::monthsPresent).
                        'own_children_presence' => true,
                        'own_children_rule' => 'Your own children count toward the 7 and the age limits while they are in the home. Record a birth date for each (no names). When one is away - at school or with family - mark them away for today and they are not counted.',
                        'confirm' => 'Pre-primary children: s.34(1) gives 1:9 for school-age and pre-primary children; s.15A(3) allows 9 for school-age only. We apply 9 only when every child is in school.'],
                ],
                // Reg. s.50A(3): an emergency evacuation drill at least once a month, facilities and family homes.
                'drills' => [['type' => 'fire', 'every' => 'month', 'label' => 'Emergency evacuation drill — monthly']],
                'drill_note' => 'Nova Scotia: an emergency evacuation drill at least once a month (Regulations s.50A(3)). Keep the fire safety plan, emergency numbers and the safe meeting place posted.',
                /* Reg. s.43: everyone 18+ with contact (staff, volunteers, people living in the home): vulnerable sector check,
                   renewed every 5 years; everyone 13+: Child Abuse Register check, renewed every 3 years. A new employee's
                   results must be less than 2 years old before they start, and nobody has contact with children until the
                   results are in and clear. A refused vulnerable sector check is replaced by proof of the refusal plus a
                   criminal record check (s.43(8)). */
                'background_checks' => [
                    ['code' => 'vss', 'label' => 'Vulnerable sector check', 'renew_years' => 5, 'before_start_months' => 24, 'from_age' => 18,
                        'rule' => 'Before any contact with children - results less than 2 years old - then every 5 years'],
                    ['code' => 'abuse_register', 'label' => 'Child Abuse Register check', 'renew_years' => 3, 'before_start_months' => 24, 'from_age' => 13,
                        'rule' => 'Before any contact with children - results less than 2 years old - then every 3 years'],
                    ['code' => 'criminal', 'label' => 'Criminal record check (when a vulnerable sector check is refused)', 'renew_years' => 5],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'checks_required' => ['vss', 'abuse_register'],
                'background_check_note' => 'Nova Scotia: no contact with children until the results are in and clear (Regulations s.43(10)). If a vulnerable sector check is refused, keep proof of the refusal and a criminal record check.',
                // People living in a family child-care home (s.43(3)-(4)): by age. Visitors and occasional guests are not checked (Section E 11.2).
                'household_checks' => ['by_age' => [['code' => 'vss', 'from_age' => 18], ['code' => 'abuse_register', 'from_age' => 13]],
                    'note' => 'Everyone 18 or older who lives in the home needs a vulnerable sector check (every 5 years); everyone 13 or older needs a Child Abuse Register check (every 3 years).'],
                /* ECE classification (Reg. s.36, Licensee Manual Section D). Level 1-3 and school-age approval are what the 2/3 rule
                   counts; Entry Level is a classification below Level 1. First aid with infant CPR for everyone working with
                   children (s.28(1); online-only courses are not accepted). Orientation within 6 months of hire (s.37, hired on
                   or after Sept 1, 2018). */
                'certifications' => [
                    ['code' => 'NS_ECE_ENTRY', 'label' => 'ECE Entry Level classification', 'within_days_of_hire' => null],
                    ['code' => 'NS_ECE_L1', 'label' => 'ECE Level 1 classification', 'within_days_of_hire' => null],
                    ['code' => 'NS_ECE_L2', 'label' => 'ECE Level 2 classification', 'within_days_of_hire' => null],
                    ['code' => 'NS_ECE_L3', 'label' => 'ECE Level 3 classification', 'within_days_of_hire' => null],
                    ['code' => 'NS_SCHOOL_AGE', 'label' => 'School-age approval', 'within_days_of_hire' => null],
                    ['code' => 'First_Aid', 'label' => 'First aid with infant CPR', 'within_days_of_hire' => null, 'required' => true,
                        'rule' => 'Before working with children; keep it current (online-only courses are not accepted)'],
                    ['code' => 'NS_ORIENTATION', 'label' => 'Orientation training', 'within_days_of_hire' => null, 'within_months_of_hire' => 6,
                        'satisfied_by' => ['NS_ECE_L1', 'NS_ECE_L2', 'NS_ECE_L3', 'NS_SCHOOL_AGE'],
                        'rule' => 'Within 6 months of hire, or comparable post-secondary courses (Regulations s.37)'],
                    ['code' => 'CPR', 'label' => 'CPR', 'within_days_of_hire' => null],
                    ['code' => 'Food_Handler', 'label' => 'Food Handler', 'within_days_of_hire' => null],
                    ['code' => 'Other', 'label' => 'Other', 'within_days_of_hire' => null],
                ],
                'ece_levels' => ['NS_ECE_L1' => 1, 'NS_ECE_L2' => 2, 'NS_ECE_L3' => 3],
                // s.38: 30 hours in every 3 years from the classification date (Classification Services). Phase 2 (2026-12-05):
                // counted in rolling 3-year cycles from the date of the person's classification (StaffCompliance::forUser);
                // unclassified staff have no PD requirement. Family home providers: 5 hours a year (Section E 10.1) - Phase 3 (2026-12-05):
                // 'provider' below, counted per calendar year for a care provider in a family home (App\Support\NsFamilyHome::isProvider).
                'pd_hours' => ['hours' => 30, 'cycle_years' => 3, 'cycle_from' => 'classification',
                    'classification_codes' => ['NS_ECE_L1', 'NS_ECE_L2', 'NS_ECE_L3', 'NS_SCHOOL_AGE'], 'label' => '30 hours every 3 years from the classification date',
                    'provider' => ['hours' => 5, 'year_starts_month' => 1, 'label' => '5 hours of workshops a year (family home care provider, Section E 10.1)']],
                'pd_rule' => ['hours' => 30, 'years' => 3, 'from' => 'classification', 'provider_hours_per_year' => 5, 'enforced' => true],
                /* FAMILY HOME AGENCIES (Phase 3, 2026-12-05; App\Support\NsFamilyHome). Ministerial Requirements for Family Home
                   Child-Care (Section E, May 2021). The checklists ride the inspection-forms machinery; the cycle shows on the
                   Inspection forms screen and kt:ns-incident-deadlines rings when one is due. */
                'monitoring' => ['only' => ['ns_fh_home'], 'due_soon_days' => 7, 'substitute_days_per_year' => 20, 'week_hours_cap' => 65,
                    'forms' => [
                        'ns_consultant_visit' => ['every_days' => 30, 'label' => 'Consultant visit',
                            'rule' => 'At least once every 30 days, documented and kept at the agency; the latest report posted in the home — Section E 7.2, Section G 4.2(vi)'],
                        'ns_provider_assessment' => ['every_months' => 12, 'label' => 'Yearly assessment',
                            'rule' => 'Each care provider and home assessed every year — Section E 7.1, Reg. 14(b)'],
                        'ns_visitor_declaration' => ['once' => true, 'label' => 'Visitor declaration',
                            'rule' => 'The care provider\'s signed Visitor Declaration on file — Section E 11, Appendix A'],
                        'ns_inspection_report' => ['log' => true, 'label' => 'Inspection reports',
                            'rule' => 'Every Licensing Officer report kept while the agency manages the home, and posted in the home — Section E 5.4-5.5'],
                        'ns_substitute_care' => ['log' => true, 'label' => 'Substitute care',
                            'rule' => 'No more than 20 days a year; substitute 18+, records checks, First Aid and infant CPR; parents told in advance — Section E 8'],
                        'ns_overnight_approval' => ['log' => true, 'label' => 'Overnight approval',
                            'rule' => 'Extended hours or overnight care only with the agency\'s advance approval — Section E 9.3'],
                        'ns_play_group' => ['agency_wide' => true, 'label' => 'Play group',
                            'rule' => 'A play group every month at an agency approved play space; adults, children and activities recorded — Section E 4'],
                    ]],
                /* FAMILY HOME GRANTS (Phase 3): estimates for the agency's records. The Infant Toddler Grant is per enrolled child
                   0-35 months per day; the daily rate is the agency's to enter until the Department's figure is confirmed here. */
                'home_grants' => [
                    'infant_toddler' => ['rate' => null, 'max_age_months' => 35,
                        'note' => 'Daily rate to be confirmed with the Department (the province announced $10 a day per infant space for centre and home operators in February 2023). Enter your agency\'s rate.'],
                    'notes' => ['Classification grant: by the care provider\'s classification level - record the amount from your agreement.',
                        'Retirement and benefits: record whether the care provider is enrolled.'],
                ],
                /* POSTINGS (Section G 4.2): what must be posted in a visible place at each facility and family home. */
                'postings' => ['items' => [
                    'act_regs' => ['label' => 'The Early Learning and Child Care Act and Regulations', 'ref' => '4.2(i)'],
                    'licence' => ['label' => 'The licence for the facility or agency', 'ref' => '4.2(ii)'],
                    'handbook' => ['label' => 'The parent handbook', 'ref' => '4.2(iii)'],
                    'committee' => ['label' => 'Parent committee members and the most recent minutes', 'ref' => '4.2(iv)'],
                    'inspection' => ['label' => 'The report of the most recent Department inspection', 'ref' => '4.2(v)'],
                    'consultant_visit' => ['label' => 'The report of the most recent family home consultant visit', 'ref' => '4.2(vi)', 'homes_only' => true],
                    'behaviour' => ['label' => 'The behaviour guidance policy', 'ref' => '4.2(vii)'],
                    'menu' => ['label' => 'The current menu', 'ref' => '4.2(viii)'],
                    'daily_program' => ['label' => 'The daily program plan and routine', 'ref' => '4.2(ix)'],
                    'sticker' => ['label' => 'The licensing sticker', 'ref' => '4.2(x)'],
                    'funding_notice' => ['label' => 'Notification of funding provided to the licensee by the Department', 'ref' => '4.2(xi)'],
                    'minister' => ['label' => 'Anything else the Minister has asked for in writing', 'ref' => '4.2(xii)'],
                ]],
                /* PARENT COMMITTEE (Section G 4.5-4.8, Reg. 47(3)). */
                'committee' => ['min_members' => 5, 'min_parents' => 3, 'meetings_per_year' => 2,
                    'rule' => 'At least 5 members: 3 or more parents of enrolled children, a licensee representative (at every meeting), a staff member or care provider; parents are the majority. At least 2 meetings a year; the latest minutes posted. Remote meetings are fine if parents can also meet in person.'],
                /* CHILD FILES (Reg. 30, Licensee Manual A72-A74): complete before the first day. Some items are read from the
                   child's record; the rest are ticked. The development report: every 6 months (documentation shared with parents). */
                'child_file' => ['dev_report_months' => 6, 'items' => [
                    'application' => ['label' => 'Application for enrolment, signed', 'auto_from' => 'date of birth and a parent on file'],
                    'physician' => ['label' => 'Physician', 'auto_from' => 'doctor on the child\'s record'],
                    'emergency' => ['label' => 'Emergency contacts', 'auto_from' => 'family emergency contacts'],
                    'pickup' => ['label' => 'People the child may be released to', 'auto_from' => 'authorised pick-ups'],
                    'health' => ['label' => 'Health questionnaire'],
                    'immunization' => ['label' => 'Immunization dates (or the parent\'s response)', 'auto_from' => 'immunization records'],
                    'consents' => ['label' => 'Consents: emergency treatment, outings, transport, walks'],
                    'special' => ['label' => 'Special requirements (feeding, diet, rest, exercise) - or none'],
                    'handbook_received' => ['label' => 'Parent received the handbook'],
                ]],
                /* INFANT AND TODDLER DAILY RECORDS (Section G 5.1-5.2): the day's record with room for the parent's comments and
                   questions, available every day, kept at least 6 months. */
                'daily_record' => ['keep_months' => 6, 'max_age_months' => 35,
                    'rule' => 'A daily record for each infant and toddler, with space for the parent to comment and ask questions, available every day and kept at least 6 months — Section G 5.1'],
                /* STAFF MIX (Phase 2, App\Support\NsStaffMix - warn only): Reg. 36(4)-(5) two thirds classified, 40(1)-(4) director
                   and acting director qualifications, 35(2)-(3) director or acting director present during operating hours. */
                'ns_staff_mix' => ['only' => ['ns_centre_full', 'ns_centre_part', 'ns_school_age', 'ns_centre'], 'classified_share' => 0.66,
                    'director_level' => 2, 'acting_long_weeks' => 3, 'school_age_code' => 'NS_SCHOOL_AGE',
                    'confirm' => 'The Licensee Manual\'s "In Practice" note asks Level 2 or 3 of an acting director who started after May 1, 2012; the regulation (s.40(3)) says Level 1 for under 3 weeks. We check the regulation.'],
                /* FUNDING (Phase 2, App\Support\NsFunding). Every figure has an effective date; 'confirmed' = checked against the
                   published source named. Source: QIG Operator Guide (EECD, 2026/27 edition) - Fee Reduction Rates (effective
                   December 31, 2022), Appendix C funding rates (April 1, 2026 - March 31, 2027), Appendix D reporting periods;
                   Child Care Subsidy Program Terms and Conditions v4.0. */
                'ns_funding' => [
                    'fee_reduction' => [
                        ['from' => '2022-12-31', 'confirmed' => true, 'source' => 'QIG Operator Guide 2026/27, Fee Reduction Rates effective December 31, 2022',
                            'rates' => ['infant' => 23.00, 'toddler' => 18.25, 'preschool_part' => 4.50, 'preschool_full' => 18.25,
                                'school_age_full' => 10.00, 'school_age_before_after' => 6.00, 'school_age_after' => 4.50, 'school_age_before' => 3.00]],
                    ],
                    'qig' => [
                        'rates' => [
                            ['from' => '2026-04-01', 'to' => '2026-09-30', 'confirmed' => true, 'source' => 'QIG Operator Guide 2026/27, Appendix C',
                                'ece' => [1 => [16.70, 17.60, 18.51, 19.45, 20.40], 2 => [17.70, 18.65, 19.64, 20.65, 21.68], 3 => [17.04, 18.04, 19.05, 20.09, 21.17]],
                                'director' => [1 => [19.14, 20.19, 21.30, 22.42, 23.59], 2 => [20.13, 21.27, 22.45, 23.66, 24.91], 3 => [19.25, 20.42, 21.64, 22.91, 24.19]],
                                'assistant_director' => [1 => [17.93, 18.90, 19.91, 20.94, 21.98], 2 => [18.90, 19.95, 21.03, 22.14, 23.28], 3 => [18.12, 19.22, 20.33, 21.50, 22.68]],
                                'entry_level' => 5.64, 'untrained' => 5.37, 'app_premium' => 1.73,
                                'unconfirmed' => ['Entry-level / untrained hourly funding rates (the guide\'s table layout is unclear about which figure is which)',
                                    'The order of the Level 2 and Level 3 rate rows (Level 3 shows lower than Level 2 in the guide\'s table)']],
                            ['from' => '2026-10-01', 'to' => '2027-03-31', 'confirmed' => true, 'source' => 'QIG Operator Guide 2026/27, Appendix C (October 1, 2026 entry-level / untrained rates)',
                                'ece' => [1 => [16.70, 17.60, 18.51, 19.45, 20.40], 2 => [17.70, 18.65, 19.64, 20.65, 21.68], 3 => [17.04, 18.04, 19.05, 20.09, 21.17]],
                                'director' => [1 => [19.14, 20.19, 21.30, 22.42, 23.59], 2 => [20.13, 21.27, 22.45, 23.66, 24.91], 3 => [19.25, 20.42, 21.64, 22.91, 24.19]],
                                'assistant_director' => [1 => [17.93, 18.90, 19.91, 20.94, 21.98], 2 => [18.90, 19.95, 21.03, 22.14, 23.28], 3 => [18.12, 19.22, 20.33, 21.50, 22.68]],
                                'entry_level' => 5.70, 'untrained' => 5.42, 'app_premium' => 1.73,
                                'unconfirmed' => ['Entry-level / untrained hourly funding rates (the guide\'s table layout is unclear about which figure is which)',
                                    'The order of the Level 2 and Level 3 rate rows (Level 3 shows lower than Level 2 in the guide\'s table)']],
                        ],
                        'periods' => [
                            ['year' => '2026/27', 'confirmed' => true, 'numbering_confirmed' => false, 'list' => [
                                ['2026-04-01', '2026-04-10'], ['2026-04-13', '2026-04-24'], ['2026-04-27', '2026-05-08'], ['2026-05-11', '2026-05-22'],
                                ['2026-05-25', '2026-06-05'], ['2026-06-08', '2026-06-19'], ['2026-06-22', '2026-07-03'], ['2026-07-06', '2026-07-17'],
                                ['2026-07-20', '2026-07-31'], ['2026-08-03', '2026-08-14'], ['2026-08-17', '2026-08-28'], ['2026-08-31', '2026-09-11'],
                                ['2026-09-14', '2026-09-25'], ['2026-09-28', '2026-10-09'], ['2026-10-12', '2026-10-23'], ['2026-10-26', '2026-11-06'],
                                ['2026-11-09', '2026-11-20'], ['2026-11-23', '2026-12-04'], ['2026-12-07', '2026-12-18'], ['2026-12-21', '2027-01-01'],
                                ['2027-01-04', '2027-01-15'], ['2027-01-18', '2027-01-29'], ['2027-02-01', '2027-02-12'], ['2027-02-15', '2027-02-26'],
                                ['2027-03-01', '2027-03-12'], ['2027-03-15', '2027-03-26'], ['2027-03-29', '2027-03-31'],
                            ]],
                        ],
                        'notes' => [
                            'Funding is paid only when the employee is paid the full wage-scale rate (Appendix A); overtime premiums are not funded.',
                            'Director / assistant director hours: up to 100% of operating hours a week (24 children and under: shared, out-of-ratio up to 50% to 20 h; 25 and over: 80 h combined, out-of-ratio up to 40 h).',
                            'Any one person is funded for no more than the greater of the centre\'s operating hours or 30 hours a week.',
                            'Hours of staff funded by the Inclusion Support Grant are not claimed on QIG.',
                        ],
                    ],
                    'subsidy' => ['confirmed' => true, 'source' => 'Child Care Subsidy Program Terms and Conditions, version 4.0',
                        'sick_max' => 5, 'absent_max' => 3, 'vacation_per_year' => 15, 'vacation_first_year_per_month' => 1.25, 'vacation_shared_custody_extra' => 5,
                        'fiscal_year_starts_month' => 4, 'claim_due_day' => 15, 'reminder_day' => 10,
                        'per_diem_max' => ['infant' => 22.00, 'toddler' => 20.00, 'preschool' => 19.00, 'school_age' => 17.70]],
                ],
                'immunization_schedule' => null,
                /* INCIDENTS (Reg. s.30, 30A, 30B; Licensee Manual A66-A70). App\Support\NovaScotiaIncidents holds the steps.
                   - Notable situation (bites, minor falls, scrapes, communicable disease): medical help + parents told at once;
                     a summary report signed by each staff member involved, with a place for the parent's signature, filed in
                     each affected child's file (one form per child, other children's names kept out).
                   - Serious incident (5 kinds, s.30B(1)): the licensee told within 24 hours, the Department advised within 24
                     hours (family homes: the agency, within 24 hours of learning of it), the summary report in each child's
                     file within 7 days.
                   - Suspected abuse by staff or a care provider: the abuse protocol instead of the serious-incident steps -
                     report to child protection (the Department of Community Services or Mi'kmaw Family and Children's
                     Services). */
                'incident' => ['serious_label' => 'Serious incident', 'report_to' => 'the Department of Education and Early Childhood Development (your regional Early Childhood Development office)',
                    'deadline' => 'Department and licensee within 24 hours; summary report in the child\'s file within 7 days',
                    'jurisdiction_engine' => 'ns',
                    'department_hours' => 24, 'licensee_hours' => 24, 'summary_days' => 7,
                    'categories' => [
                        'notable' => 'Notable situation (accident, minor injury, communicable disease)',
                        'serious' => 'Serious incident (must be reported to the Department)',
                        'abuse' => 'Suspected abuse or neglect by staff or a care provider (abuse protocol)',
                    ],
                    'serious_types' => [
                        'child_death' => 'Death of a child while attending',
                        'emergency_medical' => 'Injury needing emergency medical attention (911, ambulance, emergency room)',
                        'fire_disaster' => 'Fire or other disaster on the premises',
                        'environment_risk' => 'A risk in the physical environment or an operational or safety practice',
                        'unaccounted' => 'A child not accounted for',
                    ],
                    'referral_agencies' => [
                        'dcs' => 'Child protection - Department of Community Services',
                        'mfcs' => 'Mi\'kmaw Family and Children\'s Services',
                    ],
                    'communicable_disease_to' => 'Public Health (notifiable diseases and conditions list)',
                    'confirm' => 'The abuse protocol PDF could not be opened during research: whether the Department must also be told, and when, is recorded but not timed.'],
                // Months. s.31(4): child files 2 years after withdrawal; Section G 5.1(d): infant and toddler daily records 6 months.
                'retention_floor_months' => ['attendance' => 24, 'incidents' => 24, 'child_file_after_withdrawal' => 24, 'daily_records' => 6],
                /* LICENSING NOTICES TO PARENTS (s.46): written notice "as soon as is practicable" of an impending suspension,
                   cancellation or non-renewal, a sale or closure, written information from the Minister, new terms or conditions,
                   or a police or child-welfare direction - by ordinary mail or posted where parents can see it, with a COPY TO
                   THE MINISTER (s.46(3)). No day counts: Alberta's 2- and 3-day deadlines stay Alberta's. */
                'licensing_notices' => ['educators_days' => null, 'parents_days' => null, 'copy_to_minister' => true,
                    'rule' => 'Tell parents in writing as soon as practicable - by mail or posted where they can see it - and send a copy to the Minister (Regulations s.46)',
                    'kinds' => [
                        'suspension' => 'Impending suspension, cancellation or non-renewal of the licence',
                        'sale_closure' => 'Sale or closure',
                        'minister_info' => 'Written information from the Minister',
                        'conditions' => 'New terms or conditions on the licence',
                        'direction' => 'A direction from the police or child welfare',
                        'inspection_report' => 'Inspection report',
                        'other' => 'Other',
                    ]],
                // Ontario's CWELCC screens (percentage reduction, base fee, WEG/WCF) do not describe Nova Scotia's funding.
                'hidden_features' => ['cwelcc'],
                'privacy_note' => 'Nova Scotia: personal information in child files is confidential (Regulations s.31(3)).',
                'terms' => ['registry' => 'ECE classification number', 'registry_needs_level' => true, 'subsidy' => 'Child Care Subsidy', 'quality_rating' => null],
            ],

            'US-TX' => [
                'label' => 'Texas', 'country' => 'US', 'currency' => 'USD', 'timezone' => 'America/Chicago',
                'authority' => 'Health and Human Services Commission — 26 TAC 746/747',
                'license_types' => ['tx_center' => 'Licensed child care center', 'tx_home' => 'Licensed / registered child care home'],
                'ratios' => ['centre' => [
                    ['band' => 'infant', 'label' => 'Infant', 'ratio' => 4, 'group' => null],
                    ['band' => 'preschool_4', 'label' => '4 years', 'ratio' => 18, 'group' => null],
                ], 'mixed_age' => null, 'nap_relief' => null, 'home' => null],
                'drills' => [
                    ['type' => 'fire', 'every' => 'month', 'label' => 'Fire drill — monthly'],
                    ['type' => 'weather', 'every' => 'quarter', 'label' => 'Severe weather drill — 4 a year'],
                    ['type' => 'lockdown', 'every' => 'quarter', 'label' => 'Lockdown drill — 4 a year'],
                ],
                'background_checks' => [
                    ['code' => 'fingerprint', 'label' => 'FBI fingerprints + Rap Back', 'renew_years' => 5],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'certifications' => null,
                'pd_hours' => null,
                'immunization_schedule' => 'acip',
                'incident' => ['serious_label' => 'Serious incident', 'report_to' => 'HHSC', 'deadline' => null],
                'retention_floor_months' => ['cacfp' => self::US_CACFP_RETENTION_MONTHS],
                'terms' => ['registry' => null, 'subsidy' => 'TWC child care services (TX3C)', 'quality_rating' => 'Texas Rising Star'],
            ],

            'US-NY' => [
                'label' => 'New York', 'country' => 'US', 'currency' => 'USD', 'timezone' => 'America/New_York',
                'authority' => 'Office of Children and Family Services — 18 NYCRR 416–418',
                'license_types' => ['ny_center' => 'Day care center', 'ny_group_family' => 'Group family day care', 'ny_family' => 'Family day care'],
                'ratios' => ['centre' => [
                    ['band' => 'infant', 'label' => 'Infant', 'ratio' => 4, 'group' => null],
                    ['band' => 'preschool_4', 'label' => '4 years', 'ratio' => 8, 'group' => null],
                ], 'mixed_age' => null, 'nap_relief' => null, 'home' => null],
                'drills' => [
                    ['type' => 'fire', 'every' => 'month', 'label' => 'Evacuation drill — monthly'],
                    ['type' => 'shelter', 'every' => 'half_year', 'label' => 'Shelter-in-place drill — twice a year'],
                ],
                'background_checks' => [
                    ['code' => 'fingerprint', 'label' => 'Criminal history (fingerprints)', 'renew_years' => 5],
                    ['code' => 'scr', 'label' => 'Statewide Central Register check', 'renew_years' => 5],
                    ['code' => 'reference', 'label' => 'Reference check', 'renew_years' => null],
                    ['code' => 'other', 'label' => 'Other', 'renew_years' => null],
                ],
                'certifications' => null,
                'pd_hours' => null,
                'immunization_schedule' => 'acip',
                'incident' => ['serious_label' => 'Serious incident', 'report_to' => 'OCFS', 'deadline' => null],
                'retention_floor_months' => ['cacfp' => self::US_CACFP_RETENTION_MONTHS],
                'terms' => ['registry' => null, 'subsidy' => 'Child Care Assistance (CCTA)', 'quality_rating' => 'QUALITYstarsNY'],
            ],
        ];
    }

    public static function exists(?string $code): bool
    {
        return $code !== null && isset(self::all()[$code]);
    }

    public static function profile(?string $code): array
    {
        $all = self::all();
        $code = ($code && isset($all[$code])) ? $code : self::DEFAULT;

        return ['code' => $code] + $all[$code];
    }

    /** The agency's jurisdiction code; CA-ON when unset (every agency before 2026-10-09 was Ontario). */
    public static function codeFor(?int $agencyId): string
    {
        if (! $agencyId) return self::DEFAULT;
        static $cache = [];
        if (! isset($cache[$agencyId])) {
            $c = null;
            try { $c = DB::table('agencies')->where('id', $agencyId)->value('jurisdiction'); } catch (\Throwable $e) {}
            $cache[$agencyId] = self::exists($c) ? $c : self::DEFAULT;
        }

        return $cache[$agencyId];
    }

    public static function forAgency(?int $agencyId): array
    {
        return self::profile(self::codeFor($agencyId));
    }

    /** The list for pickers: code, label, country. */
    public static function options(): array
    {
        $out = [];
        foreach (self::all() as $code => $p) $out[] = ['code' => $code, 'label' => $p['label'], 'country' => $p['country']];

        return $out;
    }

    /** Certification codes offered in this jurisdiction (null catalogue → the Ontario set, the product's original list). */
    public static function certificationCodes(?int $agencyId): array
    {
        $p = self::forAgency($agencyId);
        $list = $p['certifications'] ?? null ?: self::profile('CA-ON')['certifications'];

        return array_column($list, 'code');
    }

    /** Background-check codes offered (null catalogue → Ontario's). */
    public static function backgroundCheckCodes(?int $agencyId): array
    {
        $p = self::forAgency($agencyId);
        $list = $p['background_checks'] ?? null ?: self::profile('CA-ON')['background_checks'];

        return array_column($list, 'code');
    }

    /** Every code any jurisdiction uses — what the API accepts, so a record made under one profile stays valid. */
    public static function allBackgroundCheckCodes(): array
    {
        $c = [];
        foreach (self::all() as $p) foreach ((array) ($p['background_checks'] ?? []) as $b) $c[$b['code']] = true;

        return array_keys($c);
    }

    public static function allCertificationCodes(): array
    {
        $c = [];
        foreach (self::all() as $p) foreach ((array) ($p['certifications'] ?? []) as $b) $c[$b['code']] = true;

        return array_keys($c);
    }

    /**
     * THE NAME PEOPLE READ for a background-check or certificate code (2026-11-27, the Renewals calendar showed
     * "vulnerable_sector (background_check)"). The agency's own jurisdiction first, then any jurisdiction that uses
     * the code, then the code made readable. $kind = 'background_checks' | 'certifications'.
     */
    public static function label(?int $agencyId, string $kind, ?string $code): string
    {
        $code = trim((string) $code);
        if ($code === '') {
            return '';
        }
        foreach (array_merge([self::forAgency($agencyId)], array_values(self::all())) as $p) {
            foreach ((array) ($p[$kind] ?? []) as $row) {
                if (strcasecmp((string) ($row['code'] ?? ''), $code) === 0 && ! empty($row['label'])) {
                    return (string) $row['label'];
                }
            }
        }
        $known = ['vulnerable_sector' => 'Vulnerable sector check', 'Vulnerable_Sector_Check' => 'Vulnerable sector check',
            'VSC' => 'Vulnerable sector check', 'CPR' => 'CPR', 'RECE' => 'RECE', 'WHMIS' => 'WHMIS'];
        if (isset($known[$code])) {
            return $known[$code];
        }
        $s = str_replace('_', ' ', $code);

        return ctype_upper(str_replace(' ', '', $s)) ? $s : ucfirst(strtolower($s));
    }

    /** The minimum months a retention setting may be set to, or null when the jurisdiction sets none known. */
    public static function retentionFloor(?int $agencyId, string $key): ?int
    {
        $f = self::forAgency($agencyId)['retention_floor_months'] ?? null;

        return is_array($f) && isset($f[$key]) ? (int) $f[$key] : null;
    }

    /**
     * A product feature this jurisdiction switches off (profile 'hidden_features'), e.g. 'cwelcc' for Nova Scotia: Ontario's
     * CWELCC screens describe Ontario's funding, not theirs (2026-12-05). Reader and guard both ask this.
     */
    public static function hides(?int $agencyId, string $feature): bool
    {
        return in_array($feature, (array) (self::forAgency($agencyId)['hidden_features'] ?? []), true);
    }
}
