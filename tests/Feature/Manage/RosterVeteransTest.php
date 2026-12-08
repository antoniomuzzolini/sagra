<?php

namespace Tests\Feature\Manage;

use App\Actions\AssignDepartment;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The department's veterans in the area manager's roster (D28): who worked
 * in the department in one of the three editions before the current one,
 * flagged as such, contacts masked and shown through "mostra" like
 * everyone else's. The three editions go by date; a later edition, or one
 * with no dates yet, is not a past one. The department decides, not the
 * name, and an area without a department has no veterans.
 *
 * @see docs/review/03-roadmap.md step 5.5
 */
class RosterVeteransTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $manager;

    /** The 2027 Cucina, which the manager runs. */
    private Area $kitchen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-01 10:00');

        $this->tenant = Tenant::factory()->create();
        $this->kitchen = $this->kitchenOf($this->edition('Sagra 2027', '2027-07-02'));

        $this->manager = Person::factory()->withPassword()->for($this->tenant)->create(['name' => 'Responsabile']);
        PersonRole::factory()->for($this->manager)->create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $this->kitchen->event_id,
            'role' => Role::AreaManager,
            'area_id' => $this->kitchen->id,
        ]);
    }

    /**
     * The editions are made out of order, so their ids don't follow their
     * dates; another association's editions, right before 2027, don't
     * count either.
     */
    public function test_the_roster_reaches_back_three_editions_by_date()
    {
        $kitchens = [];
        foreach (['2026', '2023', '2025', '2022', '2024'] as $year) {
            $kitchens[$year] = $this->kitchenOf($this->edition("Sagra {$year}", "{$year}-07-03"));
        }
        $other = Tenant::factory()->create();
        foreach (['2026-09-01', '2026-10-01'] as $startsOn) {
            $this->edition('Altra sagra', $startsOn, $other);
        }

        $cooks = array_map(fn (Area $kitchen) => $this->workedIn($kitchen), $kitchens);
        $regular = $this->workedIn($kitchens['2026']);
        $this->signUp($regular, $this->kitchen);
        $newcomer = $this->workedIn($this->kitchen);

        $this->assertRoster([
            $this->manager->id => false,
            $regular->id => false,
            $newcomer->id => false,
            $cooks['2026']->id => true,
            $cooks['2025']->id => true,
            $cooks['2024']->id => true,
        ]);
    }

    public function test_later_and_undated_editions_are_not_past_ones()
    {
        $lastYear = $this->workedIn($this->kitchenOf($this->edition('Sagra 2026', '2026-07-03')));
        $this->workedIn($this->kitchenOf($this->edition('Sagra 2028', '2028-07-07')));
        $this->workedIn($this->kitchenOf($this->edition('Sagra da fissare', null)));

        $this->assertRoster([$this->manager->id => false, $lastYear->id => true]);
    }

    /**
     * Last year's grill kept the kitchen's department through a rename;
     * last year's second Cucina had a department of its own.
     */
    public function test_the_department_decides_not_the_name()
    {
        $lastYear = $this->edition('Sagra 2026', '2026-07-03');
        $grill = Area::factory()->for($lastYear)->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Griglia',
            'department_id' => $this->kitchen->department_id,
        ]);
        $this->kitchenOf($lastYear);
        $namesake = $this->kitchenOf($lastYear);
        $this->assertNotSame($this->kitchen->department_id, $namesake->department_id);

        $griller = $this->workedIn($grill);
        $this->workedIn($namesake);

        $this->assertRoster([$this->manager->id => false, $griller->id => true]);
    }

    /**
     * An area made before the backfill counts for itself, as for "your
     * areas" (step 5.3): its namesake of last year brings no one.
     */
    public function test_an_area_without_a_department_has_no_veterans()
    {
        $parking = Area::factory()->for($this->kitchen->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Parcheggio']);
        PersonRole::factory()->for($this->manager)->create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $parking->event_id,
            'role' => Role::AreaManager,
            'area_id' => $parking->id,
        ]);
        $lastYear = $this->edition('Sagra 2026', '2026-07-03');
        $this->workedIn(Area::factory()->for($lastYear)->create(['tenant_id' => $this->tenant->id, 'name' => 'Parcheggio']));
        $this->workedIn(Area::factory()->for($lastYear)->create(['tenant_id' => $this->tenant->id, 'name' => 'Pesca']));

        $this->assertRoster([$this->manager->id => false]);
    }

    public function test_mostra_shows_a_veterans_contacts_and_no_one_further_back()
    {
        $veteran = $this->workedIn($this->kitchenOf($this->edition('Sagra 2024', '2024-07-03')), [
            'phone' => '+39 333 7654321',
            'email' => 'veterano@example.com',
        ]);
        foreach (['2025', '2026'] as $year) {
            $this->edition("Sagra {$year}", "{$year}-07-03");
        }
        $tooOld = $this->workedIn($this->kitchenOf($this->edition('Sagra 2023', '2023-07-03')));

        $this->actingAs($this->manager)->get('/manage/people')->assertOk()->assertInertia(function (Assert $page) use ($veteran) {
            $row = collect($page->toArray()['props']['people'])->firstWhere('id', $veteran->id);

            $this->assertSame('+•• ••• ••••321', $row['phone']);
            $this->assertSame('v•••@example.com', $row['email']);
            $this->assertTrue($row['contactHidden']);
        });

        $this->getJson("/manage/people/{$veteran->id}/contact")
            ->assertOk()
            ->assertExactJson(['phone' => '+39 333 7654321', 'email' => 'veterano@example.com']);
        $this->getJson("/manage/people/{$tooOld->id}/contact")->assertNotFound();
    }

    /**
     * The manager's roster is exactly $expected: person id => veteran.
     *
     * @param  array<int, bool>  $expected
     */
    private function assertRoster(array $expected): void
    {
        $rows = $this->actingAs($this->manager)->get('/manage/people')->assertOk()
            ->viewData('page')['props']['people'];
        ksort($expected);

        $this->assertSame($expected, collect($rows)->mapWithKeys(fn (array $row) => [$row['id'] => $row['veteran']])->sortKeys()->all());
    }

    private function edition(string $name, ?string $startsOn, ?Tenant $tenant = null): Event
    {
        $tenant ??= $this->tenant;
        $edition = Event::factory()->for($tenant)->create(['name' => $name]);
        if ($startsOn !== null) {
            $edition->phases()->create([
                'tenant_id' => $tenant->id,
                'type' => 'service',
                'starts_on' => $startsOn,
                'ends_on' => $startsOn,
            ]);
        }

        return $edition;
    }

    /**
     * A Cucina in $edition, with the department the area form would give it.
     */
    private function kitchenOf(Event $edition): Area
    {
        $kitchen = Area::factory()->for($edition)->create(['tenant_id' => $edition->tenant_id, 'name' => 'Cucina']);
        (new AssignDepartment)($kitchen);

        return $kitchen->fresh();
    }

    /**
     * A new person, assigned to a shift of $area.
     */
    private function workedIn(Area $area, array $attributes = []): Person
    {
        $person = Person::factory()->for($this->tenant)->create(['email' => fake()->unique()->safeEmail(), ...$attributes]);
        $this->signUp($person, $area);

        return $person;
    }

    private function signUp(Person $person, Area $area): void
    {
        $shift = Shift::factory()->for($area)->create([
            'tenant_id' => $area->tenant_id,
            'starts_at' => '2026-07-04 18:00',
            'ends_at' => '2026-07-04 22:00',
        ]);
        ShiftSignup::factory()->assigned()->for($shift)->for($person)->create();
    }
}
