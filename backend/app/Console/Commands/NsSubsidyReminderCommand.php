<?php

namespace App\Console\Commands;

use App\Support\AgencyTime;
use App\Support\AlbertaIncidents;
use App\Support\NsFunding;
use App\Support\Notify;
use App\Support\TestAgency;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * NOVA SCOTIA CHILD CARE SUBSIDY CLAIM REMINDER (2026-12-05, Phase 2). The monthly claim is due by the 15th of the next
 * month. From the profile's reminder day (the 10th) until the 15th, each licensed facility with subsidised children whose
 * claim for last month is not marked submitted gets ONE bell to its director(s) and the agency admins (ns_subsidy_reminders
 * keeps it to one per centre per month). Test agencies: logged, never sent. --dry prints and sends nothing.
 */
class NsSubsidyReminderCommand extends Command
{
    protected $signature = 'kt:ns-subsidy-reminder {--dry} {--agency=}';

    protected $description = 'Nova Scotia: remind directors to submit last month\'s Child Care Subsidy claim before the 15th';

    public function handle(): int
    {
        $agencies = DB::table('agencies')->where('jurisdiction', 'CA-NS')->whereNull('deleted_at');
        if ($this->option('agency')) $agencies->where('id', (int) $this->option('agency'));
        $dry = (bool) $this->option('dry');
        $sent = 0;
        foreach ($agencies->pluck('id')->map(fn ($v) => (int) $v)->all() as $agencyId) {
            $sp = (array) (NsFunding::profile($agencyId)['subsidy'] ?? []);
            if (! $sp) continue;
            $now = Carbon::now(AgencyTime::tz($agencyId) ?: 'America/Halifax');
            $from = (int) ($sp['reminder_day'] ?? 10); $due = (int) ($sp['claim_due_day'] ?? 15);
            if ($now->day < $from || $now->day > $due) continue;
            $month = $now->copy()->subMonthNoOverflow()->format('Y-m');
            $quiet = TestAgency::blocks($agencyId, null);
            $centres = DB::table('centres')->where('agency_id', $agencyId)->whereNull('deleted_at')->whereIn('license_type', NsFunding::CENTRE_TYPES)->get(['id', 'name']);
            foreach ($centres as $c) {
                $mStart = $month . '-01'; $mEnd = Carbon::parse($mStart)->endOfMonth()->toDateString();
                $has = DB::table('subsidies')->where('centre_id', $c->id)->where('active', true)->whereNull('removed_at')
                    ->where('valid_from', '<=', $mEnd)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $mStart))->exists();
                if (! $has) continue;
                if (DB::table('ns_subsidy_claims')->where('centre_id', $c->id)->where('month', $month)->exists()) continue;
                if (DB::table('ns_subsidy_reminders')->where('centre_id', $c->id)->where('month', $month)->exists()) continue;
                $to = AlbertaIncidents::recipients($agencyId, (int) $c->id);
                $this->line(($dry ? '[dry] ' : '') . ($quiet ? '[test agency: silent] ' : '') . "centre {$c->id} claim {$month} -> " . count($to) . ' people');
                if ($dry || $quiet) continue;
                DB::table('ns_subsidy_reminders')->insertOrIgnore(['centre_id' => $c->id, 'month' => $month, 'sent_at' => now()]);
                $label = Carbon::parse($mStart)->format('F');
                $dueOn = $now->copy()->setDay($due)->format('M j');
                $rows = [];
                foreach ($to as $uid) {
                    $rows[] = ['agency_id' => $agencyId, 'user_id' => $uid, 'type' => 'funding_claim', 'title' => '🧾 Subsidy claim due ' . $dueOn,
                        'body' => mb_substr($c->name . ': the Child Care Subsidy claim for ' . $label . ' is due by the ' . $due . 'th. Check it and mark it submitted.', 0, 200),
                        'data' => json_encode(['link' => '#ns-funding?tab=subsidy&centre_id=' . $c->id . '&month=' . $month, 'agency_id' => $agencyId]), 'created_at' => now()];
                }
                if ($rows) { Notify::write($rows); $sent += count($rows); }
            }
        }
        if ($sent) $this->info("{$sent} bell(s) sent");

        return self::SUCCESS;
    }
}
