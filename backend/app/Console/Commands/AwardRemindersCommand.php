<?php

namespace App\Console\Commands;

use App\Support\AwardReminder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * kt:award-reminders - the monthly "review and issue educator awards" reminder (App\Support\AwardReminder). In the
 * kt:minute fifteen group; each agency with points and the reminder on is told once its first weekday 9:00 AM (agency
 * time) has passed, for the month just ended, once.
 *   --dry       who would be told (and each list's top), send nothing
 *   --agency=N  one agency
 *   --force     ignore the due moment (still once a month)
 */
class AwardRemindersCommand extends Command
{
    protected $signature = 'kt:award-reminders {--agency=} {--dry} {--force}';
    protected $description = 'Monthly reminder to admins and directors to review and issue educator awards';

    public function handle(): int
    {
        @set_time_limit(600);
        $only = $this->option('agency') ? (int) $this->option('agency') : null;
        $ids = $only ? [$only] : DB::table('agencies')->whereNull('deleted_at')->pluck('id')->all();
        $out = [];
        foreach ($ids as $aid) {
            try {
                $r = AwardReminder::runAgency((int) $aid, (bool) $this->option('dry'), (bool) $this->option('force'));
                if ($only || ! isset($r['skipped'])) $out[] = $r;
            } catch (\Throwable $e) {
                report($e);
                $out[] = ['agency' => $aid, 'error' => $e->getMessage()];
            }
        }
        $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
