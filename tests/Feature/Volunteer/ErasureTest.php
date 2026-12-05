<?php

namespace Tests\Feature\Volunteer;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ErasureTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The columns of people that erasure scrubs, with the value it leaves.
     */
    private const SCRUBBED = [
        'name' => 'Utente rimosso',
        'phone' => null,
        'email' => null,
        'password' => null,
        'email_verified_at' => null,
        'link_requested_at' => null,
        'remember_token' => null,
        'notification_preferences' => null,
        'is_organizer' => false,
    ];

    /**
     * The columns it keeps: none of them says who the person was.
     */
    private const KEPT = ['id', 'tenant_id', 'created_at', 'updated_at', 'deleted_at'];

    private function shiftAt(Tenant $tenant, string $when): Shift
    {
        $event = Event::factory()->for($tenant)->create();
        $area = Area::factory()->for($event)->create(['tenant_id' => $tenant->id]);

        return Shift::factory()->for($area)->create(['tenant_id' => $tenant->id, 'starts_at' => $when]);
    }

    public function test_erasing_scrubs_the_personal_data_and_keeps_past_history()
    {
        $tenant = Tenant::factory()->create();
        $person = Person::factory()->for($tenant)->create([
            'name' => 'Mario Rossi',
            'phone' => '+39 333 1112222',
            'email' => 'mario@example.com',
            'notification_preferences' => ['seat_freed' => false],
        ]);
        $person->updatePushSubscription('https://push.test/endpoint', 'key', 'auth');
        $person->createMagicLink();

        $pastShift = $this->shiftAt($tenant, now()->subDays(5)->toDateTimeString());
        $futureShift = $this->shiftAt($tenant, now()->addDays(5)->toDateTimeString());
        $past = ShiftSignup::factory()->assigned()->for($pastShift)->for($person)->create(['tenant_id' => $tenant->id]);
        $future = ShiftSignup::factory()->assigned()->for($futureShift)->for($person)->create(['tenant_id' => $tenant->id]);

        $this->actingAs($person)->delete('/me/erase')->assertRedirect('/');

        $person->refresh();
        $this->assertSame('Utente rimosso', $person->name);
        $this->assertNull($person->phone);
        $this->assertNull($person->email);
        $this->assertNull($person->notification_preferences);
        $this->assertNotNull($person->deleted_at); // soft-deleted, out of active lists
        $this->assertSame(0, $person->magicLinks()->count());
        $this->assertSame(0, $person->pushSubscriptions()->count());

        // Past signup stays as anonymized history; the future one is cancelled.
        $this->assertNotNull($past->fresh());
        $this->assertNull($future->fresh());
    }

    public function test_erasing_removes_area_manager_roles()
    {
        $tenant = Tenant::factory()->create();
        $event = Event::factory()->for($tenant)->create();
        $area = Area::factory()->for($event)->create(['tenant_id' => $tenant->id]);
        $manager = Person::factory()->for($tenant)->create(['email' => 'resp@example.com']);
        PersonRole::factory()->create([
            'tenant_id' => $tenant->id,
            'person_id' => $manager->id,
            'event_id' => $event->id,
            'area_id' => $area->id,
            'role' => Role::AreaManager,
        ]);

        $this->actingAs($manager)->delete('/me/erase')->assertRedirect('/');

        $this->assertSame(0, PersonRole::where('person_id', $manager->id)->count());
    }

    /**
     * The refusal is a domain error since step 1.4 (ErasePerson): the layout
     * shows it. The `erase` key it had before was shown by no page.
     */
    public function test_the_sole_organizer_cannot_erase_themselves()
    {
        $organizer = Person::factory()->organizer()->for(Tenant::factory())->create(['email' => 'org@example.com']);

        $this->actingAs($organizer)->delete('/me/erase')
            ->assertSessionHasErrors(['domain' => "Sei l'unico organizzatore: nomina prima un altro organizzatore."]);

        $organizer->refresh();
        $this->assertSame('org@example.com', $organizer->email); // untouched
        $this->assertNull($organizer->deleted_at);
    }

    public function test_an_organizer_can_erase_when_another_one_remains()
    {
        $tenant = Tenant::factory()->create();
        $organizer = Person::factory()->organizer()->for($tenant)->create(['email' => 'org1@example.com']);
        Person::factory()->organizer()->for($tenant)->create(['email' => 'org2@example.com']);

        $this->actingAs($organizer)->delete('/me/erase')->assertRedirect('/');

        $organizer->refresh();
        $this->assertNull($organizer->email);
        $this->assertFalse($organizer->is_organizer);
    }

    public function test_deleting_the_account_from_settings_anonymizes_instead_of_keeping_pii()
    {
        $tenant = Tenant::factory()->create();
        // Not the last organizer, so erasure is allowed.
        $person = Person::factory()->organizer()->for($tenant)->create(['email' => 'a@example.com', 'password' => bcrypt('secret-pass')]);
        Person::factory()->organizer()->for($tenant)->create(['email' => 'b@example.com']);

        $this->actingAs($person)->delete('/settings/profile', ['password' => 'secret-pass'])->assertRedirect('/');

        $person->refresh();
        $this->assertSame('Utente rimosso', $person->name);
        $this->assertNull($person->email);
        $this->assertNotNull($person->deleted_at);
    }

    /**
     * The ways to erase oneself (ADR-010): since step 1.4 the organizer's
     * delete from /people is the same erasure (D34), so an organizer
     * deleting themselves there is one more. `{self}` is the person's id.
     *
     * @return array<string, array{string, array<string, string>}>
     */
    public static function erasurePaths(): array
    {
        return [
            'volunteer, /me/erase' => ['/me/erase', []],
            'account, settings' => ['/settings/profile', ['password' => 'password']],
            'organizer, /people' => ['/people/{self}', []],
        ];
    }

    /**
     * @param  array<string, string>  $data
     *
     * @see docs/review/03-roadmap.md step 0.9
     */
    #[DataProvider('erasurePaths')]
    public function test_erasure_scrubs_every_personal_field(string $path, array $data)
    {
        $tenant = Tenant::factory()->create();
        Person::factory()->organizer()->for($tenant)->create(); // not the last organizer
        $person = Person::factory()->organizer()->for($tenant)->create([
            'name' => 'Mario Rossi',
            'phone' => '+39 333 1112222',
            'email' => 'mario@example.com',
            'link_requested_at' => now(),
            'notification_preferences' => ['seat_freed' => false],
        ]);
        $person->updatePushSubscription('https://push.test/endpoint', 'key', 'auth');
        $person->createMagicLink();
        $person->createPasswordToken();

        $pastShift = $this->shiftAt($tenant, now()->subDays(5)->toDateTimeString());
        $futureShift = $this->shiftAt($tenant, now()->addDays(5)->toDateTimeString());
        $past = ShiftSignup::factory()->assigned()->for($pastShift)->for($person)->create(['tenant_id' => $tenant->id]);
        $future = ShiftSignup::factory()->assigned()->for($futureShift)->for($person)->create(['tenant_id' => $tenant->id]);
        PersonRole::factory()->for($person)->create([
            'tenant_id' => $tenant->id,
            'event_id' => $futureShift->area->event_id,
            'area_id' => $futureShift->area_id,
            'role' => Role::AreaManager,
        ]);

        // Every scrubbed field had a value to lose.
        $filled = $person->fresh();
        foreach (array_keys(self::SCRUBBED) as $column) {
            $this->assertNotSame(self::SCRUBBED[$column], $filled->{$column}, "{$column} is filled before");
        }

        $this->actingAs($person)->delete(str_replace('{self}', (string) $person->id, $path), $data)
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertSoftDeleted($person);
        $erased = Person::withTrashed()->findOrFail($person->id);
        $this->assertSame(self::SCRUBBED, $erased->only(array_keys(self::SCRUBBED)));

        $this->assertSame(0, $erased->magicLinks()->count(), 'magic links');
        $this->assertSame(0, $erased->passwordTokens()->count(), 'password tokens');
        $this->assertSame(0, $erased->pushSubscriptions()->count(), 'push subscriptions');
        $this->assertSame(0, PersonRole::query()->where('person_id', $person->id)->count(), 'roles');

        // The past stays as anonymous history; the future is given up.
        $this->assertSame($person->id, $past->fresh()?->person_id);
        $this->assertModelMissing($future);
    }

    /**
     * A new column of people must be sorted: scrubbed by anonymize() and
     * listed in SCRUBBED, or listed in KEPT because it says nothing about
     * the person.
     *
     * @see docs/review/03-roadmap.md step 0.9
     */
    public function test_every_column_of_people_is_either_scrubbed_or_kept()
    {
        $columns = Schema::getColumnListing('people');
        $sorted = [...array_keys(self::SCRUBBED), ...self::KEPT];
        sort($columns);
        sort($sorted);

        $this->assertSame($sorted, $columns);
    }
}
