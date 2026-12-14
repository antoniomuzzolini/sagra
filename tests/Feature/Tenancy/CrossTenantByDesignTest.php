<?php

namespace Tests\Feature\Tenancy;

use App\Notifications\ShiftReminder;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The places that serve every association at once, on purpose (ADR-003): the
 * scheduler and the queue worker run outside any request, with no person
 * signed in. A tenant scope (step 10) must leave them working.
 *
 * @see docs/review/03-roadmap.md steps 0.2 and 10.3
 */
class CrossTenantByDesignTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    public function test_the_reminder_reaches_every_association_in_one_run()
    {
        Notification::fake();
        foreach ([$this->a, $this->b] as $tenant) {
            $tenant['shift']->update(['starts_at' => now()->addHours(20), 'ends_at' => now()->addHours(24)]);
        }

        $this->artisan('shifts:send-reminders')->assertSuccessful();

        Notification::assertSentTo($this->a['volunteer'], ShiftReminder::class);
        Notification::assertSentTo($this->b['volunteer'], ShiftReminder::class);
        $this->assertNotNull($this->a['signup']->fresh()->reminded_at);
        $this->assertNotNull($this->b['signup']->fresh()->reminded_at);
    }

    /**
     * The reminders read every association, and each is queued in the
     * association of its signup: the worker sends it there, never across
     * all of them.
     */
    public function test_each_reminder_is_queued_in_the_association_of_its_signup()
    {
        config(['queue.default' => 'database']);
        foreach ([$this->a, $this->b] as $tenant) {
            $tenant['shift']->update(['starts_at' => now()->addHours(20), 'ends_at' => now()->addHours(24)]);
        }

        $this->artisan('shifts:send-reminders')->assertSuccessful();

        $this->assertSame(
            [['id' => $this->a['tenant']->id, 'bypass' => false], ['id' => $this->b['tenant']->id, 'bypass' => false]],
            DB::table('jobs')->pluck('payload')
                ->map(fn (string $payload) => json_decode($payload, true)[TenantContext::PAYLOAD_KEY])
                ->unique()->sortBy('id')->values()->all(),
        );

        $this->resetToAWorker();
        while (DB::table('jobs')->exists()) {
            $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        }

        $this->assertSame(0, DB::table('failed_jobs')->count());
        foreach ([[$this->a, $this->b], [$this->b, $this->a]] as [$own, $other]) {
            $mail = $this->mailTo($own['volunteer']->email);
            $this->assertStringContainsString("Cucina {$own['marker']}", $mail);
            $this->assertStringNotContainsString($other['marker'], $mail);
        }
    }

    public function test_the_queue_worker_delivers_each_associations_notification_outside_any_request()
    {
        config(['queue.default' => 'database']);

        // Each association's manager confirms their candidate: one queued
        // "Sei confermato" per association.
        foreach ([$this->a, $this->b] as $tenant) {
            $this->actingAs($tenant['manager'])
                ->put("/me/signups/{$tenant['pending']->id}", ['status' => 'assigned'])
                ->assertSessionHasNoErrors();
        }
        $this->assertSame(2, DB::table('jobs')->count());

        $this->resetToAWorker();

        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        foreach ([[$this->a, $this->b], [$this->b, $this->a]] as [$own, $other]) {
            $mail = $this->mailTo($own['candidate']->email);
            $this->assertStringContainsString("Cucina {$own['marker']}", $mail);
            $this->assertStringContainsString("Sagra {$own['marker']}", $mail);
            $this->assertStringNotContainsString($other['marker'], $mail);
        }
    }
}
