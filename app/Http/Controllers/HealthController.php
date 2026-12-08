<?php

namespace App\Http\Controllers;

use App\Support\Heartbeat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The state of the background processes, for an external monitor: 503 when
 * the scheduler or the worker stopped beating. Without the token it
 * answers 404, as if it didn't exist. It sits outside the web middleware,
 * so a check every few minutes makes no session.
 *
 * @see docs/review/03-roadmap.md step 3.1
 */
class HealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = config('fieste.health.token');
        $given = $request->bearerToken() ?? $request->query('token');
        abort_unless(is_string($token) && $token !== '' && is_string($given) && hash_equals($token, $given), 404);

        $beats = Heartbeat::last();
        $problems = collect($beats)
            ->filter(fn (?Carbon $beat) => Heartbeat::isStale($beat))
            ->map(fn (?Carbon $beat, string $process) => $beat === null
                ? "The {$process} never beat."
                : "The {$process} has been silent since {$beat->toIso8601String()}.")
            ->values()
            ->all();

        // Delayed jobs aren't waiting yet: they count from when they're due.
        $oldestDue = DB::table('jobs')->where('available_at', '<=', now()->getTimestamp())->min('available_at');

        return response()->json([
            'status' => $problems === [] ? 'ok' : 'fail',
            'problems' => $problems,
            'last_heartbeat' => array_map(fn (?Carbon $beat) => $beat?->toIso8601String(), $beats),
            'oldest_job_age' => $oldestDue === null ? null : now()->getTimestamp() - (int) $oldestDue,
            'failed_jobs' => DB::table('failed_jobs')->count(),
        ], $problems === [] ? 200 : 503, ['Cache-Control' => 'no-store']);
    }
}
