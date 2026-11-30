<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\AgencyTime;
use App\Support\PrivacyBreachAlerts;
use App\Support\PrivacyRequestAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Overdue privacy breaches, to PLATFORM ADMINS ONLY (2026-11-29: the register moved to Platform -> Privacy breaches):
 * ONE digest across every agency at the platform's hour (8 AM Toronto by default, Platform -> Privacy breaches ->
 * Alert settings), once per day, only when something is overdue: a real-risk decision 7+ days after discovery, or a
 * "Yes" not yet reported to the Commissioner or notified (App\Support\PrivacyBreachAlerts). Test agencies are left out.
 *
 * Privacy requests coming due (App\Support\PrivacyRequestAlerts) ride the same hourly run, unchanged: each agency's
 * admins, at the hour that agency had set, once per day.
 *
 *   privacy:breach-reminders                          the scheduled pass
 *   privacy:breach-reminders --agency=6 --dry         list what would go for that agency, send nothing
 *   privacy:breach-reminders --agency=6 --to=me@example.com
 *                                                     that agency's breach digest, sent to that one address only ("[TEST]")
 */
final class PrivacyBreachRemindersCommand extends Command
{
    protected $signature = 'privacy:breach-reminders {--agency= : one agency id} {--to= : send to this one address instead} {--dry : list, send nothing}';

    protected $description = 'Email platform admins the privacy breaches that still need action (and remind agency admins of privacy requests coming due)';

    public function handle(): int
    {
        $one = $this->option('agency') ? (int) $this->option('agency') : null;
        $to = trim((string) $this->option('to'));
        $dry = (bool) $this->option('dry');
        if ($to !== '') {
            if (! $one || ! filter_var($to, FILTER_VALIDATE_EMAIL)) { $this->error('--to needs --agency and a valid address.'); return 1; }
            PrivacyBreachAlerts::$redirect = ['user_id' => 0, 'email' => $to];
        }

        // BREACHES: one platform digest a day, at the platform's hour (Toronto).
        $now = Carbon::now(PrivacyBreachAlerts::PLATFORM_TZ);
        $due = $one || ((int) $now->format('G') === PrivacyBreachAlerts::platformSettings()['reminder_hour']
            && ($dry || Cache::add('kt-pbremind:platform:' . $now->format('Y-m-d'), 1, now()->addDays(3))));
        if ($due) {
            $sent = PrivacyBreachAlerts::digest($one, $dry);
            foreach ($sent as $s) {
                $this->line(($dry ? '[dry] ' : '') . 'platform -> ' . $s['to'] . ' | ' . $s['subject'] . ' (' . $s['count'] . ')');
            }
            if (! $sent && $one) $this->line('agency ' . $one . ': no overdue breaches.');
        }
        PrivacyBreachAlerts::$redirect = null;

        // REQUESTS (unchanged): agencies with open privacy requests, each at its own hour.
        $ids = $one ? [$one] : DB::table('privacy_requests')->whereIn('status', ['open', 'in_progress'])->distinct()->pluck('agency_id')
            ->map(fn ($v) => (int) $v)->unique()->values()->all();
        foreach ($ids as $aid) {
            $at = AgencyTime::now($aid);
            if (! $one) {
                if ((int) $at->format('G') !== PrivacyBreachAlerts::settings($aid)['reminder_hour']) continue;
                if (! $dry && ! Cache::add('kt-pbremind:' . $aid . ':' . $at->format('Y-m-d'), 1, now()->addDays(3))) continue;
            }
            // Requests due within 7 days or overdue: a bell row to each admin. Bell only, so a --to test lists them instead.
            foreach (PrivacyRequestAlerts::digest($aid, $dry || $to !== '') as $s) {
                $this->line(($dry || $to !== '' ? '[dry] ' : '') . 'agency ' . $aid . ' -> user ' . $s['to'] . ' (bell) | ' . $s['title']);
            }
        }

        return 0;
    }
}
