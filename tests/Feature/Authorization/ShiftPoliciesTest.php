<?php

namespace Tests\Feature\Authorization;

use App\Models\Person;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Policies of the core's records (ADR-005, step 9.3): the areas, their
 * shifts and the signups. Gestione turni and the signups' moderation are
 * the area's, the area's setup (its name, sub-areas, managers) the
 * organizer's, signing up to a shift anyone's of the association.
 *
 * The HTTP outcomes are AccessMatrixTest's and CrossTenantMatrixTest's,
 * which the Policies leave as they were. An outcome is `allow`, 403
 * (forbidden: also a record of the actor's edition that closed, D27) or
 * 404 (not found: a record of an area the actor doesn't run).
 *
 * Another association's record is not found before any Policy: the core
 * models are scoped to the association since step 10.3
 * (test_another_associations_records_are_not_found). What the stranger
 * still meets here is their own Access, which has no area of this one.
 *
 * @see docs/review/03-roadmap.md steps 9.3, 9.4 and 10.3
 */
class ShiftPoliciesTest extends TestCase
{
    use AccessFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAccessFixture();
    }

    /**
     * Each row: the actor, the ability, the record of AccessFixture, the
     * outcome.
     *
     * @return array<string, array{string, string, string, int|string}>
     */
    public static function decisions(): array
    {
        $rows = [
            // Gestione turni of an area: its managers' and the organizer's.
            ['cucina', 'manageShifts', 'cucina.area', 'allow'],
            ['bar', 'manageShifts', 'cucina.area', 404],
            ['volunteer', 'manageShifts', 'cucina.area', 404],
            ['organizer', 'manageShifts', 'bar.area', 'allow'],
            ['stranger', 'manageShifts', 'cucina.area', 404],
            // A role of an edition that closed reads it, and changes nothing
            // (D27, step 9.4).
            ['ex', 'manageShifts', 'past.area', 403],
            ['organizer', 'manageShifts', 'past.area', 'allow'],
            ['ex', 'manageShifts', 'cucina.area', 404],
            // The area itself (name, sub-areas, managers): the organizer's.
            ['organizer', 'update', 'cucina.area', 'allow'],
            ['organizer', 'delete', 'cucina.area', 'allow'],
            ['cucina', 'update', 'cucina.area', 403],
            ['cucina', 'delete', 'cucina.area', 403],
            ['volunteer', 'update', 'cucina.area', 403],
            // A shift: its area's.
            ['cucina', 'update', 'cucina.shift', 'allow'],
            ['cucina', 'delete', 'cucina.shift', 'allow'],
            ['cucina', 'assign', 'cucina.shift', 'allow'],
            ['bar', 'update', 'cucina.shift', 404],
            ['bar', 'delete', 'cucina.shift', 404],
            ['bar', 'assign', 'cucina.shift', 404],
            ['volunteer', 'assign', 'cucina.shift', 404],
            ['organizer', 'delete', 'bar.shift', 'allow'],
            ['organizer', 'assign', 'bar.shift', 'allow'],
            ['ex', 'update', 'past.shift', 403],
            ['ex', 'assign', 'past.shift', 403],
            ['organizer', 'update', 'past.shift', 'allow'],
            ['ex', 'update', 'cucina.shift', 404],
            ['stranger', 'update', 'cucina.shift', 404],
            ['stranger', 'assign', 'cucina.shift', 404],
            // Signing up: anyone of the association, to any area's shift.
            ['volunteer', 'signUp', 'cucina.shift', 'allow'],
            ['volunteer', 'signUp', 'bar.shift', 'allow'],
            ['bar', 'signUp', 'cucina.shift', 'allow'],
            ['ex', 'signUp', 'cucina.shift', 'allow'],
            // A signup: the area of its shift.
            ['cucina', 'update', 'cucina.pending', 'allow'],
            ['cucina', 'delete', 'cucina.signup', 'allow'],
            ['bar', 'update', 'cucina.pending', 404],
            ['bar', 'delete', 'cucina.signup', 404],
            ['volunteer', 'update', 'cucina.pending', 404],
            ['volunteer', 'delete', 'cucina.signup', 404],
            ['organizer', 'update', 'bar.pending', 'allow'],
            ['ex', 'delete', 'past.signup', 403],
            ['ex', 'update', 'past.pending', 403],
            ['cucina', 'update', 'past.pending', 404],
            ['stranger', 'update', 'cucina.pending', 404],
            ['stranger', 'delete', 'cucina.signup', 404],
        ];

        $named = [];
        foreach ($rows as $row) {
            $named["{$row[0]} {$row[1]} {$row[2]}"] = $row;
        }

        return $named;
    }

    /**
     * Asked in the organizer's request: the other actors' answers are their
     * own all the same (Access::forActor).
     */
    #[DataProvider('decisions')]
    public function test_the_policies_decide(string $actor, string $ability, string $record, int|string $outcome)
    {
        $this->inRequestOf($this->actors['organizer']);

        $response = Gate::forUser($this->actors[$actor])->inspect($ability, data_get($this->sets, $record));

        $this->assertSame($outcome, $this->outcome($response));
    }

    public function test_another_associations_records_are_not_found()
    {
        foreach (['cucina.event', 'cucina.area', 'cucina.subArea', 'cucina.role', 'cucina.shift', 'cucina.signup', 'cucina.pending'] as $name) {
            $record = data_get($this->sets, $name);
            $find = fn () => $record::query()->find($record->getKey());

            $this->assertNull($this->inContextOf($this->actors['stranger'], $find), $name);
            $this->assertTrue($record->is($this->inContextOf($this->actors['organizer'], $find)), $name);
        }
    }

    /**
     * The Policies ask the request's Access when the actor is the one
     * asking: what it read for the page, it doesn't read again.
     */
    public function test_in_a_request_the_policies_read_nothing_more()
    {
        // The past role on its edition: whether it is open is read with the
        // editions, once (D27).
        foreach (['cucina' => 'cucina', 'organizer' => 'cucina', 'volunteer' => 'cucina', 'ex' => 'past'] as $actor => $edition) {
            $person = $this->actors[$actor];
            $this->inRequestOf($person);
            $set = $this->sets[$edition];
            $set['pending']->load('shift');
            $set['signup']->load('shift');

            $ask = fn () => [
                $person->can('manageShifts', $set['area']),
                $person->can('update', $set['area']),
                $person->can('update', $set['shift']),
                $person->can('assign', $set['shift']),
                $person->can('signUp', $set['shift']),
                $person->can('update', $set['pending']),
                $person->can('delete', $set['signup']),
            ];
            $first = $ask();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertSame($first, $ask());
            DB::disableQueryLog();

            $this->assertSame([], DB::getQueryLog(), "{$actor}: a Policy read again.");
        }
    }

    /**
     * A request of $person, logged in: binding it gives it the guard's user
     * (AuthServiceProvider), as in the app.
     */
    private function inRequestOf(Person $person): void
    {
        $this->actingAs($person);
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $this->assertSame($person, $request->user());
    }

    private function outcome(Response $response): int|string
    {
        return $response->allowed() ? 'allow' : ($response->status() ?? 403);
    }
}
