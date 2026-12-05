<?php

namespace App\Jobs;

use App\Support\HrAdpSend;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * ADP, PHASE B: one turn (about 35 seconds) of sending a pay period to ADP Workforce Now (App\Support\HrAdpSend::run).
 * On the 'default' queue behind mail (the worker runs mail first, then default, a minute at a time), so a long send
 * never holds e-mail up: each turn queues the next one, with the backoff ADP asked for. One attempt per job: the rows
 * themselves count tries, and a row is never posted twice by a retried job (pending -> sending claim).
 */
class HrAdpSendRun implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 55;

    public function __construct(public int $sendId)
    {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $r = HrAdpSend::run($this->sendId);
        if ($r['more']) self::dispatch($this->sendId)->delay(now()->addSeconds(max(1, $r['delay'])));
    }

    public function failed(\Throwable $e): void
    {
        // A crash mid-turn: the next turn turns any row left "sending" into "unknown" (never re-posted by itself).
        self::dispatch($this->sendId)->delay(now()->addSeconds(30));
    }
}
