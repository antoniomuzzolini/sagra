<?php

namespace Tests\Feature\Auth;

use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The account pages answer in Italian, like the rest of the app: organizers
 * and area managers meet them every time they sign in (D26). The app locale
 * is still `en`, so each message is written where it's raised.
 */
class ItalianMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_explains_what_is_missing_or_wrong()
    {
        $this->post('/login', [])->assertSessionHasErrors([
            'email' => 'Scrivi la tua email.',
            'password' => 'Scrivi la password.',
        ]);

        $person = Person::factory()->organizer()->create();

        $this->post('/login', ['email' => $person->email, 'password' => 'sbagliata'])
            ->assertSessionHasErrors(['email' => 'Email o password non corrette.']);
    }

    public function test_login_lockout_says_how_long_to_wait()
    {
        $person = Person::factory()->organizer()->create();

        foreach (range(1, 5) as $attempt) {
            $this->post('/login', ['email' => $person->email, 'password' => 'sbagliata']);
        }

        $this->post('/login', ['email' => $person->email, 'password' => 'sbagliata'])->assertSessionHasErrors('email');

        $this->assertMatchesRegularExpression(
            '/^Troppi tentativi di accesso\. Riprova tra (\d+ secondi|un secondo)\.$/',
            session('errors')->first('email'),
        );
    }

    public function test_forgot_password_confirms_without_saying_whether_the_account_exists()
    {
        $this->post('/forgot-password', ['email' => 'nessuno@example.com'])
            ->assertSessionHas('status', 'Se l\'email appartiene a un account, riceverai a breve un link per scegliere una nuova password.');

        $this->post('/forgot-password', ['email' => 'non-una-email'])
            ->assertSessionHasErrors(['email' => 'L\'indirizzo email non è valido.']);
    }

    public function test_setting_a_password_explains_the_rules_and_confirms()
    {
        $person = Person::factory()->organizer()->create();
        $token = $person->createPasswordToken();

        // The length comes from Password::defaults(), whose own validator
        // must pick up the custom message.
        $this->post('/reset-password', ['token' => $token, 'password' => 'corta', 'password_confirmation' => 'corta'])
            ->assertSessionHasErrors(['password' => 'La password deve avere almeno 8 caratteri.']);

        $this->post('/reset-password', ['token' => $token, 'password' => 'una-password', 'password_confirmation' => 'unaltra-password'])
            ->assertSessionHasErrors(['password' => 'Le due password non coincidono.']);

        $this->post('/reset-password', ['token' => $token, 'password' => 'una-password', 'password_confirmation' => 'una-password'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Password salvata: ora entra con la tua email e la password che hai scelto.');
    }

    public function test_confirming_the_password_explains_a_wrong_one()
    {
        $person = Person::factory()->organizer()->create();

        $this->actingAs($person)
            ->post('/confirm-password', ['password' => 'sbagliata'])
            ->assertSessionHasErrors(['password' => 'La password non è corretta.']);
    }

    public function test_registration_explains_each_field()
    {
        // A brand new install: no association yet, so sign-up is open (D22).
        $this->post('/register', [
            'name' => '',
            'association' => 'Pro Loco',
            'email' => 'Mario@Esempio.it',
            'password' => 'corta',
            'password_confirmation' => 'corta',
        ])->assertSessionHasErrors([
            'name' => 'Scrivi il tuo nome.',
            'email' => 'Scrivi l\'email tutta in minuscolo.',
            'password' => 'La password deve avere almeno 8 caratteri.',
        ]);

        $this->post('/register', [
            'name' => 'Mario Rossi',
            'association' => 'Pro Loco',
            'email' => 'mario@esempio.it',
            'password' => 'una-password',
            'password_confirmation' => 'unaltra-password',
        ])->assertSessionHasErrors(['password' => 'Le due password non coincidono.']);
    }
}
