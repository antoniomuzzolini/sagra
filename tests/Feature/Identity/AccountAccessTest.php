<?php

namespace Tests\Feature\Identity;

use App\Actions\InviteToAccount;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Tenant;
use App\Notifications\MagicLinkRecovery;
use App\Notifications\SignInWithPassword;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Access by role (D26): organizers, area managers and whoever has a
 * password sign in with email and password, never with a magic link. Plain
 * volunteers keep the link.
 *
 * @see docs/review/03-roadmap.md step 1.9
 */
class AccountAccessTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create(['name' => 'Pro Loco']);
        $this->organizer = Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function accounts(): array
    {
        return [
            'an area manager' => ['manager'],
            'an organizer' => ['organizer'],
            'a volunteer with a password' => ['password'],
        ];
    }

    #[DataProvider('accounts')]
    public function test_the_organizer_cannot_make_a_link_for_an_account(string $who)
    {
        $person = $this->account($who);

        $this->actingAs($this->organizer)
            ->post("/people/{$person->id}/magic-link")
            ->assertSessionHasErrors(['domain' => "{$person->name} entra con email e password, non con un link: per mandargli l'accesso usa «Invita account», il pulsante con la chiave."])
            ->assertSessionMissing('magicLink');

        $this->assertSame(0, $person->magicLinks()->count());
    }

    public function test_a_plain_volunteer_still_gets_a_link()
    {
        $volunteer = Person::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)
            ->post("/people/{$volunteer->id}/magic-link")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('magicLink');

        $this->assertSame(1, $volunteer->magicLinks()->count());
    }

    /**
     * A link made while the person was a plain volunteer no longer opens
     * once they have an account; the page sends them to the login.
     */
    #[DataProvider('accounts')]
    public function test_a_link_from_before_no_longer_opens(string $who)
    {
        $person = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'prima@example.com']);
        $token = $person->createMagicLink();
        $this->promote($person, $who);

        $this->get("/v/{$token}")
            ->assertNotFound()
            ->assertInertia(fn ($page) => $page->component('Volunteer/LinkInvalid')->where('reason', 'account'));
        $this->assertGuest();
        $this->assertNull($person->magicLinks()->first()->last_used_at);

        // Nor through the switch on a device that belongs to someone else.
        $this->actingAs(Person::factory()->create(['tenant_id' => $this->tenant->id]))
            ->post("/v/{$token}/switch")
            ->assertNotFound();
    }

    public function test_recovery_tells_an_account_to_use_its_password()
    {
        Notification::fake();
        $account = $this->account('password');

        $this->post('/recover', ['contact' => $account->email])->assertSessionHas('recoveryRequested', true);

        Notification::assertSentTo($account, SignInWithPassword::class);
        Notification::assertNotSentTo($account, MagicLinkRecovery::class);
        $this->assertSame(0, $account->magicLinks()->count());
    }

    /**
     * Named but not active yet: no password to sign in with, so the request
     * reaches the organizer, who sends the invite again.
     */
    public function test_recovery_flags_a_manager_who_has_not_set_a_password()
    {
        Notification::fake();
        $manager = $this->account('manager');

        $this->post('/recover', ['contact' => $manager->email])->assertSessionHas('recoveryRequested', true);

        Notification::assertNothingSent();
        $this->assertSame(0, $manager->magicLinks()->count());
        $this->assertNotNull($manager->fresh()->link_requested_at);
    }

    public function test_the_roster_offers_no_link_to_an_account()
    {
        $manager = $this->account('manager');
        $volunteer = Person::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)->get('/people')->assertInertia(fn ($page) => $page
            ->where('people', fn ($people) => collect($people)->firstWhere('id', $manager->id)['getsLinks'] === false
                && collect($people)->firstWhere('id', $volunteer->id)['getsLinks'] === true));
    }

    /**
     * The entry check of InviteToAccount (D23), past the routes': only an
     * organizer of the person's association invites.
     */
    public function test_only_an_organizer_of_the_association_may_invite()
    {
        $volunteer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'vol@example.com']);
        $invite = app(InviteToAccount::class);
        $actors = [
            'a manager' => $this->account('manager'),
            'an organizer of another association' => Person::factory()->organizer()->create(),
        ];

        foreach ($actors as $who => $actor) {
            try {
                $invite($actor, $volunteer);
                $this->fail("{$who} invited");
            } catch (AuthorizationException) {
                $this->assertSame(0, $volunteer->passwordTokens()->count());
            }
        }

        $this->assertStringContainsString('/reset-password/', $invite($this->organizer, $volunteer));
    }

    public function test_an_account_needs_an_email()
    {
        $volunteer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => null]);

        try {
            app(InviteToAccount::class)($this->organizer, $volunteer);
            $this->fail('invited without an email');
        } catch (ValidationException $e) {
            $this->assertSame(['email' => ['Per un account serve un\'email.']], $e->errors());
        }

        $this->assertSame(0, $volunteer->passwordTokens()->count());
    }

    private function account(string $who): Person
    {
        $person = $who === 'organizer'
            ? Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id, 'name' => 'Seconda Organizzatrice', 'email' => 'org@example.com'])
            : Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Mario', 'email' => 'mario@example.com']);

        return $who === 'organizer' ? $person : $this->promote($person, $who);
    }

    private function promote(Person $person, string $who): Person
    {
        match ($who) {
            'manager' => PersonRole::factory()->for($person)->create([
                'tenant_id' => $this->tenant->id,
                'event_id' => ($area = Area::factory()->for(Event::factory()->for($this->tenant))->create(['tenant_id' => $this->tenant->id]))->event_id,
                'role' => Role::AreaManager,
                'area_id' => $area->id,
            ]),
            'organizer' => $person->forceFill(['is_organizer' => true])->save(),
            'password' => $person->forceFill(['password' => 'passwordsegreta'])->save(),
        };

        return $person;
    }
}
