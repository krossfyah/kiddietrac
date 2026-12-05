<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Support\AgencyTime;
use App\Support\AlbertaIncidents;
use App\Support\NovaScotiaIncidents;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA INCIDENT STEPS (2026-12-05) - the notable situation / serious incident / suspected abuse steps on an
 * incident, for a Nova Scotia agency (App\Support\NovaScotiaIncidents holds the rules). Every route refuses unless the
 * incident belongs to the ACTIVE agency, that agency is Nova Scotia, and the caller may see the child (the incident's
 * own rule). Directors and admins record steps; anyone on staff who may see the child signs as themselves.
 *
 *   GET  /director/incidents/{id}/ns              the category, each step, due / done
 *   POST /director/incidents/{id}/ns              { step, ... } record a step (or undo one)
 *   GET  /director/incidents/{id}/ns-summary.pdf  this child's summary report, other children's names kept out
 *   POST /director/incidents/{id}/ns-sign         { signature } a staff member involved signs (also /provider/...)
 */
class NovaScotiaIncidentController extends Controller
{
    use ResolvesCentreContext;

    private const STEPS = ['category', 'parents', 'licensee', 'department', 'aware', 'referral', 'protocol_department', 'staff_signed',
        'parent_declined', 'summary_filed', 'undo'];
    private const COLUMN = ['parents' => 'parents_notified_at', 'licensee' => 'licensee_notified_at', 'department' => 'department_advised_at',
        'aware' => 'agency_aware_at', 'referral' => 'referral_at', 'protocol_department' => 'protocol_department_at', 'staff_signed' => 'staff_signed_at',
        'parent_declined' => 'parent_declined_at', 'summary_filed' => 'summary_filed_at'];
    private const WORDS = ['parents' => 'Parents told', 'licensee' => 'Licensee told', 'department' => 'Department advised',
        'aware' => 'Agency learned of it', 'referral' => 'Reported to child protection', 'protocol_department' => 'Department told under the abuse protocol',
        'staff_signed' => 'All staff involved have signed', 'parent_declined' => 'Parent would not sign', 'summary_filed' => 'Summary report placed in the child\'s file'];

    /** The incident, if the caller may act on it as Nova Scotia; aborts otherwise (404 for another agency's id). */
    private function load(Request $request, int $id): array
    {
        $incident = Incident::findOrFail($id);
        $agencyId = (int) $this->resolveAgencyId($request);
        abort_unless($agencyId && AlbertaIncidents::agencyOf($incident) === $agencyId, 404);
        $allowed = $this->canAccessChildId($request->user(), (int) $incident->child_id)
            || in_array((int) $incident->child_id, $this->visibleChildIds($request), true);
        abort_unless($allowed, 403);
        abort_unless(NovaScotiaIncidents::applies($agencyId), 404, 'These incident steps are for Nova Scotia agencies.');

        return [$incident, $agencyId];
    }

    public function show(Request $request, int $id): JsonResponse
    {
        [$incident, $agencyId] = $this->load($request, $id);

        return response()->json(['data' => NovaScotiaIncidents::summary($incident, $agencyId)]);
    }

    public function record(Request $request, int $id): JsonResponse
    {
        [$incident, $agencyId] = $this->load($request, $id);
        $cfg = NovaScotiaIncidents::config();
        $data = $request->validate([
            'step' => ['required', 'in:' . implode(',', self::STEPS)],
            'category' => ['nullable', 'in:' . implode(',', NovaScotiaIncidents::CATEGORIES)],
            'serious_type' => ['nullable', 'string', 'max:40'],
            'at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'method' => ['nullable', 'in:phone,email,online,in_person,other'],
            'agency' => ['nullable', 'string', 'max:20'],
            'reference' => ['nullable', 'string', 'max:120'],
            'undo' => ['nullable', 'in:' . implode(',', array_keys(self::COLUMN))],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $tz = AgencyTime::tz($agencyId) ?: 'America/Halifax';
        $step = $data['step'];
        $rec = NovaScotiaIncidents::record((int) $incident->id);
        $set = [];
        $note = null;

        if ($step === 'category') {
            $cat = $data['category'] ?? null;
            if (! $cat) return response()->json(['message' => 'Choose what kind of incident this is.'], 422);
            $types = (array) ($cfg['serious_types'] ?? []);
            $type = $data['serious_type'] ?? null;
            if ($cat === 'serious' && (! $type || ! isset($types[$type]))) return response()->json(['message' => 'Choose which kind of serious incident.'], 422);
            $set['category'] = $cat;
            $set['serious_type'] = $cat === 'serious' ? $type : null;
            $labels = (array) ($cfg['categories'] ?? []);
            $note = 'Nova Scotia: ' . ($labels[$cat] ?? $cat) . ($cat === 'serious' ? ' - ' . $types[$type] : '');
            // A serious incident or suspected abuse is a serious occurrence for every list and push that reads the flag.
            if ($cat !== 'notable' && ! $incident->is_serious_occurrence) DB::table('incidents')->where('id', $incident->id)->update(['is_serious_occurrence' => 1, 'updated_at' => now()]);
        } elseif ($step === 'undo') {
            $col = self::COLUMN[$data['undo'] ?? ''] ?? null;
            if (! $col) return response()->json(['message' => 'Say which step to undo.'], 422);
            if (empty(trim((string) ($data['reason'] ?? '')))) return response()->json(['message' => 'Say why it is being undone.'], 422);
            $set[$col] = null;
            if ($data['undo'] === 'department') { $set['department_method'] = null; $set['department_reference'] = null; $set['department_by_id'] = null; }
            if ($data['undo'] === 'referral') { $set['referral_agency'] = null; $set['referral_reference'] = null; $set['referral_by_id'] = null; }
            if ($data['undo'] === 'parent_declined') $set['parent_declined_reason'] = null;
            $note = 'Undone: ' . self::WORDS[$data['undo']] . ' - ' . trim((string) $data['reason']);
        } else {
            $cat = NovaScotiaIncidents::category($incident, $rec);
            $allowed = ['parents', 'summary_filed', 'staff_signed', 'parent_declined'];
            if ($cat === 'serious') $allowed = array_merge($allowed, ['licensee', 'department', 'aware']);
            if ($cat === 'abuse') $allowed = ['parents', 'referral', 'protocol_department'];
            if (! in_array($step, $allowed, true)) return response()->json(['message' => 'That step is not part of this kind of incident.'], 422);
            if ($step === 'aware' && ! NovaScotiaIncidents::isFamilyHome($incident)) return response()->json(['message' => 'That step is for family child-care homes.'], 422);
            $at = ! empty($data['at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['at'], $tz) : Carbon::now($tz);
            if ($at->gt(Carbon::now($tz)->addMinutes(5))) return response()->json(['message' => 'That time is in the future.'], 422);
            $occurred = AlbertaIncidents::occurredAt($incident, $tz);
            if ($at->lt($occurred->copy()->subDay())) return response()->json(['message' => 'That is before the incident happened.'], 422);
            $set[self::COLUMN[$step]] = $at->copy()->utc();
            $note = self::WORDS[$step] . ' - ' . $at->format('j M Y, g:i A');
            if ($step === 'department') {
                if (empty($data['method'])) return response()->json(['message' => 'Say how the Department was advised (phone, email…).'], 422);
                $set['department_method'] = $data['method'];
                $set['department_reference'] = trim((string) ($data['reference'] ?? '')) ?: null;
                $set['department_by_id'] = $request->user()->id;
                $note .= ' by ' . $data['method'] . ($set['department_reference'] ? ' (' . $set['department_reference'] . ')' : '');
            }
            if ($step === 'referral') {
                $ag = (array) ($cfg['referral_agencies'] ?? []);
                if (empty($data['agency']) || ! isset($ag[$data['agency']])) return response()->json(['message' => 'Say which child protection agency it was reported to.'], 422);
                $set['referral_agency'] = $data['agency'];
                $set['referral_reference'] = trim((string) ($data['reference'] ?? '')) ?: null;
                $set['referral_by_id'] = $request->user()->id;
                $note .= ' - ' . $ag[$data['agency']] . ($set['referral_reference'] ? ' (' . $set['referral_reference'] . ')' : '');
            }
            if ($step === 'parent_declined') {
                $why = trim((string) ($data['reason'] ?? ''));
                if ($why === '') return response()->json(['message' => 'Say what happened (for example, the parent saw the report but would not sign).'], 422);
                $set['parent_declined_reason'] = mb_substr($why, 0, 500);
                $note .= ': ' . $why;
            }
        }

        $set['updated_at'] = now();
        if ($rec) {
            DB::table('incident_ns')->where('id', $rec->id)->update($set);
        } else {
            $set += ['incident_id' => $incident->id, 'agency_id' => $agencyId, 'created_at' => now()];
            if (! isset($set['category'])) $set['category'] = NovaScotiaIncidents::category($incident, null);
            DB::table('incident_ns')->insert($set);
        }
        $this->note($request, (int) $incident->id, $note);
        if ($step === 'undo') DB::table('incident_deadline_alerts')->where('incident_id', $incident->id)->where('step', 'ns_' . $data['undo'])->delete();

        return response()->json(['data' => NovaScotiaIncidents::summary(Incident::find($incident->id), $agencyId), 'message' => 'Saved.']);
    }

    /** A staff member involved signs the summary report, as themselves (once each). Educators reach this through /provider. */
    public function sign(Request $request, int $id): JsonResponse
    {
        [$incident, $agencyId] = $this->load($request, $id);
        $user = $request->user();
        abort_unless($this->isStaffUser($user), 403, 'Staff involved sign here.');
        $data = $request->validate(['signature' => ['required', 'string', 'max:400000'], 'signature_name' => ['nullable', 'string', 'max:160']],
            ['signature.required' => 'Please sign first.']);
        if (! preg_match('~^data:image/(png|jpeg);base64,[A-Za-z0-9+/=\s]+$~', $data['signature'])) {
            return response()->json(['message' => 'That signature could not be read. Please sign again.'], 422);
        }
        if (DB::table('incident_staff_signatures')->where('incident_id', $incident->id)->where('user_id', $user->id)->exists()
            || ((int) $incident->recorded_by_id === (int) $user->id && $incident->recorder_signed_at)) {
            return response()->json(['message' => 'You have already signed this report.'], 422);
        }
        $name = trim((string) ($data['signature_name'] ?? '')) ?: trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
        DB::table('incident_staff_signatures')->insert(['incident_id' => $incident->id, 'user_id' => $user->id, 'signed_name' => mb_substr($name ?: 'Staff', 0, 160),
            'signature_data' => $data['signature'], 'signed_at' => now(), 'ip_address' => substr((string) $request->ip(), 0, 64),
            'signer_location' => \App\Support\SignatureStamp::capture($request)['location'], 'created_at' => now()]);
        $this->note($request, (int) $incident->id, 'Signed the summary report as a staff member involved');

        return response()->json(['data' => NovaScotiaIncidents::summary(Incident::find($incident->id), $agencyId), 'message' => 'Signed.']);
    }

    /**
     * This child's summary report (Reg. s.30A(2)(b)): what happened and what was done, each staff signature, the
     * parent's signature or a note that they declined. Other children's names are replaced with "another child".
     * KiddieTrac's own printout, labelled - not a government form.
     */
    public function summaryPdf(Request $request, int $id)
    {
        [$incident, $agencyId] = $this->load($request, $id);
        $sum = NovaScotiaIncidents::summary($incident, $agencyId);
        $tz = $sum['tz'];
        $child = DB::table('children')->where('id', $incident->child_id)->first(['id', 'first_name', 'last_name', 'preferred_name', 'date_of_birth']);
        $centreId = AlbertaIncidents::centreOf($incident);
        $centre = $centreId ? DB::table('centres')->where('id', $centreId)->first(['id', 'name', 'address_line1', 'city', 'phone', 'license_number']) : null;
        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $m = fn ($t) => NovaScotiaIncidents::mask($t, $incident);
        $text = ['location' => $m($incident->location), 'description' => $m($incident->description), 'action_taken' => $m($incident->action_taken),
            'follow_up' => $m($incident->follow_up_required)];
        $staff = [];
        if ($incident->recorder_signature_data) $staff[] = ['name' => $incident->recorder_signed_name, 'image' => $incident->recorder_signature_data,
            'at' => $incident->recorder_signed_at ? Carbon::parse($incident->recorder_signed_at)->setTimezone($tz) : null, 'role' => 'Filed the report'];
        foreach (DB::table('incident_staff_signatures')->where('incident_id', $incident->id)->orderBy('signed_at')->get() as $s) {
            $staff[] = ['name' => $s->signed_name, 'image' => $s->signature_data, 'at' => Carbon::parse($s->signed_at)->setTimezone($tz), 'role' => 'Staff involved'];
        }
        $parent = DB::table('incident_acknowledgments as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')->where('a.incident_id', $incident->id)
            ->whereNotNull('a.signature_data')->orderBy('a.signed_at')->first(['a.signature_data', 'a.signed_at', 'u.first_name', 'u.last_name']);
        $rec = NovaScotiaIncidents::record((int) $incident->id);
        $occurred = AlbertaIncidents::occurredAt($incident, $tz);
        $logo = $agency->brand_logo_url ?? ($agency->logo_url ?? null);
        if ($logo && ! preg_match('~^https?://~i', (string) $logo)) $logo = 'https://app.kiddietrac.com/' . ltrim((string) $logo, '/');

        $html = view('pdf.ns-incident-summary', compact('incident', 'sum', 'child', 'centre', 'agency', 'text', 'staff', 'parent', 'rec', 'occurred', 'logo', 'tz'))->render();
        $dompdf = new \App\Support\KtDompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();
        $ref = \App\Support\RefCode::ensureChild((int) $incident->child_id) ?: 'child';

        return response($dompdf->output(), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Summary-report-' . preg_replace('/[^A-Za-z0-9-]+/', '-', $ref) . '-' . $occurred->format('Y-m-d') . '.pdf"']);
    }

    private function note(Request $request, int $incidentId, ?string $note): void
    {
        if (! $note) return;
        $who = trim(($request->user()->first_name ?? '') . ' ' . ($request->user()->last_name ?? ''));
        DB::table('incident_notes')->insert(['incident_id' => $incidentId, 'user_id' => $request->user()->id, 'author_name' => $who ?: 'Staff',
            'note' => $note, 'kind' => 'note', 'ip_address' => substr((string) $request->ip(), 0, 64), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function isStaffUser($user): bool
    {
        return DB::table('role_assignments')->where('user_id', $user->id)->where('active', true)
            ->whereIn('role', ['educator', 'centre_director', 'agency_admin', 'platform_admin', 'home_visitor'])->exists();
    }
}
