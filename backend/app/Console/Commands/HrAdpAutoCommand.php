<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\HrAdpApi;
use App\Support\HrAdpSend;
use App\Support\Features;
use App\Support\HrLeave;
use App\Support\TestAgency;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Command;

/**
 * ADP, PHASE B (2026-12-04). Hourly: "send automatically when a period is locked" for the agencies that ticked it
 * (OFF by default). Pre-flight first; anything on the fix-list = NOT sent, the admins are told instead
 * (App\Support\HrAdpSend::autoRun). Test agencies are skipped unless named with --agency (and then only --dry-run).
 */
final class HrAdpAutoCommand extends Command
{
    protected $signature = 'hr:adp-auto {--agency= : one agency id only} {--dry-run : say what would happen, send nothing}';

    protected $description = 'KiddieTrac HR: send locked pay periods to ADP for agencies that chose automatic sending';

    public function handle(): int
    {
        if (! HrAdpApi::ready()) return self::SUCCESS;
        $only = $this->option('agency') ? (int) $this->option('agency') : null;
        $dry = (bool) $this->option('dry-run');
        $ids = DB::table('agency_adp_api')->where('auto_send', 1)->when($only, fn ($q) => $q->where('agency_id', $only))->pluck('agency_id')->map(fn ($v) => (int) $v)->all();
        foreach ($ids as $aid) {
            if (! Features::on($aid, HrLeave::FEATURE)) continue;   // the HR add-on (kt:addon-coverage)
            if (TestAgency::isAgency($aid) && ! ($only && $dry)) continue;
            try {
                foreach (HrAdpSend::autoRun($aid, $dry) as $l) $this->line("agency $aid: $l");
            } catch (\Throwable $e) {
                $this->error("agency $aid: failed");
                report($e);
            }
        }

        return self::SUCCESS;
    }
}
