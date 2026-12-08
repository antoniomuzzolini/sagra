<?php

namespace Tests\Feature\Manage;

use App\Enums\Role;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Phase;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Contacts in the area manager's roster (ADR-010 point 4, step 7): masked,
 * and shown one person at a time through "mostra", which leaves a log line
 * naming who looked and whom. The organizer's roster keeps them in clear.
 *
 * @see docs/review/03-roadmap.md step 7
 */
class RosterContactsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $manager;

    private Person $volunteer;

    private Area $area;

    private Area $otherArea;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $event = Event::factory()->for($this->tenant)->create();
        $this->area = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina']);
        $this->otherArea = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Bar']);

        $this->manager = Person::factory()->withPassword()->for($this->tenant)->create();
        PersonRole::factory()->for($this->manager)->for($event)->create([
            'tenant_id' => $this->tenant->id,
            'role' => Role::AreaManager,
            'area_id' => $this->area->id,
        ]);

        $this->volunteer = $this->signedUp($this->area, ['name' => 'Anna Ricci', 'phone' => '+39 333 1234567', 'email' => 'anna.ricci@example.com']);
    }

    public function test_the_manager_roster_masks_the_contacts()
    {
        $short = $this->signedUp($this->area, ['name' => 'Dario Corto', 'phone' => '12 34', 'email' => null]);
        $nameOnly = $this->signedUp($this->area, ['name' => 'Carla Neri', 'phone' => null, 'email' => null]);

        $response = $this->actingAs($this->manager)->get('/manage/people')->assertOk();

        $response->assertInertia(function (Assert $page) use ($short, $nameOnly) {
            $rows = collect($page->toArray()['props']['people'])->keyBy('id');

            // The last three digits and the domain, enough to tell people apart.
            $this->assertSame('+•• ••• ••••567', $rows[$this->volunteer->id]['phone']);
            $this->assertSame('a•••@example.com', $rows[$this->volunteer->id]['email']);
            $this->assertTrue($rows[$this->volunteer->id]['contactHidden']);
            // Too few digits to keep any.
            $this->assertSame('•• ••', $rows[$short->id]['phone']);
            // Nothing to show.
            $this->assertNull($rows[$nameOnly->id]['phone']);
            $this->assertNull($rows[$nameOnly->id]['email']);
            $this->assertFalse($rows[$nameOnly->id]['contactHidden']);
        });

        // Neither contact reaches the page in clear.
        $response->assertDontSee('1234567')->assertDontSee('anna.ricci@');
    }

    public function test_mostra_returns_the_contacts_and_logs_who_looked()
    {
        Log::spy();

        $this->actingAs($this->manager)->getJson("/manage/people/{$this->volunteer->id}/contact")
            ->assertOk()
            ->assertExactJson(['phone' => '+39 333 1234567', 'email' => 'anna.ricci@example.com'])
            ->assertHeader('Cache-Control', 'no-store, private');

        Log::shouldHaveReceived('info')->once()->with('Roster contact shown', [
            'actor' => $this->manager->id,
            'person' => $this->volunteer->id,
        ]);
    }

    public function test_mostra_answers_404_outside_the_roster()
    {
        Log::spy();
        $elsewhere = $this->signedUp($this->otherArea, ['name' => 'Bruno Bar', 'phone' => '+39 333 7654321']);
        // Organizers are not in the roster, even when they work in the area.
        $organizer = $this->signedUp($this->area, ['name' => 'Olga Organizza', 'is_organizer' => true, 'phone' => '+39 333 1111111']);
        $stranger = Person::factory()->create(['phone' => '+39 333 0000000']);

        foreach ([$elsewhere, $organizer, $stranger] as $person) {
            $this->actingAs($this->manager)->getJson("/manage/people/{$person->id}/contact")->assertNotFound();
        }

        Log::shouldNotHaveReceived('info');
    }

    public function test_mostra_follows_the_edition_of_the_roster()
    {
        // The manager also ran an area last year: its volunteers are in that
        // edition's roster, not in the current one, and so is "mostra".
        $past = Event::factory()->for($this->tenant)->create();
        Phase::factory()->create(['event_id' => $past->id, 'starts_on' => now()->subYear()->toDateString(), 'ends_on' => now()->subYear()->toDateString()]);
        $pastArea = Area::factory()->for($past)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina 2025']);
        PersonRole::factory()->for($this->manager)->for($past)->create([
            'tenant_id' => $this->tenant->id,
            'role' => Role::AreaManager,
            'area_id' => $pastArea->id,
        ]);
        $lastYear = $this->signedUp($pastArea, ['name' => 'Ugo Passato', 'phone' => '+39 333 2222222']);

        $this->actingAs($this->manager)->getJson("/manage/people/{$lastYear->id}/contact")->assertNotFound();

        $this->actingAs($this->manager)
            ->post('/current-event', ['event_id' => $past->id])
            ->assertRedirect();
        $this->actingAs($this->manager)->getJson("/manage/people/{$lastYear->id}/contact")
            ->assertOk()
            ->assertJsonPath('phone', '+39 333 2222222');
    }

    public function test_a_volunteer_cannot_use_mostra()
    {
        $this->actingAs($this->volunteer)->getJson("/manage/people/{$this->volunteer->id}/contact")->assertForbidden();
    }

    public function test_the_organizer_roster_keeps_the_contacts_in_clear()
    {
        $organizer = Person::factory()->organizer()->for($this->tenant)->create();

        $this->actingAs($organizer)->get('/people')->assertOk()->assertInertia(function (Assert $page) {
            $row = collect($page->toArray()['props']['people'])->firstWhere('id', $this->volunteer->id);

            $this->assertSame('+39 333 1234567', $row['phone']);
            $this->assertSame('anna.ricci@example.com', $row['email']);
            $this->assertFalse($row['contactHidden']);
        });
    }

    /**
     * A person of the tenant with an assigned shift in $area.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function signedUp(Area $area, array $attributes): Person
    {
        $person = Person::factory()->for($this->tenant)->create($attributes);
        $shift = Shift::factory()->for($area)->create(['tenant_id' => $this->tenant->id]);
        ShiftSignup::factory()->create(['shift_id' => $shift->id, 'person_id' => $person->id, 'status' => SignupStatus::Assigned]);

        return $person;
    }
}
