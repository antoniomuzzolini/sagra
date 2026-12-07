<?php

namespace Tests\Feature\Concurrency;

use App\Actions\AssignDepartment;
use App\Models\Area;
use App\Models\Department;
use App\Models\Event;
use App\Models\Person;
use App\Models\Tenant;
use PHPUnit\Framework\Attributes\Group;
use Tests\ConcurrencyTestCase;

/**
 * Two areas of one association created at once (ADR-007, D28, ADR-012):
 * AssignDepartment locks the association, so the second one sees the
 * first one's department. Each child sleeps twice: once its area is in,
 * so both hold the association's FOR KEY SHARE before either locks it (a
 * FOR UPDATE lock would deadlock), and after choosing its department, so
 * without the lock the two would choose blind.
 *
 * @see docs/review/03-roadmap.md step 5.2
 */
#[Group('pgsql')]
class AreaDepartmentRaceTest extends ConcurrencyTestCase
{
    private Tenant $tenant;

    private Person $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
    }

    public function test_two_editions_adding_the_same_new_name_share_one_department()
    {
        $editions = [
            Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2027']),
            Event::factory()->for($this->tenant)->create(['name' => 'Sagra di Natale 2027']),
        ];

        $statuses = $this->inParallel(2, fn (int $i) => $this->add($editions[$i], 'Cucina'));

        $this->assertSame([302, 302], $statuses);
        $this->assertSame(1, Department::query()->count());
        $this->assertSame([Department::query()->sole()->id], Area::query()->distinct()->pluck('department_id')->all());
    }

    public function test_one_edition_adding_a_known_name_twice_takes_it_once()
    {
        $lastYear = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2026']);
        $bar = (new AssignDepartment)(Area::factory()->for($lastYear)->create(['tenant_id' => $this->tenant->id, 'name' => 'Bar']));
        $edition = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2027']);

        $statuses = $this->inParallel(2, fn () => $this->add($edition, 'Bar'));

        $this->assertSame([302, 302], $statuses);
        $departments = $edition->areas()->pluck('department_id');
        $this->assertCount(2, $departments->unique());
        $this->assertContains($bar->id, $departments);
    }

    private function add(Event $edition, string $name): int
    {
        Area::created(fn () => usleep(300_000));
        Area::updating(fn () => usleep(300_000));

        return $this->actingAs($this->organizer)
            ->post("/events/{$edition->id}/areas", ['name' => $name, 'family' => 'food_service'])
            ->getStatusCode();
    }
}
