<?php

namespace Tests\Feature\Tenancy;

use App\Notifications\AssignmentConfirmed;
use App\Notifications\AvailabilityReceived;
use App\Notifications\MagicLinkRecovery;
use App\Notifications\NewShiftsAvailable;
use App\Notifications\SeatFreed;
use App\Notifications\ShiftCancelled;
use App\Notifications\ShiftReminder;
use App\Notifications\SignInWithPassword;
use App\Notifications\SubstitutionRequested;
use App\Notifications\TestNotification;
use App\Support\TenantContext;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every notification goes through the queue: serialized when a person of
 * the association sends it, unserialized by a worker that starts with
 * nothing (ADR-003). The models it carries come back, and the message
 * reaches its person with their association's data and none of the
 * other's. A tenant scope (step 10) must leave it so.
 *
 * @see docs/review/03-roadmap.md step 10
 */
class QueuedNotificationsTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    /**
     * Each notification, built from an association's fixture, and what its
     * message says of that association (%s is the marker).
     *
     * @return array<class-string, array{Closure, list<string>}>
     */
    public static function notifications(): array
    {
        return [
            AssignmentConfirmed::class => [fn (array $t) => new AssignmentConfirmed($t['shift']), ['Cucina %s', 'Sagra %s']],
            AvailabilityReceived::class => [fn (array $t) => new AvailabilityReceived($t['volunteer'], $t['shift']), ['Volontario %s', 'Cucina %s', 'Sagra %s']],
            MagicLinkRecovery::class => [fn (array $t) => new MagicLinkRecovery(route('magic-link.consume', 'token-di-prova'), $t['tenant']->name), ['Associazione %s']],
            NewShiftsAvailable::class => [fn (array $t) => new NewShiftsAvailable($t['area']), ['Cucina %s', 'Sagra %s']],
            SeatFreed::class => [fn (array $t) => new SeatFreed($t['shift']), ['Cucina %s', 'Sagra %s']],
            ShiftCancelled::class => [fn (array $t) => new ShiftCancelled($t['area']->name, $t['event']->name, 'sabato alle 18'), ['Cucina %s', 'Sagra %s']],
            ShiftReminder::class => [fn (array $t) => new ShiftReminder($t['shift']), ['Cucina %s', 'Note %s', 'Sagra %s']],
            SignInWithPassword::class => [fn (array $t) => new SignInWithPassword($t['tenant']->name), ['Associazione %s']],
            SubstitutionRequested::class => [fn (array $t) => new SubstitutionRequested($t['volunteer'], $t['shift']), ['Volontario %s', 'Cucina %s', 'Sagra %s']],
            TestNotification::class => [fn (array $t) => new TestNotification, []],
        ];
    }

    public function test_every_queued_notification_has_a_case()
    {
        $queued = collect(glob(app_path('Notifications/*.php')))
            ->map(fn (string $file) => 'App\\Notifications\\'.basename($file, '.php'))
            ->filter(fn (string $class) => is_subclass_of($class, ShouldQueue::class))
            ->sort()->values()->all();

        $this->assertSame($queued, collect(self::notifications())->keys()->sort()->values()->all());
    }

    /**
     * @param  list<string>  $says
     */
    #[DataProvider('notifications')]
    public function test_a_worker_that_starts_with_nothing_delivers_it_to_its_person(Closure $make, array $says)
    {
        config(['queue.default' => 'database']);

        // Each association's manager sends one to their own candidate, from
        // their request.
        foreach ([$this->a, $this->b] as $tenant) {
            $this->actingAs($tenant['manager']);
            $this->inContextOf($tenant['manager'], fn () => $tenant['candidate']->notify($make($tenant)));
        }
        $this->assertSame(
            [['id' => $this->a['tenant']->id, 'bypass' => false], ['id' => $this->b['tenant']->id, 'bypass' => false]],
            DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn (string $payload) => json_decode($payload, true)[TenantContext::PAYLOAD_KEY])->all(),
        );

        $this->resetToAWorker();

        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        foreach ([[$this->a, $this->b], [$this->b, $this->a]] as [$own, $other]) {
            $mail = $this->mailTo($own['candidate']->email);
            foreach (['Candidato %s', ...$says] as $said) {
                $this->assertStringContainsString(sprintf($said, $own['marker']), $mail);
            }
            $this->assertStringNotContainsString($other['marker'], $mail);
        }
    }
}
