<?php

namespace Tests\Feature\Tenancy;

use App\Notifications\ShiftReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The places that serve every association at once, on purpose (ADR-003): the
 * scheduler and the queue worker run outside any request, with no person
 * signed in. A tenant scope (step 10) must leave them working.
 *
 * @see docs/review/03-roadmap.md step 0.2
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

        // What a worker starts from: no request, no person, no resolved state.
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();
        $this->assertTrue(auth()->guest());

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

    /**
     * The one message sent to $email, as text (subject and body).
     */
    private function mailTo(string $email): string
    {
        /** @var ArrayTransport $transport */
        $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
        $messages = $transport->messages()
            ->filter(fn ($message) => collect($message->getEnvelope()->getRecipients())->contains(fn ($address) => $address->getAddress() === $email));

        $this->assertCount(1, $messages, "mail to {$email}");

        return quoted_printable_decode($messages->first()->toString());
    }
}
