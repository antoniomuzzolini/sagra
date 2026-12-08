<?php

namespace Tests\Feature\Auth;

use App\Models\Person;
use App\Models\RegistrationInvite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An email holds at most one account whatever its capitals (D25, step 6).
 * Every write stores emails lower-case, but a row written before that, or
 * around the model, may not be: the account checks compare lower(email),
 * like the index, so such a row turns a second account into a validation
 * error, not into a 500 on the index.
 *
 * The identical email is covered by Tests\Feature\Security\CrossTenantTakeoverTest.
 *
 * @see docs/review/03-roadmap.md step 6
 */
class CaseInsensitiveAccountEmailTest extends TestCase
{
    use RefreshDatabase;

    private const STORED = 'Mario.Rossi@Example.com';

    private const TYPED = 'mario.rossi@example.com';

    private const TAKEN = 'Questa email è già usata da un altro account.';

    /**
     * @return array<string, array{string}>
     */
    public static function profileEntries(): array
    {
        return [
            'settings profile' => ['settings'],
            'own contact' => ['contact'],
            'organizer edit' => ['people'],
        ];
    }

    public function test_a_set_password_link_cannot_claim_it()
    {
        $this->account();
        $namesake = Person::factory()->create(['phone' => null, 'email' => self::TYPED]);
        $token = $namesake->createPasswordToken();

        $this->post('/reset-password', [
            'token' => $token,
            'password' => 'nuova-password',
            'password_confirmation' => 'nuova-password',
        ])->assertSessionHasErrors(['email' => self::TAKEN]);

        $this->assertNull($namesake->fresh()->password);
    }

    public function test_an_account_invite_refuses_it()
    {
        $this->account();
        $organizer = Person::factory()->organizer()->create();
        $person = Person::factory()->create(['tenant_id' => $organizer->tenant_id]);

        $this->actingAs($organizer)
            ->post("/people/{$person->id}/account-invite", ['email' => self::TYPED])
            ->assertSessionHasErrors(['email' => self::TAKEN])
            ->assertSessionMissing('accountInvite');

        $this->assertDatabaseMissing('password_tokens', ['person_id' => $person->id]);
    }

    #[DataProvider('profileEntries')]
    public function test_a_password_holder_cannot_move_to_it(string $entry)
    {
        $this->account();
        $person = Person::factory()->withPassword()->create();

        $this->submitProfile($entry, $person, self::TYPED)
            ->assertSessionHasErrors(['email' => self::TAKEN]);

        $this->assertNotSame(self::TYPED, $person->fresh()->email);
    }

    public function test_registration_refuses_it()
    {
        $this->account();
        $token = RegistrationInvite::issue(self::TYPED, now()->addDays(14));

        $this->post('/register', [
            'name' => 'Mario Rossi',
            'association' => 'Pro Loco Nuova',
            'email' => self::TYPED,
            'password' => 'password',
            'password_confirmation' => 'password',
            'invite' => $token,
        ])->assertSessionHasErrors(['email' => self::TAKEN]);

        $this->assertGuest();
        $this->assertNull(RegistrationInvite::query()->sole()->used_at);
    }

    #[DataProvider('profileEntries')]
    public function test_the_account_itself_keeps_its_email_when_editing(string $entry)
    {
        // Its own row never counts against it, whatever the capitals.
        $account = $this->account();

        $this->submitProfile($entry, $account, self::TYPED)->assertSessionHasNoErrors();

        $this->assertSame(self::TYPED, $account->fresh()->email);
    }

    /**
     * An account of another association whose email was stored with
     * capitals, as before emails were normalised.
     */
    private function account(): Person
    {
        $account = Person::factory()->organizer()->create(['email' => self::TYPED]);
        DB::table('people')->where('id', $account->id)->update(['email' => self::STORED]);

        return $account->fresh();
    }

    private function submitProfile(string $entry, Person $person, string $email): TestResponse
    {
        return match ($entry) {
            'settings' => $this->actingAs($person)
                ->patch('/settings/profile', ['name' => 'Nome Nuovo', 'email' => $email]),
            'contact' => $this->actingAs($person)
                ->put('/me/contact', ['phone' => '+39 333 1234567', 'email' => $email]),
            'people' => $this->actingAs(Person::factory()->organizer()->create(['tenant_id' => $person->tenant_id]))
                ->put("/people/{$person->id}", ['name' => 'Nome Nuovo', 'phone' => '', 'email' => $email]),
        };
    }
}
