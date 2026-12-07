<?php

namespace Tests\Feature\Core;

use App\Models\Area;
use App\Models\Department;
use App\Models\Event;
use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The schema of the stable departments (ADR-007, D28), before anything uses
 * it: an edition's area may point at its association's department, once per
 * edition. Each violation is the test's last statement: on PostgreSQL it
 * aborts the test's transaction.
 *
 * @see docs/review/03-roadmap.md step 5.1
 */
class DepartmentSchemaTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Department $kitchen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->kitchen = Department::factory()->for($this->tenant)->create(['name' => 'Cucina']);
    }

    public function test_the_same_department_runs_through_the_editions()
    {
        $lastYear = $this->area($this->edition('Sagra 2026'), $this->kitchen);
        $thisYear = $this->area($this->edition('Sagra 2027'), $this->kitchen);

        $this->assertTrue($thisYear->department->is($this->kitchen));
        $this->assertEqualsCanonicalizing([$lastYear->id, $thisYear->id], $this->kitchen->areas()->pluck('id')->all());
    }

    public function test_a_department_appears_once_per_edition()
    {
        $edition = $this->edition('Sagra 2027');
        $this->area($edition, $this->kitchen);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->area($edition, $this->kitchen);
    }

    /**
     * Every area has none until step 5.2, and an edition has many.
     */
    public function test_areas_without_a_department_never_collide()
    {
        $edition = $this->edition('Sagra 2027');
        $this->area($edition);
        $this->area($edition);

        $this->assertSame(2, $edition->areas()->whereNull('department_id')->count());
    }

    /**
     * The key carries tenant_id: a bulk update that skips the models is held
     * to it too.
     */
    public function test_an_area_cannot_point_at_another_associations_department()
    {
        $area = $this->area($this->edition('Sagra 2027'));
        $theirs = Department::factory()->for(Tenant::factory())->create(['name' => 'Cucina']);

        $this->expectException(QueryException::class);
        Area::query()->whereKey($area->id)->update(['department_id' => $theirs->id]);
    }

    public function test_a_department_nobody_uses_can_be_deleted()
    {
        $this->kitchen->delete();

        $this->assertModelMissing($this->kitchen);
    }

    public function test_a_department_in_use_cannot_be_deleted()
    {
        $this->area($this->edition('Sagra 2027'), $this->kitchen);

        $this->expectException(QueryException::class);
        $this->kitchen->delete();
    }

    /**
     * Deleting the tenant cascades to areas and departments alike, and the
     * key between them doesn't stand in the way.
     */
    public function test_deleting_the_association_takes_its_departments_along()
    {
        $this->area($this->edition('Sagra 2027'), $this->kitchen);
        $other = Department::factory()->for(Tenant::factory())->create();

        $this->tenant->delete();

        $this->assertModelMissing($this->kitchen);
        $this->assertSame(0, Area::query()->where('tenant_id', $this->tenant->id)->count());
        $this->assertModelExists($other);
    }

    private function edition(string $name): Event
    {
        return Event::factory()->for($this->tenant)->create(['name' => $name]);
    }

    private function area(Event $edition, ?Department $department = null): Area
    {
        return Area::factory()->for($edition)->create([
            'tenant_id' => $this->tenant->id,
            'department_id' => $department?->id,
        ]);
    }
}
