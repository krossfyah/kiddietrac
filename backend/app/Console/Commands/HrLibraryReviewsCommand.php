<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Features;
use App\Support\HrLeave;
use App\Support\HrLibrary;
use App\Support\TestAgency;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * KiddieTrac HR company document library (2026-11-29). Daily 07:50 Toronto, one process. Per agency with the HR add-on
 * (Features::skips): the review reminders of App\Support\HrLibrary::remindReviews - the document's owner (or, when the
 * owner has left, its centre's managers) gets a bell + email 14 days before the review date, on the day, and once a
 * week while it is overdue; one per step per review date (hr_library_alerts).
 * Test agencies send nothing: they are skipped and not stamped (a --dry-run may still count them, sending nothing).
 */
final class HrLibraryReviewsCommand extends Command
{
    protected $signature = 'hr:library-reviews {--agency= : one agency id only} {--dry-run : count what would be sent, send and stamp nothing}';

    protected $description = 'KiddieTrac HR: company document review reminders (due soon, due today, overdue)';

    public function handle(): int
    {
        $only = $this->option('agency') ? (int) $this->option('agency') : null;
        $dry = (bool) $this->option('dry-run');
        $ids = DB::table('agencies')->whereNull('deleted_at')->when($only, fn ($q) => $q->where('id', $only))->pluck('id')->map(fn ($v) => (int) $v)->all();
        foreach ($ids as $aid) {
            if (! Features::on($aid, HrLeave::FEATURE)) {
                if ($only) Features::skips($aid, HrLeave::FEATURE, 'HR document reviews');
                continue;
            }
            if (TestAgency::isAgency($aid) && ! $dry) {
                if ($only) $this->line("agency $aid: test agency, review reminders send nothing");
                continue;
            }
            try {
                $plan = HrLibrary::reviewPlan($aid);
                [$bells, $mails] = HrLibrary::remindReviews($aid, $dry);
                if ($plan || $only) $this->line("agency $aid: " . count($plan) . ' reminder(s) due, ' . ($dry ? 'would ring ' : 'rang ') . "$bells bell(s), $mails email(s)");
                if ($dry && $only) {
                    foreach ($plan as $it) $this->line('  ' . $it['step'] . '  #' . $it['doc']->id . ' ' . $it['doc']->title . ' -> ' . implode(',', $it['to_ids']));
                }
            } catch (\Throwable $e) {
                $this->error("agency $aid: " . $e->getMessage());
                report($e);
            }
        }

        return self::SUCCESS;
    }
}
