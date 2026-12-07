<?php

namespace Tests\Feature\Manage;

use App\Actions\AssignDepartment;
use App\Models\Area;
use App\Models\Department;
use App\Models\Event;
use App\Models\Person;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * A new area comes with its department (ADR-007, D28): the association's
 * department of the same normalized name, unless the edition already uses
 * it; otherwise a new one. Renaming keeps it.
 *
 * @see docs/review/03-roadmap.md step 5.2
 */
class AreaDepartmentOnCreateTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $edition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->edition = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2027']);
    }

    public function test_a_known_name_takes_its_department()
    {
        $lastYear = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2026']);
        $kitchen = (new AssignDepartment)(Area::factory()->for($lastYear)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina']));

        $this->add(' cucina ');

        $this->assertSame($kitchen->id, $this->created()->department_id);
        $this->assertSame(1, Department::query()->count());
    }

    public function test_a_new_name_makes_a_new_department()
    {
        $this->add('Griglia   mobile', 'logistics');

        $department = $this->created()->department;
        $this->assertSame('Griglia mobile', $department->name);
        $this->assertSame('logistics', $department->family->value);
        $this->assertSame($this->tenant->id, $department->tenant_id);
    }

    public function test_a_second_same_named_area_of_one_edition_gets_another_department()
    {
        $this->add('Bar');
        $this->add('Bar');

        $areas = $this->edition->areas()->orderBy('id')->get();
        $this->assertCount(2, $areas);
        $this->assertNotNull($areas[0]->department_id);
        $this->assertNotSame($areas[0]->department_id, $areas[1]->department_id);
    }

    public function test_another_associations_department_is_never_taken()
    {
        $theirs = Department::factory()->for(Tenant::factory())->create(['name' => 'Cucina']);

        $this->add('Cucina');

        $this->assertNotSame($theirs->id, $this->created()->department_id);
        $this->assertSame($this->tenant->id, $this->created()->department->tenant_id);
    }

    public function test_renaming_keeps_the_department()
    {
        $this->add('Cucina');
        $area = $this->created();

        $this->actingAs($this->organizer)
            ->put("/areas/{$area->id}", ['name' => 'Cucina centrale', 'family' => 'food_service'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Cucina centrale', $area->fresh()->name);
        $this->assertSame($area->department_id, $area->fresh()->department_id);
    }

    /**
     * The area and its department are one write: an area never stays
     * without one.
     */
    public function test_an_area_whose_department_fails_is_not_created()
    {
        Department::creating(fn () => throw new RuntimeException('No department today.'));

        $this->actingAs($this->organizer)
            ->post("/events/{$this->edition->id}/areas", ['name' => 'Cucina', 'family' => 'food_service'])
            ->assertServerError();

        $this->assertSame(0, $this->edition->areas()->count());
    }

    private function add(string $name, string $family = 'food_service'): void
    {
        $this->actingAs($this->organizer)
            ->post("/events/{$this->edition->id}/areas", ['name' => $name, 'family' => $family])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    private function created(): Area
    {
        return $this->edition->areas()->latest('id')->firstOrFail();
    }
}
