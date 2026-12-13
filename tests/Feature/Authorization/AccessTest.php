<?php

namespace Tests\Feature\Authorization;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Supply;
use App\Models\Till;
use App\Support\Access;
use App\Support\CurrentEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The request's Access (ADR-005, step 9.1): who is asking, the current
 * event and the areas they run, worked out once and read by everyone. It
 * changes no answer: the current event is CurrentEvent's, the areas are
 * Person::managedAreaIds() (see ManagedAreasTest for those).
 *
 * @see docs/review/03-roadmap.md steps 9.1 and 9.2
 */
class AccessTest extends TestCase
{
    use AccessFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAccessFixture();
    }

    /**
     * @return array<string, array{string, array<string, int>}>
     */
    public static function onceEach(): array
    {
        return [
            // The roles say the editions and the areas; the areas of the
            // current edition are one more read.
            'a manager' => ['cucina', ['areas' => 1, 'events' => 1, 'person_roles' => 1, 'phases' => 1]],
            // No roles: every area of the association, then the current ones.
            'the organizer' => ['organizer', ['areas' => 2, 'events' => 1, 'phases' => 1]],
        ];
    }

    /**
     * @param  array<string, int>  $reads
     */
    #[DataProvider('onceEach')]
    public function test_the_request_works_it_out_once(string $actor, array $reads)
    {
        $request = $this->request($this->actors[$actor]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach ([1, 2] as $round) {
            $access = Access::of($request);
            $access->isOrganizer();
            $access->isStaff();
            $access->managesAnyArea();
            $access->managesArea($this->sets['cucina']['area']->id);
            $access->managesArea($this->sets['bar']['area']->id);
            $access->eventOptions();
            $access->currentEvent();
            $access->currentAreaIds();
            $access->scope(Supply::query());
        }
        DB::disableQueryLog();

        $this->assertSame(Access::of($request), $access);
        $this->assertSame($reads, $this->tablesRead());
    }

    public function test_a_login_or_another_event_works_it_out_again()
    {
        $request = $this->request($this->actors['cucina']);
        $asManager = Access::of($request);

        $request->setUserResolver(fn () => $this->actors['organizer']);
        $asOrganizer = Access::of($request);

        $this->assertNotSame($asManager, $asOrganizer);
        $this->assertTrue($asOrganizer->isOrganizer());
        $this->assertSame('Sagra corrente', $asOrganizer->currentEvent()->name);

        $request->session()->put('current_event_id', $this->sets['past']['area']->event_id);
        $onThePast = Access::of($request);

        $this->assertNotSame($asOrganizer, $onThePast);
        $this->assertSame('Sagra passata', $onThePast->currentEvent()->name);
        $this->assertSame([$this->sets['past']['area']->id], $onThePast->currentAreaIds()->all());

        $request->setUserResolver(fn () => null);
        $this->assertNull(Access::of($request)->person());
    }

    /**
     * The current event depends on today (D15): a request that runs across
     * midnight of an edition's last day keeps the event it started with.
     */
    public function test_a_request_across_midnight_keeps_its_event()
    {
        $current = $this->sets['cucina']['area']->event;
        $lastDay = Carbon::parse($current->phases()->max('ends_on'));
        $this->edition($current->tenant, "Sagra d'autunno", $lastDay->copy()->addDays(10), $lastDay->copy()->addDays(12));
        $this->travelTo($lastDay->copy()->setTime(23, 59, 59));

        $access = Access::forPerson($this->actors['organizer']);
        $this->assertSame('Sagra corrente', $access->currentEvent()->name);

        $this->travel(2)->seconds();
        $this->assertSame('Sagra corrente', $access->currentEvent()->name);
        $this->assertSame("Sagra d'autunno", Access::forPerson($this->actors['organizer'])->currentEvent()->name);
    }

    public function test_a_guest_runs_nothing_and_lists_nothing()
    {
        // No session either: a request before the session middleware.
        $access = Access::of(Request::create('/'));

        $this->assertNull($access->person());
        $this->assertFalse($access->isOrganizer());
        $this->assertFalse($access->isStaff());
        $this->assertFalse($access->managesAnyArea());
        $this->assertFalse($access->managesArea($this->sets['cucina']['area']->id));
        $this->assertSame([], $access->eventOptions()->all());
        $this->assertNull($access->currentEvent());
        $this->assertSame([], $access->currentAreaIds()->all());
        $this->assertSame(0, $access->scope(Supply::query())->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function people(): array
    {
        return collect(['organizer', 'cucina', 'bar', 'ex', 'volunteer', 'stranger'])
            ->mapWithKeys(fn (string $actor) => [$actor => [$actor]])
            ->all();
    }

    #[DataProvider('people')]
    public function test_the_current_event_and_the_options_are_current_events(string $actor)
    {
        $person = $this->actors[$actor];
        $selections = [
            null,
            $this->sets['past']['area']->event_id,
            $this->sets['cucina']['area']->event_id,
            Event::factory()->create()->id,
            // As a form would have put it in the session.
            (string) $this->sets['past']['area']->event_id,
        ];

        foreach ($selections as $selected) {
            $access = Access::of($this->request($person, $selected));

            $this->assertSame(CurrentEvent::resolve($person, $selected)?->id, $access->currentEvent()?->id, var_export($selected, true));
            $this->assertSame(CurrentEvent::options($person)->modelKeys(), $access->eventOptions()->modelKeys());
        }
    }

    public function test_an_area_manager_roles_add_up_but_the_current_areas_are_the_current_editions()
    {
        $cucina = $this->actors['cucina'];
        $past = $this->sets['past']['area'];
        PersonRole::factory()->create([
            'tenant_id' => $cucina->tenant_id, 'person_id' => $cucina->id,
            'event_id' => $past->event_id, 'area_id' => $past->id, 'role' => Role::AreaManager,
        ]);

        $access = Access::forPerson($cucina);
        $this->assertEqualsCanonicalizing([$this->sets['cucina']['area']->id, $past->id], $access->managedAreaIds()->all());
        $this->assertSame([$this->sets['cucina']['area']->id], $access->currentAreaIds()->all());

        $this->assertSame([$past->id], Access::forPerson($cucina, $past->event_id)->currentAreaIds()->all());
    }

    public function test_the_organizer_runs_every_area_of_the_current_event()
    {
        $this->assertEqualsCanonicalizing(
            [$this->sets['cucina']['area']->id, $this->sets['bar']['area']->id],
            Access::forPerson($this->actors['organizer'])->currentAreaIds()->all(),
        );
        $this->assertSame([], Access::forPerson($this->actors['volunteer'])->currentAreaIds()->all());
    }

    /**
     * The list of an edition's tills, as each actor would see it with that
     * edition current. The association comes from the caller's filter on
     * the current event, which is always one of the actor's own.
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function tillLists(): array
    {
        return [
            'the organizer, every till, also the one with no area' => ['organizer', 'cucina', [
                'Cassa Bar', 'Cassa Bar di riserva', 'Cassa Cucina', 'Cassa Cucina di riserva', 'Cassa senza area',
            ]],
            'a manager, the tills of their area' => ['cucina', 'cucina', ['Cassa Cucina', 'Cassa Cucina di riserva']],
            'a manager, none of another edition' => ['cucina', 'past', []],
            'a manager of a past edition, theirs in it' => ['ex', 'past', ['Cassa Cucina passata', 'Cassa Cucina passata di riserva']],
            'a volunteer, none' => ['volunteer', 'cucina', []],
        ];
    }

    /**
     * @param  list<string>  $tills
     */
    #[DataProvider('tillLists')]
    public function test_scope_lists_the_records_of_the_areas_run_in_the_current_event(string $actor, string $set, array $tills)
    {
        $event = $this->sets[$set]['area']->event_id;
        $access = Access::forPerson($this->actors[$actor], $event);

        $listed = $access->scope(Till::query()->where('event_id', $event))->orderBy('name')->pluck('name');

        $this->assertSame($tills, $listed->all());
    }

    public function test_scope_takes_another_column()
    {
        $access = Access::forPerson($this->actors['cucina']);

        $areas = $access->scope(Area::query(), 'id')->pluck('name');

        $this->assertSame(['Cucina'], $areas->all());
    }

    public function test_a_controller_gets_the_access_of_its_request()
    {
        $request = $this->bind($this->request($this->actors['bar']));

        $this->assertSame(Access::of($request), $this->app->make(Access::class));
        $this->assertSame($this->actors['bar'], $this->app->make(Access::class)->person());
    }

    public function test_an_actor_has_the_access_of_the_request_when_they_are_the_one_asking()
    {
        $request = $this->bind($this->request($this->actors['bar']));

        $this->assertSame(Access::of($request), Access::forActor($this->actors['bar']));

        // Someone else (a job, Gate::forUser()): their own.
        $cucina = Access::forActor($this->actors['cucina']);
        $this->assertNotSame(Access::of($request), $cucina);
        $this->assertSame($this->actors['cucina'], $cucina->person());
        $this->assertTrue($cucina->managesArea($this->sets['cucina']['area']->id));
    }

    public function test_a_role_in_an_event_is_a_role_in_one_of_its_areas()
    {
        $current = $this->sets['cucina']['event']->id;
        $past = $this->sets['past']['event']->id;

        $this->assertSame(
            ['organizer' => [false, false], 'cucina' => [true, false], 'bar' => [true, false], 'ex' => [false, true], 'volunteer' => [false, false]],
            collect($this->actors)->except('stranger')
                ->map(fn (Person $person) => [Access::forPerson($person)->hasRoleIn($current), Access::forPerson($person)->hasRoleIn($past)])
                ->all(),
        );
    }

    private function request(Person $person, mixed $selected = null): Request
    {
        $request = Request::create('/');
        $session = $this->app['session']->driver();
        $session->flush();
        $session->put('current_event_id', $selected);
        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $person);

        return $request;
    }

    /**
     * $request as the app's. Binding a request gives it the guard's user
     * (AuthServiceProvider): it gets its own back.
     */
    private function bind(Request $request): Request
    {
        $person = $request->user();
        $this->app->instance('request', $request);
        $request->setUserResolver(fn () => $person);

        return $request;
    }

    /**
     * @return array<string, int> the tables read since the log started, and how often
     */
    private function tablesRead(): array
    {
        return collect(DB::getQueryLog())
            ->map(fn (array $query) => preg_match('/from [`"]?(\w+)[`"]?/', $query['query'], $m) === 1 ? $m[1] : '?')
            ->countBy()
            ->sortKeys()
            ->all();
    }
}
