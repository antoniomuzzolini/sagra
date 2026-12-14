<?php

namespace Tests\Feature\Tenancy;

use App\Notifications\AssignmentConfirmed;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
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
 * @see docs/review/03-roadmap.md step 10.1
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

        $this->get('/login')->assertOk();

        $this->assertNull(app(TenantContext::class)->id());
    }

    public function test_logging_out_leaves_the_association()
    {
        $this->actingAs($this->a['organizer'])->get('/dashboard')->assertOk();
        $this->assertSame($this->a['tenant']->id, app(TenantContext::class)->id());

        $this->post('/logout')->assertRedirect();

        $this->assertNull(app(TenantContext::class)->id());
    }

    /**
     * A shared phone handed over with a magic link to a person of another
     * association: the context moves with the person.
     */
    public function test_switching_to_a_person_of_another_association_moves_there()
    {
        $this->actingAs($this->a['volunteer'])->get('/me')->assertOk();
        $this->assertSame($this->a['tenant']->id, app(TenantContext::class)->id());

        $this->post('/v/'.$this->b['volunteer']->createMagicLink().'/switch')->assertRedirect('/me');

        $this->assertSame($this->b['tenant']->id, app(TenantContext::class)->id());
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
        $this->assertNull(app(TenantContext::class)->id());
        $sending = $this->contextOfEachSending();

        // --once doesn't reset the scoped instances: the second job must not
        // keep the first one's association.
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
        $context = app(TenantContext::class);

        $context->bypass(fn () => $this->a['candidate']->notify(new AssignmentConfirmed($this->a['shift'])));
        $this->actingAs($this->b['manager']);
        $this->b['candidate']->notify(new AssignmentConfirmed($this->b['shift']));

        $this->resetToAWorker();
        $sending = $this->contextOfEachSending();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();
        $this->artisan('queue:work', ['--once' => true])->assertSuccessful();

        $this->assertSame([
            $this->a['candidate']->email => [null, true],
            $this->b['candidate']->email => [$this->b['tenant']->id, false],
        ], $sending());
    }

    public function test_bypass_brings_the_state_back_even_when_it_fails()
    {
        $context = app(TenantContext::class);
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
     * A job queued before the payloads carried the context runs with none,
     * whatever the job before it had.
     */
    public function test_a_payload_without_the_context_leaves_none()
    {
        $context = app(TenantContext::class);
        $context->enter($this->a['tenant']->id);
        $context->bypass(fn () => $context->fromPayload(null));

        $this->assertNull($context->id());
        $this->assertFalse($context->bypassing());
    }

    public function test_each_request_and_job_starts_with_none()
    {
        app(TenantContext::class)->enter($this->a['tenant']->id);

        app()->forgetScopedInstances();

        $this->assertNull(app(TenantContext::class)->id());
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
