<?php

namespace Tests\Feature\Observability;

use App\Support\Heartbeat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * /health tells an external monitor whether the scheduler and the worker
 * are alive: 503 when one stopped beating. Without its token it doesn't
 * exist.
 *
 * @see docs/review/03-roadmap.md step 3.1
 */
class HealthEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 's3cret-health-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['fieste.health.token' => self::TOKEN]);
        $this->freezeSecond();
    }

    public function test_without_the_token_it_answers_404()
    {
        $this->beatBoth();

        $this->get('/health')->assertNotFound();
        $this->get('/health?token=wrong')->assertNotFound();
        $this->get('/health?token[]='.self::TOKEN)->assertNotFound();
        $this->withToken('wrong')->get('/health')->assertNotFound();

        // HEALTH_TOKEN= left empty in .env.
        config(['fieste.health.token' => '']);
        $this->get('/health?token=')->assertNotFound();
        $this->withHeader('Authorization', 'Bearer ')->get('/health')->assertNotFound();

        config(['fieste.health.token' => null]);
        $this->get('/health?token='.self::TOKEN)->assertNotFound();
    }

    public function test_with_the_token_it_reports_the_processes_and_the_queue()
    {
        $this->beatBoth();
        $this->travel(30)->seconds();
        $this->job(availableAt: now()->subSeconds(120));
        $this->job(availableAt: now()->subSeconds(10));
        $this->job(availableAt: now()->addHour()); // delayed: not waiting yet
        DB::table('failed_jobs')->insert([
            'uuid' => 'b7a4b8e6-7f0c-4f6e-9a39-0a3f2c1d9e01',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'RuntimeException',
            'failed_at' => now(),
        ]);

        $this->get('/health?token='.self::TOKEN)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson([
                'status' => 'ok',
                'problems' => [],
                'last_heartbeat' => [
                    'scheduler' => now()->subSeconds(30)->toIso8601String(),
                    'worker' => now()->subSeconds(30)->toIso8601String(),
                ],
                'oldest_job_age' => 120,
                'failed_jobs' => 1,
            ]);

        $this->withToken(self::TOKEN)->get('/health')->assertOk()->assertJsonPath('oldest_job_age', 120);
    }

    public function test_a_queue_with_no_due_job_has_no_oldest_job()
    {
        $this->beatBoth();
        $this->job(availableAt: now()->addMinutes(10));

        $this->get('/health?token='.self::TOKEN)->assertOk()
            ->assertJsonPath('oldest_job_age', null)
            ->assertJsonPath('failed_jobs', 0);
    }

    /**
     * A free monitor checks every 5 minutes: silent for more than 5, a
     * stopped process raises an alert within 10.
     */
    public function test_a_process_silent_for_more_than_five_minutes_answers_503()
    {
        $this->beatBoth();
        $this->travel(4)->minutes();
        Heartbeat::record('scheduler');
        $this->get('/health?token='.self::TOKEN)->assertOk();

        $this->travel(61)->seconds();

        $this->get('/health?token='.self::TOKEN)
            ->assertStatus(503)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('problems', ['The worker has been silent since '.now()->subSeconds(5 * 60 + 1)->toIso8601String().'.']);
    }

    public function test_a_process_that_never_beat_answers_503()
    {
        Heartbeat::record('worker');

        $this->get('/health?token='.self::TOKEN)
            ->assertStatus(503)
            ->assertJsonPath('problems', ['The scheduler never beat.'])
            ->assertJsonPath('last_heartbeat.scheduler', null);
    }

    public function test_the_checks_make_no_session()
    {
        $this->beatBoth();

        $this->get('/health?token='.self::TOKEN)->assertOk()->assertCookieMissing(config('session.cookie'));
    }

    private function beatBoth(): void
    {
        Heartbeat::record('scheduler');
        Heartbeat::record('worker');
    }

    private function job($availableAt): void
    {
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'available_at' => $availableAt->getTimestamp(),
            'created_at' => $availableAt->getTimestamp(),
        ]);
    }
}
