<?php

namespace App\Console\Commands;

use App\Jobs\RecordWorkerHeartbeat;
use App\Support\Heartbeat;
use Illuminate\Console\Command;

/**
 * Scheduled every minute: records the scheduler's beat, and queues the job
 * that records the worker's (see App\Support\Heartbeat).
 */
class RecordHeartbeat extends Command
{
    protected $signature = 'fieste:heartbeat';

    protected $description = 'Record the scheduler\'s heartbeat and queue the worker\'s';

    public function handle(): int
    {
        Heartbeat::record('scheduler');
        RecordWorkerHeartbeat::dispatch();

        return self::SUCCESS;
    }
}
