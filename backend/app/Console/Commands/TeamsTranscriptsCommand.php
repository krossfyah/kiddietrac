<?php

namespace App\Console\Commands;

use App\Support\TeamsRecording;
use Illuminate\Console\Command;

/** kt:teams-transcripts - sales@ Teams meetings: auto-record new ones, file ended ones' transcripts on their leads
 *  (App\Support\TeamsRecording, 2026-12-04). --status only reports; --upcoming also switches on meetings booked before
 *  this shipped (only with Anthony's yes: they have outside guests); --meeting=<sales_calendar_meetings.id> one meeting. */
class TeamsTranscriptsCommand extends Command
{
    protected $signature = 'kt:teams-transcripts {--status} {--upcoming} {--meeting=}';
    protected $description = 'Teams sales meetings: automatic recording + transcripts onto leads';

    public function handle(): int
    {
        if ($this->option('status')) {
            $s = TeamsRecording::status();
            $this->line('state: ' . $s['state'] . ' | ' . $s['detail'] . ' | ' . ($s['at'] ?? '-'));
            $this->line('auto-record: ' . (TeamsRecording::autoOn() ? 'on' : 'off') . ', for meetings created since ' . (\App\Support\PlatformSettings::get(TeamsRecording::SINCE, '') ?: '(not set)'));
            return 0;
        }
        $r = TeamsRecording::run((bool) $this->option('upcoming'), $this->option('meeting') ? (int) $this->option('meeting') : null);
        if ($this->getOutput()->isVerbose() || $this->option('meeting') || $this->option('upcoming')) {
            foreach ($r['auto'] as $id => $s) $this->line("auto-record meeting #$id: $s");
            foreach ($r['pulled'] as $id => $n) $this->line("transcripts meeting #$id: $n");
            $this->line('status: ' . $r['status']['state'] . ' ' . $r['status']['detail']);
        }
        return 0;
    }
}
