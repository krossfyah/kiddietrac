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
    protected $description = 'Bells for Alberta: reportable-incident deadlines (Child Care Connect) and the monthly Complaint Record';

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
        if ($sent) $this->info("Sent {$sent} bell(s).");

        return self::SUCCESS;
    }
}
