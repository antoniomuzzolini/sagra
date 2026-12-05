<?php

namespace Tests\Feature\Identity;

use App\Actions\ErasePerson;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\SeatFreed;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The organizer deletes a person from /people (ADR-010). Since step 1.4 it
 * is the same erasure as /me/erase (ErasePerson, D34): the personal data
 * goes, the future commitments go and the area hears of the freed seat, and
 * the last organizer stays.
 *
 * @see docs/review/03-roadmap.md step 0.9
 * @see docs/review/03-roadmap.md step 1.4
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
     * Was test_bug_adr010_organizer_delete_keeps_pii_and_commitments: the
     * row was soft-deleted with its name, contacts, password and
     * preferences, still assigned to the future shift, still manager of the
     * area and still subscribed to push.
     */
    public function test_organizer_delete_anonymizes_and_frees_the_seat()
    {
        Notification::fake();

        $event = Event::factory()->for($this->tenant)->create();
        $area = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id]);
        $shift = Shift::factory()->for($area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => now()->addDays(5)->setTime(18, 0),
            'ends_at' => now()->addDays(5)->setTime(22, 0),
            'needed_people' => 1,
        ]);
        // Both have worked in the area, so both are in its audience (D18).
        $earlier = Shift::factory()->for($area)->create(['starts_at' => now()->subMonth(), 'ends_at' => now()->subMonth()->addHours(4)]);
        $colleague = Person::factory()->for($this->tenant)->create(['email' => 'collega@example.com']);
        ShiftSignup::factory()->assigned()->for($colleague)->create(['shift_id' => $earlier->id]);
        $this->organizer->update(['email' => 'org@example.com']);
        ShiftSignup::factory()->assigned()->for($this->organizer)->create(['shift_id' => $earlier->id]);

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

        $this->actingAs($this->organizer)->delete("/people/{$person->id}")
            ->assertRedirect()
            ->assertSessionHas('success', 'Hai eliminato Mario Rossi: nome e contatti sono cancellati, i suoi turni passati restano anonimi.');

        $this->assertSoftDeleted($person);
        $deleted = Person::withTrashed()->findOrFail($person->id);
        $this->assertSame(
            ['name' => 'Utente rimosso', 'phone' => null, 'email' => null, 'password' => null, 'notification_preferences' => null],
            $deleted->only(['name', 'phone', 'email', 'password', 'notification_preferences']),
        );

        $this->assertModelMissing($signup);
        $this->assertSame(0, PersonRole::query()->where('person_id', $person->id)->count());
        $this->assertSame(0, $deleted->pushSubscriptions()->count());
        $this->assertSame(0, $deleted->magicLinks()->count());
        $this->assertSame(0, $deleted->passwordTokens()->count());

        // The area hears of the freed seat; the organizer who acted doesn't.
        Notification::assertSentTo($colleague, SeatFreed::class);
        Notification::assertNotSentTo($this->organizer, SeatFreed::class);

        // The organizer is still in.
        $this->assertAuthenticatedAs($this->organizer);
    }

    /**
     * Was test_bug_adr010_the_last_organizer_can_delete_themselves_via_people:
     * the tenant was left with no organizer. Settings and /me/erase refused
     * already (ProfileUpdateTest, ErasureTest).
     */
    public function test_the_last_organizer_cannot_delete_themselves_via_people()
    {
        $this->assertTrue($this->organizer->isLastOrganizer());

        $this->actingAs($this->organizer)->delete("/people/{$this->organizer->id}")
            ->assertSessionHasErrors(['domain' => "Sei l'unico organizzatore: nomina prima un altro organizzatore."]);

        $this->assertNotSoftDeleted($this->organizer);
        $this->assertTrue($this->organizer->fresh()->is_organizer);
        $this->assertAuthenticatedAs($this->organizer);
    }

    /**
     * An organizer with a colleague may delete themselves from /people: it is
     * their erasure, and they are logged out as from /me/erase.
     */
    public function test_an_organizer_deleting_themselves_is_erased_and_logged_out()
    {
        Person::factory()->organizer()->for($this->tenant)->create();
        $token = $this->organizer->createMagicLink();

        $this->actingAs($this->organizer)->delete("/people/{$this->organizer->id}")->assertRedirect('/');

        $this->assertGuest();
        $erased = Person::withTrashed()->findOrFail($this->organizer->id);
        $this->assertSame('Utente rimosso', $erased->name);
        $this->assertNull($erased->remember_token);

        $this->get("/v/{$token}");
        $this->assertGuest();
    }

    /**
     * The entry check of ErasePerson (D23), past the route's: only the person
     * or an organizer of the same association erases.
     */
    public function test_only_the_person_or_an_organizer_of_theirs_may_erase()
    {
        $person = Person::factory()->for($this->tenant)->create();
        $volunteer = Person::factory()->for($this->tenant)->create();
        $stranger = Person::factory()->organizer()->create();
        $erase = app(ErasePerson::class);

        foreach (['a volunteer' => $volunteer, 'an organizer of another association' => $stranger] as $who => $actor) {
            try {
                $erase($actor, $person);
                $this->fail("{$who} erased the person");
            } catch (AuthorizationException) {
                $this->assertNotSoftDeleted($person);
            }
        }

        $erase($this->organizer, $person);
        $this->assertSoftDeleted($person);
    }
}
