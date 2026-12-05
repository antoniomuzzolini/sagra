<?php

namespace Tests\Feature\Auth;

use App\Models\Person;
use App\Models\Tenant;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Emails are unique per tenant, but login and password tokens are global:
 * an organizer of one tenant must never be able to reach an account of
 * another tenant by creating a person with the same email.
 */
class CrossTenantAccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_organizer_cannot_take_over_another_tenants_account_via_an_invite()
    {
        $victim = Person::factory()->organizer()->create(['email' => 'victim@a.it']);

        // The attacker registers their own tenant: they become its organizer.
        // Registration closes once an association exists (S.2a); it is open
        // again on purpose here, as when a second association joins.
        config(['fieste.registration_enabled' => true]);
        $this->post('/register', [
            'association' => 'Sagra B',
            'name' => 'Attacker',
            'email' => 'attacker@b.it',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);
        $attacker = Person::where('email', 'attacker@b.it')->firstOrFail();
        $this->assertAuthenticatedAs($attacker);

        // A person with the victim's email in the attacker's own tenant.
        $this->post('/people', ['name' => 'x', 'email' => 'victim@a.it'])->assertSessionHasNoErrors();
        $dummy = Person::where('tenant_id', $attacker->tenant_id)->where('email', 'victim@a.it')->firstOrFail();

        // Inviting it as an account is refused: the email already holds one.
        $this->post("/people/{$dummy->id}/account-invite")->assertSessionHasErrors('email');
        $this->assertNull(session('accountInvite'));

        $this->assertTrue(Hash::check('password', $victim->fresh()->password));
    }

    public function test_a_set_password_link_only_ever_sets_the_password_of_its_own_person()
    {
        $victim = Person::factory()->organizer()->create(['email' => 'victim@a.it']);
        $dummy = Person::factory()->create(['email' => 'victim@a.it', 'phone' => null]); // other tenant

        // Even holding a valid link for the dummy (e.g. issued before the
        // victim had an account), the attacker can't touch the victim.
        $token = $dummy->createPasswordToken();
        $dummy->delete();

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'victim@a.it',
            'password' => 'hijacked-password',
            'password_confirmation' => 'hijacked-password',
        ])->assertSessionHasErrors();

        $this->assertTrue(Hash::check('password', $victim->fresh()->password));
        $this->assertNull($dummy->fresh()->password);
    }

    public function test_a_set_password_link_cannot_claim_an_email_another_account_holds()
    {
        Person::factory()->organizer()->create(['email' => 'shared@example.com']);
        $other = Person::factory()->create(['email' => 'shared@example.com', 'phone' => null]);

        $token = $other->createPasswordToken();

        $this->post('/reset-password', [
            'token' => $token,
            'password' => 'secretpassword',
            'password_confirmation' => 'secretpassword',
        ])->assertSessionHasErrors();

        $this->assertNull($other->fresh()->password);
    }

    public function test_login_finds_the_account_even_when_a_volunteer_elsewhere_shares_the_email()
    {
        // The passwordless volunteer is the older row, so an unscoped
        // `where email = ?` lookup would pick it first.
        Person::factory()->create(['email' => 'bea@example.com', 'phone' => null]);
        $account = Person::factory()->organizer()->create(['email' => 'bea@example.com']);

        $this->post('/login', ['email' => 'bea@example.com', 'password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($account);
    }

    public function test_forgot_password_only_reaches_the_account_holder()
    {
        Notification::fake();

        $volunteer = Person::factory()->create(['email' => 'bea@example.com', 'phone' => null]);
        $account = Person::factory()->organizer()->create(['email' => 'bea@example.com']);

        $this->post('/forgot-password', ['email' => 'bea@example.com']);

        Notification::assertSentTo($account, ResetPassword::class);
        Notification::assertNotSentTo($volunteer, ResetPassword::class);
    }

    public function test_deleting_a_person_revokes_their_pending_set_password_link()
    {
        $organizer = Person::factory()->organizer()->for(Tenant::factory())->create();
        $person = Person::factory()->create(['tenant_id' => $organizer->tenant_id, 'email' => 'resp@example.com', 'phone' => null]);
        $token = $person->createPasswordToken();

        $this->actingAs($organizer)->delete("/people/{$person->id}");
        $this->app['auth']->forgetGuards();

        $this->post('/reset-password', [
            'token' => $token,
            'password' => 'secretpassword',
            'password_confirmation' => 'secretpassword',
        ])->assertSessionHasErrors();

        $this->assertDatabaseMissing('password_tokens', ['person_id' => $person->id]);
    }
}
