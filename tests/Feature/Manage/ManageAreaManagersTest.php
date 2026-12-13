<?php

namespace Tests\Feature\Manage;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Putting people in charge of an area. Since step 1.9 a manager signs in
 * with email and password (D26): naming one needs an email and hands the
 * organizer the account invite.
 *
 * @see docs/review/03-roadmap.md step 1.9
 */
class ManageAreaManagersTest extends TestCase
{
    use RefreshDatabase;

    private Person $user;

    private Area $area;

    private Person $person;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::factory()->create();
        $this->user = Person::factory()->organizer()->for($tenant)->create();
        $event = Event::factory()->create(['tenant_id' => $tenant->id]);
        $this->area = Area::factory()->for($event)->create(['tenant_id' => $tenant->id]);
        $this->person = Person::factory()->create(['tenant_id' => $tenant->id, 'email' => 'mario@example.com']);
    }

    public function test_an_organizer_can_appoint_an_area_manager()
    {
        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $this->person->id])
            ->assertRedirect();

        $this->assertDatabaseHas('person_roles', [
            'person_id' => $this->person->id,
            'area_id' => $this->area->id,
            'event_id' => $this->area->event_id,
            'role' => 'area_manager',
        ]);
    }

    public function test_an_organizer_can_appoint_a_brand_new_person()
    {
        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['name' => 'Nuova Responsabile', 'email' => 'Nuova@Example.com'])
            ->assertRedirect();

        $person = Person::where('tenant_id', $this->area->tenant_id)->where('name', 'Nuova Responsabile')->first();
        $this->assertNotNull($person);
        $this->assertSame('nuova@example.com', $person->email);
        $this->assertDatabaseHas('person_roles', [
            'person_id' => $person->id,
            'area_id' => $this->area->id,
            'role' => 'area_manager',
        ]);
    }

    /**
     * The picker on Aree knows who has an email, to ask for one when it is
     * missing; it never receives the address itself.
     */
    public function test_the_areas_page_tells_who_has_an_email()
    {
        session(['current_event_id' => $this->area->event_id]);
        $luigi = Person::factory()->create(['tenant_id' => $this->area->tenant_id, 'name' => 'Luigi', 'email' => null]);

        $this->actingAs($this->user)->get('/manage/areas')->assertInertia(fn ($page) => $page
            ->component('Manage/Areas')
            ->where('people', fn ($people) => collect($people)->firstWhere('id', $this->person->id) === ['id' => $this->person->id, 'name' => $this->person->name, 'hasEmail' => true]
                && collect($people)->firstWhere('id', $luigi->id) === ['id' => $luigi->id, 'name' => 'Luigi', 'hasEmail' => false]));
    }

    public function test_naming_a_manager_hands_over_the_account_invite()
    {
        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $this->person->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('accountInvite', fn (array $flash) => $flash['personId'] === $this->person->id
                && $flash['email'] === 'mario@example.com'
                && str_contains($flash['url'], '/reset-password/'));

        $this->assertSame(1, $this->person->passwordTokens()->count());
    }

    public function test_a_new_manager_without_an_email_is_refused()
    {
        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['name' => 'Senza Email', 'phone' => '+39 333 1112223'])
            ->assertSessionHasErrors(['email' => 'Un responsabile entra con email e password: scrivi la sua email.'])
            ->assertSessionMissing('accountInvite');

        $this->assertDatabaseMissing('people', ['name' => 'Senza Email']);
        $this->assertSame(0, PersonRole::count());
    }

    public function test_a_known_person_without_an_email_needs_one()
    {
        $luigi = Person::factory()->create(['tenant_id' => $this->area->tenant_id, 'name' => 'Luigi', 'email' => null]);

        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $luigi->id])
            ->assertSessionHasErrors(['email' => 'Luigi non ha un\'email: scrivila, un responsabile entra con email e password.']);
        $this->assertSame(0, PersonRole::count());

        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $luigi->id, 'email' => 'luigi@example.com'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('accountInvite');

        $this->assertSame('luigi@example.com', $luigi->fresh()->email);
        $this->assertTrue($luigi->roles()->where('area_id', $this->area->id)->exists());
    }

    /**
     * The picked person's own email stays: one sent with the request is
     * ignored.
     */
    public function test_a_known_email_is_kept()
    {
        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $this->person->id, 'email' => 'altro@example.com'])
            ->assertSessionHasNoErrors();

        $this->assertSame('mario@example.com', $this->person->fresh()->email);
    }

    public function test_someone_with_a_password_gets_no_invite()
    {
        $account = Person::factory()->withPassword()->create(['tenant_id' => $this->area->tenant_id, 'email' => 'conto@example.com']);

        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $account->id])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('accountInvite');

        $this->assertTrue($account->roles()->where('area_id', $this->area->id)->exists());
        $this->assertSame(0, $account->passwordTokens()->count());
    }

    /**
     * Login is by email across associations: an email that holds an account
     * elsewhere leaves no person, no role and no token behind.
     */
    public function test_an_email_of_another_account_leaves_nothing_behind()
    {
        Person::factory()->withPassword()->create(['email' => 'presa@example.com']); // another association

        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['name' => 'Esca', 'email' => 'presa@example.com'])
            ->assertSessionHasErrors(['email' => 'Questa email è già usata da un altro account.'])
            ->assertSessionMissing('accountInvite');

        $this->assertDatabaseMissing('people', ['name' => 'Esca']);
        $this->assertSame(0, PersonRole::count());
        $this->assertDatabaseCount('password_tokens', 0);
    }

    /**
     * The whole way in: named, the manager opens the invite, picks a
     * password and logs in with it.
     */
    public function test_the_invite_leads_to_a_password_and_the_login()
    {
        $url = $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $this->person->id])
            ->baseResponse->getSession()->get('accountInvite')['url'];
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->get($url)->assertOk();
        $this->post('/reset-password', [
            'token' => basename(parse_url($url, PHP_URL_PATH)),
            'email' => 'mario@example.com',
            'password' => 'passwordsegreta',
            'password_confirmation' => 'passwordsegreta',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

        $this->post('/login', ['email' => 'mario@example.com', 'password' => 'passwordsegreta']);
        $this->assertAuthenticatedAs($this->person->fresh());
    }

    public function test_appointing_twice_creates_a_single_role()
    {
        $this->actingAs($this->user)->post("/areas/{$this->area->id}/managers", ['person_id' => $this->person->id]);
        $this->actingAs($this->user)->post("/areas/{$this->area->id}/managers", ['person_id' => $this->person->id]);

        $this->assertSame(1, PersonRole::count());
    }

    public function test_a_person_from_another_tenant_cannot_be_appointed()
    {
        $foreignPerson = Person::factory()->create();

        $this->actingAs($this->user)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $foreignPerson->id])
            ->assertNotFound();

        $this->assertSame(0, PersonRole::count());
    }

    /**
     * The area decides, not only the person: an organizer can't put one of
     * their own people in charge of another association's area. Asked by
     * the mutations of step 9.3: the cross-tenant matrix sends the other
     * association's person, who isn't found anyway.
     */
    public function test_an_area_of_another_tenant_takes_no_manager()
    {
        $foreignUser = Person::factory()->organizer()->for(Tenant::factory())->create();
        $theirPerson = Person::factory()->create(['tenant_id' => $foreignUser->tenant_id, 'email' => 'luigi@example.com']);

        $this->actingAs($foreignUser)
            ->post("/areas/{$this->area->id}/managers", ['person_id' => $theirPerson->id])
            ->assertNotFound();

        $this->assertSame(0, PersonRole::count());
    }

    public function test_an_organizer_can_remove_an_area_manager()
    {
        $role = PersonRole::factory()->for($this->person)->create([
            'tenant_id' => $this->area->tenant_id,
            'event_id' => $this->area->event_id,
            'role' => Role::AreaManager,
            'area_id' => $this->area->id,
        ]);

        $this->actingAs($this->user)->delete("/person-roles/{$role->id}")->assertRedirect();

        $this->assertDatabaseMissing('person_roles', ['id' => $role->id]);
    }

    public function test_cross_tenant_roles_cannot_be_removed()
    {
        $foreignUser = Person::factory()->organizer()->for(Tenant::factory())->create();
        $role = PersonRole::factory()->for($this->person)->create([
            'tenant_id' => $this->area->tenant_id,
            'event_id' => $this->area->event_id,
            'role' => Role::AreaManager,
            'area_id' => $this->area->id,
        ]);

        $this->actingAs($foreignUser)->delete("/person-roles/{$role->id}")->assertNotFound();
    }
}
