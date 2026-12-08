<?php

namespace App\Jobs;

use App\Support\Heartbeat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued every minute by `fieste:heartbeat`: when a worker runs it, the
 * worker is alive and the queue moves.
 */
class RecordWorkerHeartbeat implements ShouldQueue
{
    use Queueable;

    /** The next one comes in a minute: no retries piling up. */
    public int $tries = 1;

    public function handle(): void
    {
        Heartbeat::record('worker');
    }
}
