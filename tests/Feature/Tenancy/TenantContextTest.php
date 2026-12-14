<?php

namespace Tests\Feature\Tenancy;

use App\Notifications\AssignmentConfirmed;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * The association of the request or the job (ADR-003): set when the guard
 * resolves the person, before the route binds its records; carried by the
 * jobs into a worker that starts with none.
 *
 * Each request and command of a test runs with a context of its own
 * (TestCase), so these tests look at it while the request or the job runs,
 * not after.
 *
 * @see docs/review/03-roadmap.md steps 10.1, 10.2 and 10.3
 */
class TenantContextTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    public function test_a_session_sets_the_association_before_the_route_binds_its_records()
    {
        $this->resetToAWorker();
        $seen = $this->contextOfEachQuery();

        $this->withSession([Auth::guard()->getName() => $this->a['organizer']->id])
            ->get("/events/{$this->a['event']->id}")
            ->assertOk();

        $this->assertSame([$this->a['tenant']->id], array_unique($seen()));
    }

    /**
     * Coming back after the session expired: only the remember cookie, so
     * the guard fires Login and never Authenticated.
     */
    public function test_the_remember_cookie_alone_sets_the_association_before_the_route_binds_its_records()
    {
        foreach ([[$this->a, 200], [$this->b, 404]] as [$event, $status]) {
            $recaller = $this->recaller();
            $this->resetToAWorker();
            $seen = $this->contextOfEachQuery();

            $this->withCookie(Auth::guard()->getRecallerName(), $recaller)
                ->get("/events/{$event['event']->id}")
                ->assertStatus($status);

            $this->assertSame([$this->a['tenant']->id], array_unique($seen()));
        }

        // Its own edition, none of the other association's.
        $this->assertStringContainsString('Sagra mrka', $this->resetAndGet('/events')->getContent());
        $this->assertStringNotContainsString('mrkb', $this->resetAndGet('/events')->getContent());
    }

    public function test_a_guest_has_no_association()
    {
        $this->resetToAWorker();
        $ended = $this->contextAtTheEndOfEachRequest();

        $this->get('/login')->assertOk();

        $this->assertSame([[null, false]], $ended());
    }

    public function test_logging_out_leaves_the_association()
    {
        $ended = $this->contextAtTheEndOfEachRequest();

        $this->actingAs($this->a['organizer'])->get('/dashboard')->assertOk();
        $this->post('/logout')->assertRedirect();

        $this->assertSame([[$this->a['tenant']->id, false], [null, false]], $ended());
    }

    /**
     * A shared phone handed over with a magic link to a person of another
     * association: the context moves with the person.
     */
    public function test_switching_to_a_person_of_another_association_moves_there()
    {
        $ended = $this->contextAtTheEndOfEachRequest();

        $this->actingAs($this->a['volunteer'])->get('/me')->assertOk();
        $this->post('/v/'.$this->b['volunteer']->createMagicLink().'/switch')->assertRedirect('/me');

        $this->assertSame([[$this->a['tenant']->id, false], [$this->b['tenant']->id, false]], $ended());
    }

    public function test_each_job_runs_in_the_association_it_was_queued_in()
    {
        config(['queue.default' => 'database']);
        foreach ([$this->a, $this->b] as $tenant) {
            $this->actingAs($tenant['manager'])
                ->put("/me/signups/{$tenant['pending']->id}", ['status' => 'assigned'])
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(
            [['id' => $this->a['tenant']->id, 'bypass' => false], ['id' => $this->b['tenant']->id, 'bypass' => false]],
            DB::table('jobs')->orderBy('id')->pluck('payload')->map(fn (string $payload) => json_decode($payload, true)[TenantContext::PAYLOAD_KEY])->all(),
        );

        $this->resetToAWorker();
        $sending = $this->contextOfEachSending();

        // Two jobs, one after the other: the second one must not keep the
        // first one's association.
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        $this->assertSame([
            $this->a['candidate']->email => [$this->a['tenant']->id, false],
            $this->b['candidate']->email => [$this->b['tenant']->id, false],
        ], $sending());
        $this->assertStringContainsString('Cucina mrka', $this->mailTo($this->a['candidate']->email));
        $this->assertStringContainsString('Cucina mrkb', $this->mailTo($this->b['candidate']->email));
    }

    /**
     * A job queued across every association runs across them too; the next
     * one, queued in an association, doesn't.
     */
    public function test_a_job_queued_inside_bypass_runs_across_every_association()
    {
        config(['queue.default' => 'database']);

        $this->inContextOf($this->a['manager'], fn () => app(TenantContext::class)
            ->bypass(fn () => $this->a['candidate']->notify(new AssignmentConfirmed($this->a['shift']))));
        $this->inContextOf($this->b['manager'], fn () => $this->b['candidate']->notify(new AssignmentConfirmed($this->b['shift'])));

        $this->resetToAWorker();
        $sending = $this->contextOfEachSending();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        $this->assertSame([
            $this->a['candidate']->email => [$this->a['tenant']->id, true],
            $this->b['candidate']->email => [$this->b['tenant']->id, false],
        ], $sending());
    }

    public function test_bypass_brings_the_state_back_even_when_it_fails()
    {
        $context = new TenantContext;
        $context->enter($this->a['tenant']->id);

        // A bypass inside a bypass: the outer one still bypasses after it.
        $outer = $context->bypass(function () use ($context) {
            $this->assertTrue($context->bypass(fn () => $context->bypassing()));

            return $context->bypassing();
        });
        $this->assertTrue($outer);
        $this->assertFalse($context->bypassing());

        try {
            $context->bypass(fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }
        $this->assertFalse($context->bypassing());
        $this->assertSame($this->a['tenant']->id, $context->id());
    }

    /**
     * within() works for one association, also from inside bypass() or
     * another association, and gives back the state before, even when it
     * fails. What it queues carries that association.
     */
    public function test_within_works_in_one_association_and_brings_the_state_back()
    {
        [$a, $b] = [$this->a['tenant']->id, $this->b['tenant']->id];
        $context = new TenantContext;
        $context->enter($a);

        $inside = $context->bypass(fn () => $context->within($b, fn () => [$context->id(), $context->bypassing(), $context->toPayload()]));
        $this->assertSame([$b, false, ['id' => $b, 'bypass' => false]], $inside);
        $this->assertSame([$a, false], [$context->id(), $context->bypassing()]);

        $this->assertSame([$a, true], $context->bypass(function () use ($context, $b) {
            $context->within($b, fn () => null);

            return [$context->id(), $context->bypassing()];
        }));

        $guest = new TenantContext;
        try {
            $guest->within($b, fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }
        $this->assertSame([null, false], [$guest->id(), $guest->bypassing()]);
    }

    /**
     * A job queued before the payloads carried the context runs with none,
     * whatever the job before it had.
     */
    public function test_a_payload_without_the_context_leaves_none()
    {
        $context = new TenantContext;
        $context->enter($this->a['tenant']->id);
        $context->bypass(fn () => $context->fromPayload(null));

        $this->assertNull($context->id());
        $this->assertFalse($context->bypassing());
    }

    /**
     * A command a test runs starts with no association, as a process does:
     * a command that reads an association's records without bypass() fails
     * in the tests as it would in production (TestCase).
     */
    public function test_a_command_starts_with_none()
    {
        $seen = [];
        Artisan::command('fieste:test-context', function () use (&$seen) {
            $context = app(TenantContext::class);
            $seen[] = [$context->id(), $context->bypassing()];
        });

        $this->actingAs($this->a['organizer']);
        $this->artisan('fieste:test-context')->assertSuccessful();
        $this->withoutMockingConsoleOutput()->artisan('fieste:test-context');

        $this->assertSame([[null, false], [null, false]], $seen);
    }

    public function test_each_request_and_job_starts_with_none()
    {
        app(TenantContext::class)->enter($this->a['tenant']->id);

        app()->forgetScopedInstances();

        $this->assertNull(app(TenantContext::class)->id());
        $this->assertFalse(app(TenantContext::class)->bypassing());
    }

    /**
     * The remember cookie of A's organizer: id, token and password hash.
     */
    private function recaller(): string
    {
        $organizer = $this->a['organizer'];
        $organizer->forceFill(['remember_token' => Str::random(60)])->save();

        return $organizer->id.'|'.$organizer->remember_token.'|'.$organizer->password;
    }

    private function resetAndGet(string $uri)
    {
        $this->resetToAWorker();

        return $this->withCookie(Auth::guard()->getRecallerName(), $this->recaller())->get($uri)->assertOk();
    }

    /**
     * The context of each query the request runs, but the guard's own on
     * people: it finds the person the context comes from.
     *
     * @return callable(): list<int|null>
     */
    private function contextOfEachQuery(): callable
    {
        $seen = [];
        DB::listen(function ($query) use (&$seen) {
            if (! preg_match('/from ["`]?people["`]? where/', $query->sql)) {
                $seen[] = app(TenantContext::class)->id();
            }
        });

        return function () use (&$seen) {
            $this->assertNotEmpty($seen);

            return $seen;
        };
    }

    /**
     * The context each request ends with: association and bypass.
     *
     * @return callable(): list<array{int|null, bool}>
     */
    private function contextAtTheEndOfEachRequest(): callable
    {
        $seen = [];
        Event::listen(RequestHandled::class, function () use (&$seen) {
            $context = app(TenantContext::class);
            $seen[] = [$context->id(), $context->bypassing()];
        });

        return function () use (&$seen) {
            return $seen;
        };
    }

    /**
     * The context each notification is sent in, by recipient.
     *
     * @return callable(): array<string, array{int|null, bool}>
     */
    private function contextOfEachSending(): callable
    {
        $seen = [];
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$seen) {
            $context = app(TenantContext::class);
            $seen[$event->notifiable->email] = [$context->id(), $context->bypassing()];
        });

        return function () use (&$seen) {
            return $seen;
        };
    }
}
