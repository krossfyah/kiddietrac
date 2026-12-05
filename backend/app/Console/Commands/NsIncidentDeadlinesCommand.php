<?php

namespace App\Console\Commands;

use App\Models\Incident;
use App\Support\AlbertaIncidents;
use App\Support\NovaScotiaIncidents;
use App\Support\Notify;
use App\Support\TestAgency;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * kt:ns-incident-deadlines - the clock on Nova Scotia serious incidents and suspected abuse (2026-12-05). Nova Scotia
 * agencies only. For every open step (App\Support\NovaScotiaIncidents::summary) the location's directors and the agency's
 * admins get a bell (Notify::write pushes it): an "immediately" step once as soon as it is open (report to child
 * protection, tell the parents); a timed step (licensee 24 h, Department 24 h, summary report 7 days) once when 12 hours
 * or less are left and once more when overdue. Notable situations have no clock and ring nothing.
 * incident_deadline_alerts keeps each (incident, 'ns_'.step, stage) to one bell. Test agencies get nothing.
 * Runs in kt:minute. --dry lists what it would send and sends nothing.
 *
 * FAMILY HOME MONITORING (Phase 3, 2026-12-05; App\Support\NsFamilyHome): a consultant visit (every 30 days) or the yearly
 * assessment due within the profile's due_soon_days, and again when overdue; substitute care over 20 days this year; a child
 * over 65 hours this week; no play group yet this month near its end. The home's consultants, its directors and the agency
 * admins get one bell per (home, item, due date, stage) - ab_monitoring_alerts (form keys ns_*). After 8 a.m. local.
 */
class NsIncidentDeadlinesCommand extends Command
{
    protected $signature = 'kt:ns-incident-deadlines {--dry : list, send nothing} {--agency= : one agency only}';
    protected $description = 'Bells for Nova Scotia: serious incident and suspected abuse steps (Department, licensee, child protection, summary report)';

    public function handle(): int
    {
        $agencies = DB::table('agencies')->where('jurisdiction', 'CA-NS')->whereNull('deleted_at');
        if ($this->option('agency')) $agencies->where('id', (int) $this->option('agency'));
        $agencyIds = $agencies->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (! $agencyIds) return self::SUCCESS;   // silent: no Nova Scotia agency
        $dry = (bool) $this->option('dry');
        $sent = 0;

        foreach ($agencyIds as $agencyId) {
            if (! NovaScotiaIncidents::applies($agencyId)) continue;
            $quiet = TestAgency::blocks($agencyId, null);
            $centres = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->pluck('id')->map(fn ($v) => (int) $v)->all();
            foreach (NovaScotiaIncidents::openIncidentIds($centres) as $id) {
                $inc = Incident::find($id);
                if (! $inc) continue;
                $sum = NovaScotiaIncidents::summary($inc, $agencyId);
                if (! $sum || $sum['category'] === 'notable') continue;
                $centreId = AlbertaIncidents::centreOf($inc);
                $kid = DB::table('children')->where('id', $inc->child_id)->value('first_name') ?: 'a child';
                $what = $sum['category'] === 'abuse' ? 'Suspected abuse' : ($sum['serious_label'] ?: 'Serious incident');
                foreach ($sum['steps'] as $s) {
                    if ($s['state'] === 'done' || ! empty($s['optional'])) continue;
                    if (! empty($s['immediate'])) {
                        $stage = 'due_soon';
                    } elseif (! empty($s['due'])) {
                        $due = Carbon::parse($s['due']);
                        $stage = $s['state'] === 'overdue' ? 'overdue' : (now()->diffInHours($due, false) <= 12 ? 'due_soon' : null);
                    } else {
                        $stage = null;
                    }
                    if (! $stage) continue;
                    $key = 'ns_' . $s['key'];
                    if (DB::table('incident_deadline_alerts')->where(['incident_id' => $inc->id, 'step' => $key, 'stage' => $stage])->exists()) continue;
                    $when = ! empty($s['due']) ? Carbon::parse($s['due'])->setTimezone($sum['tz'])->format('D j M, g:i A') : null;
                    $title = ($stage === 'overdue' ? '⏰ Overdue: ' : '⏰ Due: ') . $s['label'];
                    $body = mb_substr($what . ' — ' . $kid . '. ' . ($when ? ($stage === 'overdue' ? 'Was due ' : 'Due by ') . $when . '.' : 'Do this now.'), 0, 200);
                    $to = AlbertaIncidents::recipients($agencyId, $centreId);
                    $this->line(($dry ? '[dry] ' : '') . ($quiet ? '[test agency: silent] ' : '') . "incident {$inc->id} {$key} {$stage} -> " . count($to) . ' people');
                    if ($dry || $quiet) continue;
                    DB::table('incident_deadline_alerts')->insertOrIgnore(['incident_id' => $inc->id, 'step' => $key, 'stage' => $stage, 'sent_at' => now()]);
                    $rows = [];
                    foreach ($to as $uid) {
                        $rows[] = ['agency_id' => $agencyId, 'user_id' => $uid, 'type' => 'incident', 'title' => mb_substr($title, 0, 190), 'body' => $body,
                            'data' => json_encode(['link' => '#incident-detail?id=' . $inc->id, 'incident_id' => $inc->id, 'agency_id' => $agencyId]), 'created_at' => now()];
                    }
                    if ($rows) { Notify::write($rows); $sent += count($rows); }
                }
            }
        }
        // FAMILY HOME MONITORING (Phase 3, 2026-12-05) - see the class note.
        foreach ($agencyIds as $agencyId) {
            if (! \App\Support\NsFamilyHome::applies($agencyId)) continue;
            $quiet = TestAgency::blocks($agencyId, null);
            $tz = \App\Support\AgencyTime::tz($agencyId) ?: 'America/Halifax';
            if (Carbon::now($tz)->hour < 8) continue;
            $cyc = \App\Support\NsFamilyHome::cycle($agencyId);
            $todo = [];
            foreach ($cyc['homes'] as $home) {
                foreach ($home['items'] as $it) {
                    if (! in_array($it['state'], ['due_soon', 'overdue'], true)) continue;
                    if (! empty($it['next_due'])) {
                        $due = $it['next_due'];
                        $body = ($it['state'] === 'overdue' ? 'Was due ' : 'Due by ') . Carbon::parse($due, $tz)->format('D j M') . '. Last one: '
                            . ($it['last'] ? Carbon::parse($it['last'], $tz)->format('j M Y') : 'none on file') . '. ' . $it['rule'];
                    } elseif ($it['key'] === 'ns_substitute_care' && $it['state'] === 'overdue') {
                        $due = Carbon::now($tz)->format('Y') . '-12-31';
                        $body = $it['days_year'] . ' days of substitute care this year - the limit is ' . $it['limit'] . '. ' . $it['rule'];
                    } elseif ($it['key'] === 'week_hours' && $it['state'] === 'overdue') {
                        $due = Carbon::now($tz)->startOfWeek(Carbon::MONDAY)->toDateString();
                        $body = implode(', ', array_map(fn ($k) => $k['name'] . ' ' . $k['hours'] . ' h', $it['over'])) . ' this week. ' . $it['rule'];
                    } else {
                        continue;
                    }
                    $todo[] = [$home['centre_id'], $home['name'], $it['key'], $it['label'], $it['state'], $due, $body];
                }
            }
            $pg = $cyc['play_group'] ?? null;
            if ($pg && $pg['state'] === 'due_soon' && ! empty($pg['next_due'])) {
                $todo[] = [0, 'the agency', 'ns_play_group', $pg['label'], 'due_soon', $pg['next_due'], 'No play group recorded yet this month. ' . $pg['rule']];
            }
            foreach ($todo as [$centreId, $name, $key, $label, $stage, $due, $body]) {
                $k = ['centre_id' => $centreId, 'form_type' => $key, 'due_on' => $due, 'stage' => $stage];
                if (DB::table('ab_monitoring_alerts')->where($k)->exists()) continue;
                $to = $centreId ? \App\Support\AlbertaFdhForms::recipients($agencyId, $centreId) : AlbertaIncidents::recipients($agencyId, null);
                $this->line(($dry ? '[dry] ' : '') . ($quiet ? '[test agency: silent] ' : '') . "monitoring {$centreId} {$key} {$stage} due {$due} -> " . count($to) . ' people');
                if ($dry || $quiet) continue;
                DB::table('ab_monitoring_alerts')->insertOrIgnore($k + ['agency_id' => $agencyId, 'sent_at' => now()]);
                $title = ($stage === 'overdue' ? '🏡 Overdue: ' : '🏡 Due soon: ') . $label . ' — ' . $name;
                $rows = [];
                foreach ($to as $uid) {
                    $rows[] = ['agency_id' => $agencyId, 'user_id' => $uid, 'type' => 'general', 'title' => mb_substr($title, 0, 190), 'body' => mb_substr($body, 0, 250),
                        'data' => json_encode(['link' => '#inspection-forms', 'centre_id' => $centreId ?: null, 'agency_id' => $agencyId]), 'created_at' => now()];
                }
                if ($rows) { Notify::write($rows); $sent += count($rows); }
            }
        }
        if ($sent) $this->info("{$sent} bell(s) sent");

        return self::SUCCESS;
    }
}
