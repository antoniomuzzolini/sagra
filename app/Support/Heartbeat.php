<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Signs of life of the background processes. Every minute the scheduler
 * records its own beat and queues a job that records the worker's
 * (`fieste:heartbeat`), so the worker's beat proves the whole chain:
 * scheduler, queue, worker. /health reads them.
 */
final class Heartbeat
{
    public const PROCESSES = ['scheduler', 'worker'];

    /**
     * After this long without a beat the process counts as stopped. A
     * free external monitor checks every 5 minutes, so a stopped worker
     * raises an alert within 10.
     */
    public const STALE_AFTER_MINUTES = 5;

    public static function record(string $process): void
    {
        DB::table('heartbeats')->upsert(
            [['process' => $process, 'beat_at' => now()]],
            ['process'],
            ['beat_at'],
        );
    }

    /**
     * The last beat of each process, null if it never beat.
     *
     * @return array<string, Carbon|null>
     */
    public static function last(): array
    {
        $beats = DB::table('heartbeats')->pluck('beat_at', 'process');

        return collect(self::PROCESSES)
            ->mapWithKeys(fn (string $process) => [$process => isset($beats[$process]) ? Carbon::parse($beats[$process]) : null])
            ->all();
    }

    public static function isStale(?Carbon $beat): bool
    {
        return $beat === null || $beat->lt(now()->subMinutes(self::STALE_AFTER_MINUTES));
    }
}
