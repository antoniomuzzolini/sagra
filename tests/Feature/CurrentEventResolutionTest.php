<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Tenant;
use App\Support\CurrentEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rules of CurrentEvent (D15, D20): which editions a person may pick
 * (`options`) and which one is in context (`resolve`). Pages, the module
 * gate and the sidebar all go through it (ADR-005).
 *
 * @see docs/review/03-roadmap.md step 0.6
 */
class CurrentEventResolutionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-06-15 10:00');

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id]);
    }

    public function test_an_organizer_picks_among_every_edition_of_the_tenant_oldest_first()
    {
        $this->edition('Estate 2027', '2027-07-01');
        $this->edition('Bozza', null);
        $this->edition('Estate 2026', '2026-07-01');
        Event::factory()->create(['name' => 'Altra associazione']);

        $this->assertOptions(['Estate 2026', 'Estate 2027', 'Bozza'], $this->organizer);
    }

    public function test_an_area_manager_picks_only_among_the_editions_they_run()
    {
        $run = $this->edition('Estate 2027', '2027-07-01');
        $this->edition('Estate 2026', '2026-07-01');
        $manager = Person::factory()->withPassword()->create(['tenant_id' => $this->tenant->id]);
        // Two areas of the same edition: the edition is listed once.
        $this->manage($manager, $run);
        $this->manage($manager, $run);

        $this->assertOptions(['Estate 2027'], $manager);
    }

    public function test_a_volunteer_has_no_options_and_no_event()
    {
        $event = $this->edition('Estate 2027', '2027-07-01');
        $volunteer = Person::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->assertOptions([], $volunteer);
        $this->assertNull(CurrentEvent::resolve($volunteer, $event->id));
    }

    public function test_the_session_choice_wins_while_it_is_still_an_option()
    {
        $past = $this->edition('Estate 2026', '2026-07-01');
        $this->edition('Estate 2027', '2027-07-01');

        $this->assertResolves('Estate 2026', $this->organizer, $past->id);
    }

    public function test_a_choice_outside_the_options_falls_back_to_the_nearest_edition()
    {
        $run = $this->edition('Estate 2027', '2027-07-01');
        $notRun = $this->edition('Estate 2026', '2026-07-01');
        $foreign = Event::factory()->create();
        $manager = Person::factory()->withPassword()->create(['tenant_id' => $this->tenant->id]);
        $this->manage($manager, $run);

        $this->assertResolves('Estate 2027', $manager, $notRun->id);
        $this->assertResolves('Estate 2027', $manager, $foreign->id);
        $this->assertResolves('Estate 2027', $manager, 999999);
    }

    public function test_without_a_choice_the_first_edition_not_yet_over_wins()
    {
        $this->edition('Primavera', '2027-04-01');
        $this->edition('In corso', '2027-06-14', '2027-06-16');
        $this->edition('Autunno', '2027-10-01');

        $this->assertResolves('In corso', $this->organizer, null);
    }

    public function test_an_edition_ending_today_is_not_over_yet()
    {
        $this->edition('Primavera', '2027-04-01');
        $this->edition('Finisce oggi', '2027-06-12', '2027-06-15');
        $this->edition('Autunno', '2027-10-01');

        $this->assertResolves('Finisce oggi', $this->organizer, null);
    }

    public function test_when_every_edition_is_over_the_latest_one_wins()
    {
        $this->edition('Estate 2026', '2026-07-01');
        $this->edition('Primavera', '2027-04-01');
        $this->edition('Estate 2025', '2025-07-01');

        $this->assertResolves('Primavera', $this->organizer, null);
    }

    /**
     * An edition with no phases yet has no end: it counts as not over, and
     * sorts after every dated one.
     */
    public function test_an_edition_without_phases_is_never_over()
    {
        $this->edition('Estate 2026', '2026-07-01');
        $this->edition('Bozza', null);
        $this->assertResolves('Bozza', $this->organizer, null);

        $this->edition('Autunno', '2027-10-01');
        $this->assertResolves('Autunno', $this->organizer, null);
    }

    /**
     * Two editions that start the same day, or two drafts: the one created
     * first comes first, whatever order the database returns them in. On
     * PostgreSQL an updated row comes back after the others.
     */
    public function test_editions_on_the_same_day_keep_the_order_they_were_created_in()
    {
        $first = $this->edition('Bozza', null);
        $this->edition('Seconda bozza', null);
        $first->update(['name' => 'Prima bozza']);

        $this->assertOptions(['Prima bozza', 'Seconda bozza'], $this->organizer);
        $this->assertResolves('Prima bozza', $this->organizer, null);
    }

    /**
     * Last year's manager still lands on last year's edition: they read it,
     * and change nothing in it (D27, step 9.4; AccessMatrixTest).
     */
    public function test_an_ex_manager_still_resolves_to_their_past_edition()
    {
        $past = $this->edition('Estate 2026', '2026-07-01');
        $this->edition('Estate 2027', '2027-07-01');
        $exManager = Person::factory()->withPassword()->create(['tenant_id' => $this->tenant->id]);
        $this->manage($exManager, $past);

        $this->assertOptions(['Estate 2026'], $exManager);
        $this->assertResolves('Estate 2026', $exManager, null);
    }

    /**
     * An edition with one service phase, or none when $startsOn is null.
     */
    private function edition(string $name, ?string $startsOn, ?string $endsOn = null): Event
    {
        $event = Event::factory()->create(['tenant_id' => $this->tenant->id, 'name' => $name]);

        if ($startsOn !== null) {
            $event->phases()->create([
                'tenant_id' => $this->tenant->id,
                'type' => 'service',
                'starts_on' => $startsOn,
                'ends_on' => $endsOn ?? $startsOn,
            ]);
        }

        return $event;
    }

    private function manage(Person $person, Event $event): void
    {
        $area = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id]);
        PersonRole::factory()->for($person)->create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $event->id,
            'role' => Role::AreaManager,
            'area_id' => $area->id,
        ]);
    }

    /**
     * @param  array<int, string>  $names
     */
    private function assertOptions(array $names, Person $person): void
    {
        $this->assertSame($names, CurrentEvent::options($person)->pluck('name')->all());
    }

    private function assertResolves(string $name, Person $person, ?int $selectedId): void
    {
        $this->assertSame($name, CurrentEvent::resolve($person, $selectedId)?->name);
    }
}
