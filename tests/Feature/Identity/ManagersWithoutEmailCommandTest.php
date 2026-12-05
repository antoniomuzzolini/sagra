<?php

namespace Tests\Feature\Identity;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * people:managers-without-email lists the area managers who cannot get an
 * account yet (D26), to sort out by hand with the organizer.
 *
 * @see docs/review/03-roadmap.md step 1.9
 */
class ManagersWithoutEmailCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_lists_the_managers_without_an_email()
    {
        $tenant = Tenant::factory()->create(['name' => 'Pro Loco Borgo']);
        $area = Area::factory()->for(Event::factory()->for($tenant)->state(['name' => 'Sagra 2027']))->create(['tenant_id' => $tenant->id, 'name' => 'Cucina']);
        $this->manager($area, ['name' => 'Luigi Senzamail', 'email' => null, 'phone' => '+39 333 1112223']);
        $this->manager($area, ['name' => 'Anna Conmail', 'email' => 'anna@example.com']);
        $this->manager($area, ['name' => 'Ex Responsabile', 'email' => null])->delete();
        Person::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Volontario Senzamail', 'email' => null]);

        $this->artisan('people:managers-without-email')
            ->expectsTable(['Association', 'Person', 'Phone', 'Areas'], [
                ['Pro Loco Borgo', 'Luigi Senzamail', '+39 333 1112223', 'Cucina (Sagra 2027)'],
            ])
            ->expectsOutput('1 area managers have no email: add one with the organizer, then invite them to an account.')
            ->assertSuccessful();
    }

    public function test_it_says_so_when_every_manager_has_an_email()
    {
        $tenant = Tenant::factory()->create();
        $area = Area::factory()->for(Event::factory()->for($tenant))->create(['tenant_id' => $tenant->id]);
        $this->manager($area, ['email' => 'anna@example.com']);

        $this->artisan('people:managers-without-email')
            ->expectsOutput('Every area manager has an email.')
            ->assertSuccessful();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function manager(Area $area, array $attributes): Person
    {
        $person = Person::factory()->create(['tenant_id' => $area->tenant_id, ...$attributes]);
        PersonRole::factory()->for($person)->create([
            'tenant_id' => $area->tenant_id,
            'event_id' => $area->event_id,
            'role' => Role::AreaManager,
            'area_id' => $area->id,
        ]);

        return $person;
    }
}
