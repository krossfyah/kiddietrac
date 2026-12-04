<?php

namespace App\Console\Commands;

use App\Models\Incident;
use App\Support\AlbertaIncidents;
use App\Support\Notify;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * kt:ab-incident-deadlines — the Child Care Connect clock on Alberta reportable incidents (2026-12-04).
 * Alberta agencies only. For every step not yet recorded (App\Support\AlbertaIncidents::summary) the centre's directors
 * and the agency's admins get a bell (Notify::write pushes it) once when it is due — the first report is due
 * immediately, the others when 24 hours are left — and once more when it is overdue. incident_deadline_alerts keeps
 * each (incident, step, stage) to one bell. Runs in kt:minute five. --dry lists what it would send and sends nothing.
 */
class AlbertaIncidentDeadlinesCommand extends Command
{
    protected $signature = 'kt:ab-incident-deadlines {--dry : list, send nothing} {--agency= : one agency only}';
    protected $description = 'Bells for Alberta: reportable-incident deadlines (Child Care Connect), the monthly Complaint Record and the day home monitoring cycle';

    public function handle(): int
    {
        $agencies = DB::table('agencies')->where('jurisdiction', 'CA-AB');
        if ($this->option('agency')) $agencies->where('id', (int) $this->option('agency'));
        $agencyIds = $agencies->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (! $agencyIds) return self::SUCCESS;   // silent: no Alberta agency
        $dry = (bool) $this->option('dry');
        $sent = 0;

        foreach ($agencyIds as $agencyId) {
            if (! AlbertaIncidents::applies($agencyId)) continue;
            $centres = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->pluck('id')->all();
            $ids = DB::table('incidents as i')->join('children as c', 'c.id', '=', 'i.child_id')->join('families as f', 'f.id', '=', 'c.family_id')
                ->whereIn('f.centre_id', $centres ?: [0])->whereNotNull('i.ab_reportable_type')
                ->where('i.created_at', '>=', now()->subDays(60))->pluck('i.id');
            foreach ($ids as $id) {
                $inc = Incident::find($id);
                if (! $inc) continue;
                $sum = AlbertaIncidents::summary($inc, $agencyId);
                if (! $sum || empty($sum['steps'])) continue;
                $centreId = AlbertaIncidents::centreOf($inc);
                $kid = DB::table('children')->where('id', $inc->child_id)->value('first_name') ?: 'a child';
                foreach ($sum['steps'] as $s) {
                    if ($s['state'] === 'done' || empty($s['due'])) continue;
                    $due = Carbon::parse($s['due']);
                    $stage = $s['state'] === 'overdue' ? 'overdue'
                        : (($s['key'] === 'initial' || now()->diffInHours($due, false) <= 24) ? 'due_soon' : null);
                    if (! $stage) continue;
                    if (DB::table('incident_deadline_alerts')->where(['incident_id' => $inc->id, 'step' => $s['key'], 'stage' => $stage])->exists()) continue;
                    $when = $due->setTimezone($sum['tz'])->format('D j M, g:i A');
                    $title = ($stage === 'overdue' ? '⏰ Overdue: ' : '⏰ Due: ') . $s['label'];
                    $body = mb_substr($sum['reportable_label'] . ' — ' . $kid . '. ' . ($stage === 'overdue' ? 'Was due ' : 'Due by ') . $when
                        . ($s['key'] === 'initial' ? ' (report immediately; 24 hours at the latest).' : '.'), 0, 200);
                    $to = AlbertaIncidents::recipients($agencyId, $centreId);
                    $this->line(($dry ? '[dry] ' : '') . "incident {$inc->id} {$s['key']} {$stage} -> " . count($to) . ' people');
                    if ($dry) continue;
                    DB::table('incident_deadline_alerts')->insertOrIgnore(['incident_id' => $inc->id, 'step' => $s['key'], 'stage' => $stage, 'sent_at' => now()]);
                    $rows = [];
                    foreach ($to as $uid) {
                        $rows[] = ['agency_id' => $agencyId, 'user_id' => $uid, 'type' => 'incident', 'title' => mb_substr($title, 0, 190), 'body' => $body,
                            'data' => json_encode(['link' => '#incident-detail?id=' . $inc->id, 'incident_id' => $inc->id, 'agency_id' => $agencyId]), 'created_at' => now()];
                    }
                    if ($rows) { Notify::write($rows); $sent += count($rows); }
                }
            }
        }
        // THE MONTHLY COMPLAINT RECORD (FDH Program Standard 2): on the first working days of a month, once, the agency
        // admins are reminded to send last month's record to the ministry (Complaints log > Monthly record).
        foreach ($agencyIds as $agencyId) {
            $tz = \App\Support\AgencyTime::tz($agencyId) ?: 'America/Edmonton';
            $local = Carbon::now($tz);
            if ($local->day > 5 || $local->hour < 8) continue;
            $last = $local->copy()->startOfMonth()->subMonth();
            $key = 'ab-complaint-record:' . $agencyId . ':' . $last->format('Y-m');
            if (\Illuminate\Support\Facades\Cache::has($key)) continue;
            // Family day home agencies only (Jurisdictions CA-AB complaints.only).
            $only = (array) (\App\Support\Jurisdictions::profile('CA-AB')['complaints']['only'] ?? []);
            if ($only && ! DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->whereIn('license_type', $only)->exists()) continue;
            $n = DB::table('complaints')->where('agency_id', $agencyId)
                ->where('received_at', '>=', $last->copy()->utc())->where('received_at', '<', $last->copy()->addMonth()->utc())->count();
            $admins = DB::table('role_assignments')->where('active', true)->where('role', 'agency_admin')->where('agency_id', $agencyId)
                ->pluck('user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            $this->line(($dry ? '[dry] ' : '') . "complaint record {$last->format('Y-m')} agency {$agencyId}: {$n} complaint(s) -> " . count($admins) . ' admin(s)');
            if ($dry || ! $admins) continue;
            \Illuminate\Support\Facades\Cache::put($key, now()->toIso8601String(), now()->addDays(45));
            $rows = [];
            foreach ($admins as $uid) {
                $rows[] = ['agency_id' => $agencyId, 'user_id' => $uid, 'type' => 'general', 'title' => '📋 Send the ' . $last->format('F') . ' Complaint Record',
                    'body' => $n . ' complaint' . ($n === 1 ? '' : 's') . ' received in ' . $last->format('F Y') . '. Complaints log → Monthly record makes the printout to send to the ministry.',
                    'data' => json_encode(['link' => '#complaints', 'agency_id' => $agencyId]), 'created_at' => now()];
            }
            Notify::write($rows);
            $sent += count($rows);
        }

        // THE DAY HOME MONITORING CYCLE (2026-12-04; agency Standards 2, 4, 5A): a home visit every 2 months, a home and
        // safety inspection every 6, the yearly assessment and training plan. When one is due within the profile's
        // due_soon_days, and again when it is overdue, the home's home visitors, its directors and the agency admins get
        // one bell - ab_monitoring_alerts keeps each (home, checklist, due date, stage) to one. After 8 a.m. local.
        foreach ($agencyIds as $agencyId) {
            if (! \App\Support\AlbertaFdhForms::applies($agencyId)) continue;
            $tz = \App\Support\AgencyTime::tz($agencyId) ?: 'America/Edmonton';
            if (Carbon::now($tz)->hour < 8) continue;
            foreach (\App\Support\AlbertaFdhForms::cycle($agencyId) as $home) {
                foreach ($home['items'] as $it) {
                    if (empty($it['next_due']) || ! in_array($it['state'], ['due_soon', 'overdue'], true)) continue;
                    $key = ['centre_id' => $home['centre_id'], 'form_type' => $it['key'], 'due_on' => $it['next_due'], 'stage' => $it['state']];
                    if (DB::table('ab_monitoring_alerts')->where($key)->exists()) continue;
                    $to = \App\Support\AlbertaFdhForms::recipients($agencyId, (int) $home['centre_id']);
                    $this->line(($dry ? '[dry] ' : '') . "monitoring {$home['centre_id']} {$it['key']} {$it['state']} due {$it['next_due']} -> " . count($to) . ' people');
                    if ($dry) continue;
                    DB::table('ab_monitoring_alerts')->insertOrIgnore($key + ['agency_id' => $agencyId, 'sent_at' => now()]);
                    $due = Carbon::parse($it['next_due'], $tz)->format('D j M');
                    $title = ($it['state'] === 'overdue' ? '🏡 Overdue: ' : '🏡 Due soon: ') . $it['label'] . ' — ' . $home['name'];
                    $body = ($it['state'] === 'overdue' ? 'Was due ' : 'Due by ') . $due . '. Last one: '
                        . ($it['last'] ? Carbon::parse($it['last'], $tz)->format('j M Y') : 'none on file') . '. ' . $it['rule'];
                    $rows = [];
                    foreach ($to as $uid) {
                        $rows[] = ['agency_id' => $agencyId, 'user_id' => $uid, 'type' => 'general', 'title' => mb_substr($title, 0, 190), 'body' => mb_substr($body, 0, 250),
                            'data' => json_encode(['link' => '#inspection-forms', 'centre_id' => $home['centre_id'], 'agency_id' => $agencyId]), 'created_at' => now()];
                    }
                    if ($rows) { Notify::write($rows); $sent += count($rows); }
                }
            }
        }
        // LICENSING NOTICES NOT SENT ON (2026-12-04; FDH Standards 6D / 7D): a notice recorded but not yet sent to its
        // educators (due within 2 days) or parents (3 days). On its due day, and once more when it is overdue, the
        // location's directors and the agency admins get a bell. *_alerted_at keeps it to one per stage.
        foreach ($agencyIds as $agencyId) {
            $tz = \App\Support\AgencyTime::tz($agencyId) ?: 'America/Edmonton';
            if (Carbon::now($tz)->hour < 8) continue;
            $today = Carbon::now($tz)->toDateString();
            foreach (['educators', 'parents'] as $who) {
                $due = DB::table('licensing_notices')->where('agency_id', $agencyId)->where('to_' . $who, 1)->whereNull($who . '_sent_at')
                    ->whereNotNull($who . '_due_on')->where($who . '_due_on', '<=', $today)
                    ->where(fn ($q) => $q->whereNull($who . '_alerted_at')->orWhere(fn ($w) => $w->where($who . '_due_on', '<', $today)
                        ->whereRaw('DATE(' . $who . '_alerted_at) <= ' . $who . '_due_on')))
                    ->get();
                foreach ($due as $n) {
                    $over = $n->{$who . '_due_on'} < $today;
                    $to = \App\Support\AlbertaIncidents::recipients($agencyId, $n->centre_id ? (int) $n->centre_id : null);
                    $this->line(($dry ? '[dry] ' : '') . "licensing notice {$n->id} {$who} " . ($over ? 'overdue' : 'due today') . ' -> ' . count($to) . ' people');
                    if ($dry) continue;
                    DB::table('licensing_notices')->where('id', $n->id)->update([$who . '_alerted_at' => now()]);
                    $title = ($over ? '📋 Overdue: send the licensing notice to ' : '📋 Due today: send the licensing notice to ') . $who;
                    $body = mb_substr($n->title, 0, 120) . ' — due by ' . Carbon::parse($n->{$who . '_due_on'}, $tz)->format('D j M')
                        . '. Open Licensing notices and choose Send.';
                    $rows = [];
                    foreach ($to as $uid) {
                        $rows[] = ['agency_id' => $agencyId, 'user_id' => $uid, 'type' => 'general', 'title' => mb_substr($title, 0, 190), 'body' => mb_substr($body, 0, 250),
                            'data' => json_encode(['link' => '#licensing-notices?id=' . $n->id, 'agency_id' => $agencyId]), 'created_at' => now()];
                    }
                    if ($rows) { Notify::write($rows); $sent += count($rows); }
                }
            }
        }
        if ($sent) $this->info("Sent {$sent} bell(s).");

        return self::SUCCESS;
    }
}
