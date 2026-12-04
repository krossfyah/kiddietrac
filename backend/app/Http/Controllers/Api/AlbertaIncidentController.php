<?php

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ResolvesCentreContext;
use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Support\AgencyTime;
use App\Support\AlbertaIncidents;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ALBERTA REPORTABLE INCIDENTS (2026-12-04) — the Child Care Connect steps on an incident, for directors and admins of
 * an Alberta agency (App\Support\AlbertaIncidents holds the rules). Every route refuses unless the incident belongs to
 * the ACTIVE agency, that agency is Alberta, and the caller may see the child (the same rule as the incident itself).
 *
 *   GET  /director/incidents/{id}/alberta              the type, each step, due / done, the contact
 *   POST /director/incidents/{id}/alberta              { step, ... } record a step (or undo one)
 *   GET  /director/incidents/{id}/alberta-report.pdf   our own printable record (NOT the government form)
 *   GET  /director/incidents/{id}/alberta-notice.pdf   the on-site notice to post for families (no child's name)
 */
class AlbertaIncidentController extends Controller
{
    use ResolvesCentreContext;

    private const STEPS = ['type', 'initial', 'written', 'investigation_requested', 'investigation_inspected', 'investigation_final', 'onsite_notice', 'undo'];
    private const COLUMN = ['initial' => 'reported_to_ministry_at', 'written' => 'ministry_written_at', 'onsite_notice' => 'onsite_notice_at',
        'investigation_requested' => 'investigation_requested_at', 'investigation_inspected' => 'investigation_inspected_at',
        'investigation_final' => 'investigation_final_at'];
    private const WORDS = ['initial' => 'Reported to Child Care Connect', 'written' => 'Written incident report sent to Child Care Connect',
        'investigation_requested' => 'Ministry asked the agency to investigate', 'investigation_inspected' => 'Home inspected for the investigation',
        'investigation_final' => 'Final investigation report sent', 'onsite_notice' => 'On-site notice to families posted'];

    /** The incident, if the caller may act on it as Alberta; aborts otherwise (404 for another agency's id). */
    private function load(Request $request, int $id): array
    {
        $incident = Incident::findOrFail($id);
        $agencyId = (int) $this->resolveAgencyId($request);
        $incAgency = AlbertaIncidents::agencyOf($incident);
        abort_unless($agencyId && $incAgency === $agencyId, 404);
        $user = $request->user();
        $allowed = $this->canAccessChildId($user, (int) $incident->child_id)
            || in_array((int) $incident->child_id, $this->visibleChildIds($request), true);
        abort_unless($allowed, 403);
        abort_unless(AlbertaIncidents::applies($agencyId), 422, 'Child Care Connect reporting is for Alberta agencies.');

        return [$incident, $agencyId];
    }

    public function show(Request $request, int $id): JsonResponse
    {
        [$incident, $agencyId] = $this->load($request, $id);

        return response()->json(['data' => AlbertaIncidents::summary($incident, $agencyId)]);
    }

    public function record(Request $request, int $id): JsonResponse
    {
        [$incident, $agencyId] = $this->load($request, $id);
        $data = $request->validate([
            'step' => ['required', 'in:' . implode(',', self::STEPS)],
            'type' => ['nullable', 'string', 'max:40'],
            'at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'method' => ['nullable', 'in:phone,email,online,other'],
            'reference' => ['nullable', 'string', 'max:120'],
            'undo' => ['nullable', 'in:' . implode(',', array_keys(self::COLUMN))],
            'reason' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:posted,not_needed'],
        ]);
        $tz = AgencyTime::tz($agencyId) ?: 'America/Edmonton';
        $step = $data['step'];
        $note = null;
        $set = [];

        if ($step === 'type') {
            $type = $data['type'] ?? null;
            $types = AlbertaIncidents::types();
            if ($type !== null && $type !== '' && ! isset($types[$type])) {
                return response()->json(['message' => 'Pick one of the Alberta reportable incident types.'], 422);
            }
            $set['ab_reportable_type'] = $type ?: null;
            if ($type) $set['is_serious_occurrence'] = true;
            $note = $type ? 'Marked as an Alberta reportable incident: ' . $types[$type] : 'No longer marked as an Alberta reportable incident';
        } elseif ($step === 'undo') {
            $col = self::COLUMN[$data['undo'] ?? ''] ?? null;
            if (! $col) return response()->json(['message' => 'Say which step to undo.'], 422);
            if (empty(trim((string) ($data['reason'] ?? '')))) return response()->json(['message' => 'Say why it is being undone.'], 422);
            $set[$col] = null;
            if ($data['undo'] === 'initial') { $set['ministry_report_method'] = null; $set['ministry_reference'] = null; $set['ministry_reported_by_id'] = null; }
            if ($data['undo'] === 'onsite_notice') { $set['onsite_notice_status'] = null; }
            $note = 'Undone: ' . self::WORDS[$data['undo']] . ' — ' . trim((string) $data['reason']);
        } else {
            if (! $incident->ab_reportable_type) {
                return response()->json(['message' => 'Mark which reportable incident this is first.'], 422);
            }
            if ($step === 'investigation_inspected' || $step === 'investigation_final') {
                if (! $incident->investigation_requested_at) return response()->json(['message' => 'Record that the ministry asked for an investigation first.'], 422);
            }
            if ($step === 'onsite_notice' && ! in_array($incident->ab_reportable_type, (array) (AlbertaIncidents::config()['onsite_notice']['types'] ?? []), true)) {
                return response()->json(['message' => 'The on-site notice is only for high-risk incidents.'], 422);
            }
            $at = ! empty($data['at']) ? Carbon::createFromFormat('Y-m-d\TH:i', $data['at'], $tz) : Carbon::now($tz);
            if ($at->gt(Carbon::now($tz)->addMinutes(5))) return response()->json(['message' => 'That time is in the future.'], 422);
            $occurred = AlbertaIncidents::occurredAt($incident, $tz);
            if ($at->lt($occurred->copy()->subDay())) return response()->json(['message' => 'That is before the incident happened.'], 422);
            $set[self::COLUMN[$step]] = $at->copy()->utc();
            $note = self::WORDS[$step] . ' — ' . $at->format('j M Y, g:i A');
            if ($step === 'onsite_notice') {
                $set['onsite_notice_status'] = ($data['status'] ?? 'posted') === 'not_needed' ? 'not_needed' : 'posted';
                if ($set['onsite_notice_status'] === 'not_needed') {
                    if (empty(trim((string) ($data['reason'] ?? '')))) return response()->json(['message' => 'Say why the notice is not needed (for example, what licensing told you).'], 422);
                    $note = 'On-site notice not needed — ' . trim((string) $data['reason']) . ' (' . $at->format('j M Y, g:i A') . ')';
                }
            }
            if ($step === 'initial') {
                if (empty($data['method'])) return response()->json(['message' => 'Say how it was reported (phone, email…).'], 422);
                $set['ministry_report_method'] = $data['method'];
                $set['ministry_reference'] = trim((string) ($data['reference'] ?? '')) ?: null;
                $set['ministry_reported_by_id'] = $request->user()->id;
                $note .= ' by ' . $data['method'] . ($set['ministry_reference'] ? ' (reference ' . $set['ministry_reference'] . ')' : '');
            }
        }

        $set['updated_at'] = now();
        DB::table('incidents')->where('id', $incident->id)->update($set);
        $who = trim(($request->user()->first_name ?? '') . ' ' . ($request->user()->last_name ?? ''));
        DB::table('incident_notes')->insert(['incident_id' => $incident->id, 'user_id' => $request->user()->id, 'author_name' => $who ?: 'Staff',
            'note' => $note, 'kind' => 'note', 'ip_address' => substr((string) $request->ip(), 0, 64), 'created_at' => now(), 'updated_at' => now()]);
        // A step done = its reminders are settled; a step undone = it may remind again.
        if ($step === 'undo') DB::table('incident_deadline_alerts')->where('incident_id', $incident->id)->where('step', $data['undo'])->delete();

        return response()->json(['data' => AlbertaIncidents::summary(Incident::find($incident->id), $agencyId), 'message' => 'Saved.']);
    }

    /**
     * The on-site notice to post where families can see it (Alberta high-risk incidents, since June 1, 2026). It names the
     * program, the date and the kind of incident, and that it was reported — never the child, the staff or any detail
     * that could identify someone. Our own wording, labelled; not a government form.
     */
    public function noticePdf(Request $request, int $id)
    {
        [$incident, $agencyId] = $this->load($request, $id);
        $sum = AlbertaIncidents::summary($incident, $agencyId);
        abort_unless($sum && ! empty($sum['onsite_notice']), 422, 'The on-site notice is only for high-risk incidents.');
        $tz = AgencyTime::tz($agencyId) ?: 'America/Edmonton';
        $centreId = AlbertaIncidents::centreOf($incident);
        $centre = $centreId ? DB::table('centres')->where('id', $centreId)->first() : null;
        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $occurred = AlbertaIncidents::occurredAt($incident, $tz);
        $reported = $incident->reported_to_ministry_at ? Carbon::parse($incident->reported_to_ministry_at)->setTimezone($tz) : null;
        $logo = $agency->brand_logo_url ?? ($agency->logo_url ?? null);
        if ($logo && ! preg_match('~^https?://~i', (string) $logo)) $logo = 'https://app.kiddietrac.com/' . ltrim((string) $logo, '/');

        $html = view('pdf.ab-incident-notice', compact('sum', 'centre', 'agency', 'occurred', 'reported', 'logo', 'tz'))->render();
        $dompdf = new \App\Support\KtDompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();

        return response($dompdf->output(), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Notice-to-families-' . $occurred->format('Y-m-d') . '.pdf"']);
    }

    /** Our own printable record of an Alberta reportable incident. Labelled as such — it is not the ministry's form. */
    public function reportPdf(Request $request, int $id)
    {
        [$incident, $agencyId] = $this->load($request, $id);
        $sum = AlbertaIncidents::summary($incident, $agencyId);
        $child = DB::table('children')->where('id', $incident->child_id)->first();
        $centreId = AlbertaIncidents::centreOf($incident);
        $centre = $centreId ? DB::table('centres')->where('id', $centreId)->first() : null;
        $agency = DB::table('agencies')->where('id', $agencyId)->first();
        $recorder = DB::table('users')->where('id', $incident->recorded_by_id)->first(['id', 'first_name', 'last_name']);
        $reporter = $incident->ministry_reported_by_id ? DB::table('users')->where('id', $incident->ministry_reported_by_id)->first(['first_name', 'last_name']) : null;
        $contacts = DB::table('incident_notes')->where('incident_id', $incident->id)->where('kind', 'interaction')->orderBy('created_at')->get();
        $logo = $agency->brand_logo_url ?? ($agency->logo_url ?? null);
        if ($logo && ! preg_match('~^https?://~i', (string) $logo)) $logo = 'https://app.kiddietrac.com/' . ltrim((string) $logo, '/');

        $html = view('pdf.ab-incident-record', compact('incident', 'sum', 'child', 'centre', 'agency', 'recorder', 'reporter', 'contacts', 'logo'))->render();
        $dompdf = new \App\Support\KtDompdf(['isRemoteEnabled' => true]);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('letter', 'portrait');
        $dompdf->render();
        $ref = \App\Support\RefCode::ensureChild((int) $incident->child_id) ?: 'child';

        return response($dompdf->output(), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Alberta-incident-record-' . preg_replace('/[^A-Za-z0-9-]+/', '-', $ref) . '.pdf"']);
    }
}
