<?php

namespace Tests\Feature\Settings;

use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed()
    {
        $user = Person::factory()->organizer()->create();

        $response = $this
            ->actingAs($user)
            ->get('/settings/profile');

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        $user = Person::factory()->organizer()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/settings/profile', [
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/settings/profile');

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = Person::factory()->organizer()->create();

        $response = $this
            ->actingAs($user)
            ->patch('/settings/profile', [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/settings/profile');

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account()
    {
        $user = Person::factory()->organizer()->create();
        // A co-organizer, so erasing isn't blocked as the last admin.
        Person::factory()->organizer()->create(['tenant_id' => $user->tenant_id]);

        $response = $this
            ->actingAs($user)
            ->delete('/settings/profile', [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');

        $this->assertGuest();
        // Erasure anonymizes then soft-deletes (D19: identities carry signup
        // history that must survive an account closure), so the row lingers,
        // deactivated and scrubbed of personal data.
        $this->assertSoftDeleted($user);
        $this->assertSame('Utente rimosso', $user->fresh()->name);
    }

    public function test_correct_password_must_be_provided_to_delete_account()
    {
        $user = Person::factory()->organizer()->create();

        $response = $this
            ->actingAs($user)
            ->from('/settings/profile')
            ->delete('/settings/profile', [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrors('password')
            ->assertRedirect('/settings/profile');

        $this->assertNotNull($user->fresh());
    }

    /**
     * Even with the right password: the tenant needs an organizer. Same
     * guard as /me/erase (ErasureTest).
     *
     * @see docs/review/03-roadmap.md step 0.9
     */
    public function test_the_sole_organizer_cannot_delete_their_account()
    {
        $user = Person::factory()->organizer()->create(['email' => 'org@example.com']);

        $this
            ->actingAs($user)
            ->from('/settings/profile')
            ->delete('/settings/profile', ['password' => 'password'])
            ->assertSessionHasErrors(['password' => "Sei l'unico organizzatore: nomina prima un altro organizzatore."])
            ->assertRedirect('/settings/profile');

        $this->assertAuthenticatedAs($user);

        $user->refresh();
        $this->assertNotSoftDeleted($user);
        $this->assertSame('org@example.com', $user->email);
        $this->assertNotNull($user->password);
        $this->assertTrue($user->is_organizer);
    }
}
