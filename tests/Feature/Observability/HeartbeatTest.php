<?php

namespace Tests\Feature\Observability;

use App\Jobs\RecordWorkerHeartbeat;
use App\Support\Heartbeat;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The scheduler beats every minute and queues the worker's beat, so the
 * worker's proves the whole chain: scheduler, queue, worker.
 *
 * @see docs/review/03-roadmap.md step 3.1
 */
class HeartbeatTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_command_records_the_scheduler_and_queues_the_worker()
    {
        Queue::fake();
        $this->freezeSecond();

        $this->artisan('fieste:heartbeat')->assertSuccessful();

        $this->assertTrue(Heartbeat::last()['scheduler']->equalTo(now()));
        $this->assertNull(Heartbeat::last()['worker']);
        Queue::assertPushed(RecordWorkerHeartbeat::class);
    }

    public function test_the_job_records_the_worker()
    {
        $this->freezeSecond();
        Heartbeat::record('worker');
        $this->travel(2)->minutes();

        (new RecordWorkerHeartbeat)->handle();

        $this->assertTrue(Heartbeat::last()['worker']->equalTo(now()));
        $this->assertNull(Heartbeat::last()['scheduler']);
    }

    public function test_the_scheduler_runs_it_every_minute()
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (ScheduledEvent $event) => str_contains((string) $event->command, 'fieste:heartbeat'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }
}
