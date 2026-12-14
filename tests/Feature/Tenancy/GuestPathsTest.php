<?php

namespace Tests\Feature\Tenancy;

use App\Enums\Role;
use App\Models\Person;
use App\Models\PersonRole;
use App\Notifications\MagicLinkRecovery;
use App\Notifications\SignInWithPassword;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The paths a guest walks before anyone is signed in (ADR-003): they start
 * with no association, find their person by a credential or a token, and
 * land in that person's association, with none of the other's data. A
 * device already signed in to the other association changes nothing: the
 * link and the recovery answer each person in their own association.
 *
 * @see docs/review/03-roadmap.md step 10.3
 */
class GuestPathsTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    public function test_the_login_lands_each_account_on_its_page()
    {
        foreach ([[$this->b, $this->a], [$this->a, $this->b]] as [$own, $other]) {
            foreach (['organizer' => '/dashboard', 'manager' => '/manage/overview'] as $who => $home) {
                $this->resetToAWorker();

                $this->post('/login', ['email' => $own[$who]->email, 'password' => 'password'])->assertRedirect($home);
                $this->assertAuthenticatedAs($own[$who]);
                $this->get($home)->assertOk()->assertSee($own['marker'])->assertDontSee($other['marker']);

                Auth::logout();
            }
        }
    }

    public function test_the_remember_cookie_alone_opens_the_home()
    {
        $manager = $this->b['manager'];
        $manager->forceFill(['remember_token' => Str::random(60)])->save();
        $this->resetToAWorker();

        $this->withCookie(Auth::guard()->getRecallerName(), "{$manager->id}|{$manager->remember_token}|{$manager->password}")
            ->get('/me')
            ->assertOk()
            ->assertSee('Cucina mrkb')
            ->assertDontSee('mrka');
        $this->assertAuthenticatedAs($manager);
    }

    public function test_a_forgotten_password_is_reset_and_the_account_lands_on_its_page()
    {
        Notification::fake();
        $organizer = $this->b['organizer'];

        $this->post('/forgot-password', ['email' => $organizer->email])->assertSessionHasNoErrors();

        $token = null;
        Notification::assertSentTo($organizer, ResetPassword::class, function (ResetPassword $notification) use (&$token) {
            $token = $notification->token;

            return true;
        });

        $this->get("/reset-password/{$token}")->assertOk()->assertSee($organizer->email);
        $this->post('/reset-password', ['token' => $token, 'password' => 'nuova-password-1', 'password_confirmation' => 'nuova-password-1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $this->post('/login', ['email' => $organizer->email, 'password' => 'nuova-password-1'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertSee('mrkb')->assertDontSee('mrka');
    }

    public function test_the_join_link_signs_a_new_volunteer_into_its_association()
    {
        $token = $this->b['tenant']->inviteToken();

        $this->get("/join/{$token}")->assertOk()->assertSee('Associazione mrkb');
        $this->post("/join/{$token}", ['name' => 'Nuova volontaria'])->assertRedirect(route('volunteer.home'));

        $joined = Person::query()->where('name', 'Nuova volontaria')->sole();
        $this->assertSame($this->b['tenant']->id, $joined->tenant_id);
        $this->assertAuthenticatedAs($joined);
        $this->get('/me')->assertOk()->assertSee('Cucina mrkb')->assertDontSee('mrka');
    }

    public function test_a_magic_link_opens_from_a_fresh_device()
    {
        $volunteer = $this->b['volunteer'];

        $this->get('/v/'.$volunteer->createMagicLink())->assertRedirect(route('volunteer.home'));

        $this->assertAuthenticatedAs($volunteer);
        $this->get('/me')->assertOk()->assertSee('Cucina mrkb')->assertDontSee('mrka');
    }

    public function test_an_accounts_old_link_is_refused_from_a_fresh_device()
    {
        $token = $this->invitedManager()->createMagicLink();

        $this->get("/v/{$token}")
            ->assertNotFound()
            ->assertInertia(fn ($page) => $page->component('Volunteer/LinkInvalid')->where('reason', 'account'));
        $this->assertGuest();
    }

    public function test_a_link_of_the_other_association_switches_the_device_after_asking()
    {
        $volunteer = $this->b['volunteer'];
        $token = $volunteer->createMagicLink();

        $this->actingAs($this->a['volunteer'])
            ->get("/v/{$token}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Volunteer/SwitchIdentity')->where('newName', $volunteer->name));

        $this->post("/v/{$token}/switch")->assertRedirect(route('volunteer.home'));

        $this->assertAuthenticatedAs($volunteer);
        $this->get('/me')->assertOk()->assertSee('Cucina mrkb')->assertDontSee('mrka');
    }

    /**
     * The roles that make an account are read in the person's association,
     * not in the device's: the link stays refused, also through the switch.
     */
    public function test_an_accounts_old_link_is_refused_on_a_device_of_the_other_association()
    {
        $token = $this->invitedManager()->createMagicLink();

        $this->actingAs($this->a['volunteer'])
            ->get("/v/{$token}")
            ->assertNotFound()
            ->assertInertia(fn ($page) => $page->component('Volunteer/LinkInvalid')->where('reason', 'account'));
        $this->post("/v/{$token}/switch")->assertNotFound();

        $this->assertAuthenticatedAs($this->a['volunteer']);
    }

    /**
     * One email, two associations: an invited manager of B (an account
     * without a password yet) and a plain volunteer of A. Each gets the
     * answer of their own association, from a fresh device and from one
     * signed in to A.
     */
    public function test_the_recovery_answers_each_person_in_their_own_association()
    {
        Notification::fake();
        $manager = $this->invitedManager();
        $volunteer = Person::factory()->create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Omonima mrka', 'email' => $manager->email]);
        $account = $this->b['manager'];

        foreach (['from a fresh device' => null, 'from a device signed in to A' => $this->a['organizer']] as $device => $signedIn) {
            $this->resetToAWorker();
            $manager->forceFill(['link_requested_at' => null])->save();
            if ($signedIn) {
                $this->actingAs($signedIn);
            }

            $this->post('/recover', ['contact' => $manager->email])->assertSessionHas('recoveryRequested', true);
            $this->post('/recover', ['contact' => $account->email])->assertSessionHas('recoveryRequested', true);

            // The invited manager: the request reaches B's organizer.
            $this->assertNotNull($manager->fresh()->link_requested_at, $device);
            Notification::assertNotSentTo($manager, MagicLinkRecovery::class);
            // The volunteer of A: a fresh link by email, in place of the last.
            Notification::assertSentToTimes($volunteer, MagicLinkRecovery::class, $signedIn ? 2 : 1);
            $this->assertSame(1, $volunteer->magicLinks()->count(), $device);
            // B's manager with a password: told to use it.
            Notification::assertSentToTimes($account, SignInWithPassword::class, $signedIn ? 2 : 1);
        }

        $this->assertSame(0, $manager->magicLinks()->count());
    }

    public function test_a_new_association_registers_and_lands_on_its_dashboard()
    {
        config(['fieste.registration_enabled' => true]);

        $this->post('/register', [
            'name' => 'Nuova organizzatrice',
            'association' => 'Pro loco nuova',
            'email' => 'nuova@example.com',
            'password' => 'password-sicura-1',
            'password_confirmation' => 'password-sicura-1',
            'terms' => true,
        ])->assertRedirect(route('dashboard'));

        $organizer = Person::query()->where('email', 'nuova@example.com')->sole();
        $this->assertAuthenticatedAs($organizer);
        $this->assertNotContains($organizer->tenant_id, [$this->a['tenant']->id, $this->b['tenant']->id]);
        $this->get('/dashboard')->assertOk()->assertDontSee('mrka')->assertDontSee('mrkb');
    }

    /**
     * An area manager of B named but not active yet: an account without a
     * password, which only their role makes one (D26).
     */
    private function invitedManager(): Person
    {
        $manager = Person::factory()->create(['tenant_id' => $this->b['tenant']->id, 'name' => 'Invitata mrkb', 'email' => 'invitata.mrkb@example.com']);
        PersonRole::factory()->create(['person_id' => $manager->id, 'role' => Role::AreaManager, 'area_id' => $this->b['area']->id]);

        return $manager;
    }
}
