<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\HrAdpApi;
use Illuminate\Console\Command;

/**
 * ADP, PHASE B (2026-12-04). Daily 07:35 Toronto, one process: the ADP certificate of each connected agency ends after
 * about two years; the agency's admins get a bell + e-mail 30 days and 7 days before it ends (once each per certificate,
 * agency_adp_api.expiry_warned_*). Test agencies send nothing (HrAdpApi::tellAdmins).
 */
final class HrAdpCertsCommand extends Command
{
    protected $signature = 'hr:adp-certs {--agency= : one agency id only} {--dry-run : list what would be sent, send and stamp nothing}';

    protected $description = 'KiddieTrac HR: warn agency admins before their ADP certificate ends';

    public function handle(): int
    {
        if (! HrAdpApi::ready()) return self::SUCCESS;
        $only = $this->option('agency') ? (int) $this->option('agency') : null;
        foreach (HrAdpApi::warnExpiring($only, (bool) $this->option('dry-run')) as $aid => $step) $this->line("agency $aid: warning $step");

        return self::SUCCESS;
    }
}
