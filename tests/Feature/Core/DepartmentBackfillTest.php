<?php

namespace Tests\Feature\Core;

use App\Actions\AssignDepartment;
use App\Models\Area;
use App\Models\Department;
use App\Models\Event;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * departments:backfill (ADR-007, D28, D41): the areas made before step 5.2
 * get their department by the rule new areas follow, grouped by normalized
 * name within the association, never two of one edition together.
 *
 * @see docs/review/03-roadmap.md step 5.2
 */
class DepartmentBackfillTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Pro Loco Borgo']);
    }

    public function test_the_same_name_across_editions_makes_one_department()
    {
        $old = $this->area('Sagra 2025', 'Cucina');
        $new = $this->area('Sagra 2026', 'Cucina');

        $this->artisan('departments:backfill')
            ->expectsOutputToContain('2 areas without a department, 1 new departments; 0 areas left without one.')
            ->doesntExpectOutputToContain('mbiguous')
            ->assertSuccessful();

        $department = Department::query()->sole();
        $this->assertSame('Cucina', $department->name);
        $this->assertSame($department->id, $old->fresh()->department_id);
        $this->assertSame($department->id, $new->fresh()->department_id);
    }

    public function test_case_and_spaces_dont_tell_departments_apart()
    {
        $this->area('Sagra 2025', 'Cucina centrale');
        // A non-breaking space, as a phone keyboard may type it.
        $this->area('Sagra 2026', "Cucina\u{00A0}centrale");
        $this->area('Sagra 2027', '  cucina   CENTRALE ');

        $this->artisan('departments:backfill')->assertSuccessful();

        // Named after the oldest area.
        $this->assertSame(['Cucina centrale'], Department::query()->pluck('name')->all());
        $this->assertSame(0, Area::query()->whereNull('department_id')->count());
    }

    public function test_two_same_named_areas_of_one_edition_make_two_departments_and_a_warning()
    {
        $first = $this->area('Sagra 2026', 'Bar');
        $second = $this->area('Sagra 2026', 'Bar');
        $later = $this->area('Sagra 2027', 'Bar');

        $this->artisan('departments:backfill', ['--dry-run' => true])
            ->expectsOutputToContain('Ambiguous groups, one name in more departments:')
            ->expectsOutputToContain('1 ambiguous groups: before the real run, rename the same-named areas of each edition listed')
            ->assertSuccessful();

        $this->artisan('departments:backfill')
            ->expectsOutputToContain('Ambiguous groups, one name in more departments:')
            ->expectsOutputToContain('1 ambiguous groups: one name in more departments, listed above.')
            ->assertSuccessful();

        $this->assertSame(2, Department::query()->count());
        $this->assertNotSame($first->fresh()->department_id, $second->fresh()->department_id);
        // The next edition's Bar joins the oldest of the two.
        $this->assertSame($first->fresh()->department_id, $later->fresh()->department_id);
    }

    public function test_a_dry_run_reports_and_writes_nothing()
    {
        $this->area('Sagra 2025', 'Cucina');
        $this->area('Sagra 2026', 'Cucina');

        $this->artisan('departments:backfill', ['--dry-run' => true])
            ->expectsTable(['Association', 'Department', 'New', 'Areas'], [
                ['Pro Loco Borgo', 'Cucina', 'yes', 'Sagra 2025: Cucina; Sagra 2026: Cucina'],
            ])
            ->expectsOutputToContain('2 areas without a department, 1 new departments; 0 areas left without one.')
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->doesntExpectOutputToContain('mbiguous')
            ->assertSuccessful();

        $this->assertSame(0, Department::query()->count());
        $this->assertSame(2, Area::query()->whereNull('department_id')->count());
    }

    /**
     * After the deploy and before the backfill, the form already gives new
     * areas a department: the old areas join it.
     */
    public function test_departments_the_form_already_made_are_kept()
    {
        $old = $this->area('Sagra 2025', 'Cucina');
        $made = (new AssignDepartment)($this->area('Sagra 2027', 'Cucina'));

        $this->artisan('departments:backfill')
            ->expectsOutputToContain('1 areas without a department, 0 new departments; 0 areas left without one.')
            ->assertSuccessful();

        $this->assertSame($made->id, $old->fresh()->department_id);
        $this->assertSame(1, Department::query()->count());
    }

    public function test_associations_never_share_a_department()
    {
        $ours = $this->area('Sagra 2026', 'Cucina');
        $other = Tenant::factory()->create();
        $theirs = Area::factory()->for(Event::factory()->for($other))->create(['tenant_id' => $other->id, 'name' => 'Cucina']);

        $this->artisan('departments:backfill')->assertSuccessful();

        $this->assertSame($this->tenant->id, $ours->fresh()->department->tenant_id);
        $this->assertSame($other->id, $theirs->fresh()->department->tenant_id);
    }

    public function test_a_second_run_finds_nothing_to_do()
    {
        $this->area('Sagra 2025', 'Cucina');
        $this->artisan('departments:backfill')->assertSuccessful();

        $this->artisan('departments:backfill')
            ->expectsOutputToContain('0 areas without a department, 0 new departments; 0 areas left without one.')
            ->assertSuccessful();

        $this->assertSame(1, Department::query()->count());
    }

    private function area(string $edition, string $name): Area
    {
        $event = Event::query()->firstOrCreate(['tenant_id' => $this->tenant->id, 'name' => $edition]);

        return Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id, 'name' => $name]);
    }
}
