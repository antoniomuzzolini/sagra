<?php

namespace Tests\Feature\Identity;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The organizer deletes a person from /people (ADR-010). Unlike erasure,
 * which anonymizes (ErasureTest), this is a bare soft delete: the personal
 * data and the commitments stay, and nothing protects the last organizer.
 * Step 1.4 makes it the same erasure.
 *
 * @see docs/review/03-roadmap.md step 0.9
 */
class OrganizerDeletePersonTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id]);
    }

    /**
     * @see docs/review/03-roadmap.md step 1.4
     */
    public function test_bug_adr010_organizer_delete_keeps_pii_and_commitments()
    {
        $event = Event::factory()->for($this->tenant)->create();
        $area = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id]);
        $shift = Shift::factory()->for($area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => now()->addDays(5)->setTime(18, 0),
            'ends_at' => now()->addDays(5)->setTime(22, 0),
        ]);

        $person = Person::factory()->withPassword()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Mario Rossi',
            'phone' => '+39 333 1112222',
            'email' => 'mario@example.com',
            'notification_preferences' => ['seat_freed' => false],
        ]);
        $signup = ShiftSignup::factory()->assigned()->for($shift)->for($person)->create(['tenant_id' => $this->tenant->id]);
        PersonRole::factory()->for($person)->create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $event->id,
            'role' => Role::AreaManager,
            'area_id' => $area->id,
        ]);
        $person->updatePushSubscription('https://push.test/endpoint', 'key', 'auth');
        $person->createMagicLink();
        $person->createPasswordToken();
        $before = $person->fresh()->only(['name', 'phone', 'email', 'password', 'notification_preferences']);

        $this->actingAs($this->organizer)->delete("/people/{$person->id}")->assertRedirect();

        $this->assertSoftDeleted($person);
        $deleted = Person::withTrashed()->findOrFail($person->id);

        // The personal data stays on the row.
        $this->assertSame('Mario Rossi', $before['name']);
        $this->assertSame($before, $deleted->only(array_keys($before)));

        // The commitments stay: still assigned to the future shift, still
        // manager of the area, still subscribed to push.
        $this->assertModelExists($signup);
        $this->assertSame(1, $shift->signups()->where('person_id', $person->id)->count());
        $this->assertSame(1, PersonRole::query()->where('person_id', $person->id)->count());
        $this->assertSame(1, $deleted->pushSubscriptions()->count());

        // Control: the ways in are revoked.
        $this->assertSame(0, $deleted->magicLinks()->count());
        $this->assertSame(0, $deleted->passwordTokens()->count());
    }

    /**
     * Settings and /me/erase refuse this (ProfileUpdateTest, ErasureTest).
     *
     * @see docs/review/03-roadmap.md step 1.4
     */
    public function test_bug_adr010_the_last_organizer_can_delete_themselves_via_people()
    {
        $this->assertTrue($this->organizer->isLastOrganizer());

        $this->actingAs($this->organizer)->delete("/people/{$this->organizer->id}")->assertRedirect();

        $this->assertSoftDeleted($this->organizer);
        $this->assertTrue(
            Person::query()->where('tenant_id', $this->tenant->id)->where('is_organizer', true)->doesntExist(),
            'The tenant is left with no organizer.'
        );
    }
}
