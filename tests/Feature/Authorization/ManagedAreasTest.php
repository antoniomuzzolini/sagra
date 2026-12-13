<?php

namespace Tests\Feature\Authorization;

use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Phase;
use App\Models\Tenant;
use App\Support\Access;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Which areas are a person's (ADR-005, D19): the rule every management
 * check reads. The organizer's are every area of the association, a
 * responsabile's the areas of their roles, in every edition. Each case runs
 * on the person and on the request's Access, which must give the same
 * answer.
 *
 * They read them all; they change them while the role's edition is open,
 * until 30 days after its last day (D27): Access::runsArea(), here and in
 * AccessTest.
 *
 * @see docs/review/03-roadmap.md steps 9 (prima del cambio), 9.1 and 9.4
 */
class ManagedAreasTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    /** @var array<string, Area> */
    private array $areas;

    /** @var array<string, Person> */
    private array $people;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $past = Event::factory()->for($this->tenant)->create(['name' => 'Sagra passata']);
        $current = Event::factory()->for($this->tenant)->create(['name' => 'Sagra corrente']);
        // The past edition ended 60 days ago, the current one is next week.
        Phase::factory()->create(['event_id' => $past->id, 'starts_on' => today()->subDays(62), 'ends_on' => today()->subDays(60)]);
        Phase::factory()->create(['event_id' => $current->id, 'starts_on' => today()->addWeek(), 'ends_on' => today()->addWeek()->addDays(2)]);
        $other = Area::factory()->create(['name' => 'Area di un\'altra associazione']);

        $this->areas = [
            'past' => Area::factory()->for($past)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina passata']),
            'cucina' => Area::factory()->for($current)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina']),
            'bar' => Area::factory()->for($current)->create(['tenant_id' => $this->tenant->id, 'name' => 'Bar']),
            'other' => $other,
        ];

        $person = fn (array $attributes = []) => Person::factory()->create(['tenant_id' => $this->tenant->id, ...$attributes]);
        $this->people = [
            'organizer' => $person(['is_organizer' => true]),
            'cucina' => $person(),
            'both' => $person(),
            'ex' => $person(),
            'volunteer' => $person(),
            'stranger' => Person::factory()->organizer()->create(['tenant_id' => $other->tenant_id]),
        ];

        $this->role('cucina', 'cucina');
        $this->role('both', 'bar');
        $this->role('both', 'past');
        $this->role('ex', 'past');
    }

    private function role(string $person, string $area): void
    {
        PersonRole::factory()->create(['person_id' => $this->people[$person]->id, 'area_id' => $this->areas[$area]->id]);
    }

    /**
     * The two ways to ask: the person, or the request's Access.
     *
     * @return array<string, array{Closure(Person): array{ids: list<int>, manages: Closure(int): bool}}>
     */
    public static function askers(): array
    {
        return [
            'the person' => [fn (Person $person) => [
                'ids' => $person->managedAreaIds()->all(),
                'manages' => fn (int $areaId) => $person->managesArea($areaId),
            ]],
            'the access' => [function (Person $person) {
                $access = Access::forPerson($person);

                return [
                    'ids' => $access->managedAreaIds()->all(),
                    'manages' => fn (int $areaId) => $access->managesArea($areaId),
                ];
            }],
        ];
    }

    /**
     * @param  list<string>  $expected  area keys
     */
    private function assertManages(Closure $ask, string $person, array $expected): void
    {
        $answer = $ask($this->people[$person]->fresh());

        $this->assertEqualsCanonicalizing(
            array_map(fn (string $key) => $this->areas[$key]->id, $expected),
            $answer['ids'],
            "{$person}: managed area ids",
        );
        foreach ($this->areas as $key => $area) {
            $this->assertSame(in_array($key, $expected, true), $answer['manages']($area->id), "{$person} manages {$key}");
        }
    }

    /**
     * @param  list<string>  $expected  area keys
     */
    private function assertRuns(string $person, array $expected): void
    {
        $access = Access::forPerson($this->people[$person]->fresh());

        foreach ($this->areas as $key => $area) {
            $this->assertSame(in_array($key, $expected, true), $access->runsArea($area->id), "{$person} runs {$key}");
        }
    }

    #[DataProvider('askers')]
    public function test_the_organizer_runs_every_area_of_the_association_in_every_edition(Closure $ask)
    {
        $this->assertManages($ask, 'organizer', ['past', 'cucina', 'bar']);
        $this->assertRuns('organizer', ['past', 'cucina', 'bar']);
    }

    #[DataProvider('askers')]
    public function test_an_area_manager_runs_the_areas_of_their_roles(Closure $ask)
    {
        $this->assertManages($ask, 'cucina', ['cucina']);
        $this->assertRuns('cucina', ['cucina']);
    }

    /**
     * Both are theirs to read; the one of the edition that closed, not to
     * change (D27).
     */
    #[DataProvider('askers')]
    public function test_roles_in_two_editions_add_up(Closure $ask)
    {
        $this->assertManages($ask, 'both', ['bar', 'past']);
        $this->assertRuns('both', ['bar']);
    }

    #[DataProvider('askers')]
    public function test_a_volunteer_runs_nothing(Closure $ask)
    {
        $this->assertManages($ask, 'volunteer', []);
        $this->assertRuns('volunteer', []);
    }

    #[DataProvider('askers')]
    public function test_the_organizer_of_another_association_runs_only_its_own_areas(Closure $ask)
    {
        $this->assertManages($ask, 'stranger', ['other']);
        $this->assertRuns('stranger', ['other']);
    }

    #[DataProvider('askers')]
    public function test_an_area_that_does_not_exist_is_run_by_no_one(Closure $ask)
    {
        foreach (array_keys($this->people) as $person) {
            $this->assertFalse($ask($this->people[$person]->fresh())['manages'](999_999), $person);
            $this->assertFalse(Access::forPerson($this->people[$person]->fresh())->runsArea(999_999), $person);
        }
    }

    /**
     * D27: the role gives access while its edition runs, plus 30 days;
     * then the area stays theirs to read, and they run none. Was
     * test_bug_adr005_past_role_still_runs_its_past_area.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    #[DataProvider('askers')]
    public function test_a_past_role_reads_its_past_area_and_runs_none(Closure $ask)
    {
        $this->assertManages($ask, 'ex', ['past']);
        $this->assertRuns('ex', []);
    }
}
