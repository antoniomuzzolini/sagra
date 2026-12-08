<?php

namespace Tests\Feature\Auth;

use App\Models\Person;
use App\Models\RegistrationInvite;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Registration is closed once an association exists (D22): the next one
 * signs up with a single-use invite, made by `tenants:invite` and bound to
 * the email of its first organizer.
 *
 * @see docs/review/03-roadmap.md step 8.0
 */
class RegistrationInviteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The first association: registration is closed.
        Tenant::factory()->create();
    }

    public function test_without_a_valid_invite_sign_up_answers_404()
    {
        foreach (['', '?invite=', '?invite=not-a-token', '?invite[]=x'] as $query) {
            $this->get("/register{$query}")->assertNotFound();
        }

        $this->post('/register', $this->form('anna@proloco.it', 'not-a-token'))->assertNotFound();

        $this->assertSame(1, Tenant::count());
        $this->assertGuest();
    }

    public function test_a_valid_invite_opens_the_page_with_the_invited_email()
    {
        $token = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));

        $this->get("/register?invite={$token}")->assertOk()->assertInertia(fn ($page) => $page
            ->component('auth/Register')
            ->where('invite', $token)
            ->where('email', 'anna@proloco.it'));
    }

    public function test_a_valid_invite_creates_the_association_and_is_used_up()
    {
        $token = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));

        $this->post('/register', $this->form('anna@proloco.it', $token))
            ->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
        $tenant = Tenant::query()->where('name', 'Pro Loco Nuova')->sole();
        $organizer = Person::query()->where('email', 'anna@proloco.it')->sole();
        $this->assertSame($tenant->id, $organizer->tenant_id);
        $this->assertTrue($organizer->is_organizer);

        // Used, the invite forgets the email: the organizer holds it, and
        // erasing them must leave no copy behind (GDPR).
        $invite = RegistrationInvite::query()->sole();
        $this->assertNotNull($invite->used_at);
        $this->assertNull($invite->email);
        $this->assertSame($tenant->id, $invite->tenant_id);

        auth()->logout();
        $this->get("/register?invite={$token}")->assertNotFound();
    }

    public function test_a_used_invite_answers_404()
    {
        $token = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));
        RegistrationInvite::query()->update(['used_at' => now()]);

        $this->get("/register?invite={$token}")->assertNotFound();
        $this->post('/register', $this->form('anna@proloco.it', $token))->assertNotFound();

        $this->assertSame(1, Tenant::count());
        $this->assertGuest();
    }

    public function test_an_expired_invite_answers_404()
    {
        $token = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));
        $this->travel(14)->days();

        $this->get("/register?invite={$token}")->assertNotFound();
        $this->post('/register', $this->form('anna@proloco.it', $token))->assertNotFound();

        $this->assertSame(1, Tenant::count());
        $this->assertGuest();
    }

    /**
     * A leaked link alone doesn't make an association: the email is the
     * invited one, and gets verified. A refused attempt leaves the invite
     * pending.
     */
    public function test_the_invite_binds_the_email()
    {
        $token = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));

        $this->from("/register?invite={$token}")
            ->post('/register', $this->form('mallory@example.com', $token))
            ->assertRedirect("/register?invite={$token}")
            ->assertSessionHasErrors(['email' => 'Usa l\'email a cui è arrivato l\'invito.']);

        $this->assertSame(1, Tenant::count());
        $this->assertGuest();
        $this->assertNull(RegistrationInvite::query()->sole()->used_at);
        $this->get("/register?invite={$token}")->assertOk();
    }

    /**
     * The conditional update behind the race test (Concurrency): an invite
     * is claimed once.
     */
    public function test_an_invite_is_claimed_once()
    {
        RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));
        $invite = RegistrationInvite::query()->sole();

        $this->assertTrue($invite->claim());
        $this->assertFalse($invite->claim());
    }

    public function test_the_command_prints_a_link_that_opens_the_sign_up()
    {
        $this->freezeSecond();

        $this->assertSame(0, Artisan::call('tenants:invite', ['email' => '  Anna@ProLoco.it ']));
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('#'.preg_quote(url('/register'), '#').'\?invite=\w{48}\s#', $output);
        preg_match('#invite=(\w+)#', $output, $match);
        $token = $match[1];

        $invite = RegistrationInvite::query()->sole();
        $this->assertSame('anna@proloco.it', $invite->email);
        $this->assertSame(hash('sha256', $token), $invite->token_hash);
        $this->assertTrue($invite->expires_at->equalTo(now()->addDays(14)));
        $this->assertNull($invite->used_at);

        $this->get("/register?invite={$token}")->assertOk()
            ->assertInertia(fn ($page) => $page->where('email', 'anna@proloco.it'));
    }

    public function test_the_command_takes_how_many_days_the_invite_lasts()
    {
        $this->freezeSecond();

        $this->artisan('tenants:invite', ['email' => 'anna@proloco.it', '--days' => 3])->assertSuccessful();

        $this->assertTrue(RegistrationInvite::query()->sole()->expires_at->equalTo(now()->addDays(3)));
    }

    /**
     * An email has one pending invite, and an expired one is dropped: it
     * holds the email of someone who didn't join.
     */
    public function test_a_new_invite_revokes_the_pending_one_and_drops_the_expired()
    {
        $used = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));
        RegistrationInvite::query()->update(['used_at' => now()]);
        $first = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));
        $other = RegistrationInvite::issue('bruno@proloco.it', now()->addDays(14));
        $expired = RegistrationInvite::issue('carla@proloco.it', now()->subMinute());

        $second = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));

        $this->get("/register?invite={$first}")->assertNotFound();
        $this->get("/register?invite={$second}")->assertOk();
        $this->get("/register?invite={$other}")->assertOk();
        $this->assertTrue(RegistrationInvite::query()->where('token_hash', hash('sha256', $used))->exists());
        $this->assertFalse(RegistrationInvite::query()->where('token_hash', hash('sha256', $expired))->exists());
    }

    public function test_the_command_refuses_an_invite_the_sign_up_would_refuse()
    {
        Person::factory()->for(Tenant::query()->sole())->create(['email' => 'taken@proloco.it']);

        $this->artisan('tenants:invite', ['email' => 'not-an-email'])->assertFailed();
        $this->artisan('tenants:invite', ['email' => 'Taken@ProLoco.it'])
            ->expectsOutputToContain('already belongs to a person')
            ->assertFailed();
        $this->artisan('tenants:invite', ['email' => 'anna@proloco.it', '--days' => 0])->assertFailed();
        $this->artisan('tenants:invite', ['email' => 'anna@proloco.it', '--days' => 'many'])->assertFailed();

        $this->assertSame(0, RegistrationInvite::count());
    }

    /**
     * @return array<string, string>
     */
    private function form(string $email, string $invite): array
    {
        return [
            'invite' => $invite,
            'name' => 'Anna',
            'association' => 'Pro Loco Nuova',
            'email' => $email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ];
    }
}
