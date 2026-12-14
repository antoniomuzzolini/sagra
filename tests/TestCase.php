<?php

namespace Tests;

use App\Models\Person;
use App\Support\TenantContext;
use Closure;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * The association a test's code works in (ADR-003 B, steps 10.2 and 10.3):
 *
 * - **the test itself** (factories, direct queries, assertions) sees every
 *   association, like a maintenance command inside TenantContext::bypass();
 * - **each request and each artisan() command** it runs starts with a
 *   context of its own, empty, as a request or a process does in
 *   production. A request after actingAs() enters that person's
 *   association: in production the guard does it when it reads the person
 *   from the session. Artisan::call() doesn't: it runs in the test's;
 * - **inContextOf()** runs some code as a request of a person would, to
 *   queue a job from there.
 *
 * So the application is isolated as in production, and the tests check it
 * from outside. The fixtures and the factories need nothing of their own:
 * they run in the test's code, and an Action or a Policy called from there
 * answers for its actor, whose Access is of their own association.
 *
 * @see docs/review/03-roadmap.md steps 10.2 and 10.3
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * Before the traits: the fixtures of the traits are the test's own
     * code.
     */
    protected function setUpTraits()
    {
        $this->app->instance(TenantContext::class, $this->acrossAssociations());

        return parent::setUpTraits();
    }

    /**
     * A command starts with no association, as a process does. The command
     * events would say when it starts, but Laravel doesn't send them in
     * unit tests: the pending command does it.
     */
    public function artisan($command, $parameters = [])
    {
        if (! $this->mockConsoleOutput) {
            return $this->inItsOwnContext(new TenantContext, fn () => parent::artisan($command, $parameters));
        }

        return new PendingCommandInItsOwnContext($this, $this->app, $command, $parameters);
    }

    /**
     * A request starts with no association, or with the one of the person
     * the guard already holds, and the test gets its own context back.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $request = new TenantContext;
        $guard = $this->app['auth']->guard();
        if ($guard->hasUser() && $guard->user() instanceof Person) {
            $request->enter($guard->user()->tenant_id);
        }

        return $this->inItsOwnContext($request, fn () => parent::call($method, $uri, $parameters, $cookies, $files, $server, $content));
    }

    /**
     * Runs $callback as a request of $person would: in its association,
     * not across them. What it queues carries that context.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function inContextOf(Person $person, Closure $callback): mixed
    {
        $context = new TenantContext;
        $context->enter($person->tenant_id);

        return $this->inItsOwnContext($context, $callback);
    }

    /**
     * Runs $callback with $context in place of the test's, and puts the
     * test's back.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function inItsOwnContext(TenantContext $context, Closure $callback): mixed
    {
        $test = $this->app->make(TenantContext::class);
        $this->app->instance(TenantContext::class, $context);

        try {
            return $callback();
        } finally {
            $this->app->instance(TenantContext::class, $test);
        }
    }

    private function acrossAssociations(): TenantContext
    {
        $context = new TenantContext;
        $context->fromPayload(['id' => null, 'bypass' => true]);

        return $context;
    }
}
