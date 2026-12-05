<?php

namespace App\Jobs;

use App\Support\AdpFriendly;
use App\Support\Audit;
use App\Support\HrAdpApi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** ADP, PHASE B: read the agency's ADP workers into the short-lived cache (HrAdpApi::pullWorkers). Read-only from ADP. */
class HrAdpWorkersPull implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 55;

    public function __construct(public int $agencyId, public ?int $actorId = null)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $aid = $this->agencyId;
        DB::table('hr_adp_worker_pulls')->where('agency_id', $aid)->update(['status' => 'running', 'updated_at' => now()]);
        $ok = false;
        $n = 0;
        try {
            $n = HrAdpApi::pullWorkers($aid);
            $ok = true;
            $msg = $n . ' worker(s) read from ADP.';
        } catch (AdpFriendly $e) {
            $msg = $e->getMessage();
        } catch (\Throwable $e) {
            report($e);
            $msg = 'The worker list could not be read just now. Please try again in a few minutes.';
        }
        DB::table('hr_adp_worker_pulls')->where('agency_id', $aid)->update(['status' => $ok ? 'done' : 'failed', 'workers' => $n, 'message' => mb_substr($msg, 0, 300),
            'finished_at' => now(), 'updated_at' => now()]);
        Audit::write(['user_id' => $this->actorId, 'agency_id' => $aid, 'action' => 'hr.adp.workers_pulled', 'entity_type' => 'agency', 'entity_id' => $aid,
            'payload' => json_encode(['ok' => $ok, 'workers' => $n])]);
    }
}
