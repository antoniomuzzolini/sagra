<?php

namespace Tests\Feature\Legal;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\RegistrationInvite;
use App\Models\Tenant;
use App\Support\Legal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * On Fieste SaaS (LEGAL_SAAS) an association accepts the terms and the data
 * processing agreement (art. 28 GDPR): at sign-up, or, for one that hasn't
 * accepted the current version, through the page every organizer request
 * leads to. The version, the date and who accepted stay on the tenant. A
 * self-hosted instance shows no terms and asks nothing.
 *
 * @see docs/review/03-roadmap.md step 8
 */
class TermsAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        config(['fieste.legal.saas' => true]);
        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
    }

    public function test_an_organizer_without_acceptance_does_not_open_the_dashboard()
    {
        foreach (['/dashboard', '/people', '/organization', '/me'] as $url) {
            $this->actingAs($this->organizer)->get($url)->assertRedirect(route('legal.accept'));
        }
        $this->actingAs($this->organizer)->post('/events', ['name' => 'Sagra'])->assertRedirect(route('legal.accept'));
        $this->assertSame(0, Event::count());

        // What they need to accept stays open, and so does the way out.
        $this->get(route('legal.accept'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Legal/Accept')
            ->where('association', $this->tenant->name)
            ->where('version', Legal::TERMS_VERSION)
            ->where('renewal', false));
        $this->get('/termini')->assertOk();
        $this->get('/accordo-trattamento')->assertOk();
        $this->get('/informativa')->assertOk();
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_accepting_saves_version_date_and_author()
    {
        $this->actingAs($this->organizer)->post(route('legal.accept.store'), ['terms' => '1'])
            ->assertRedirect(route('dashboard'));

        $tenant = $this->tenant->fresh();
        $this->assertSame(Legal::TERMS_VERSION, $tenant->terms_version);
        $this->assertTrue($tenant->terms_accepted_at->equalTo(now()));
        $this->assertTrue($tenant->termsAcceptedBy->is($this->organizer));

        $this->get('/dashboard')->assertOk();
        $this->get(route('legal.accept'))->assertRedirect(route('dashboard'));

        // Accepted already: a second post changes nothing.
        $this->travel(1)->day();
        $this->post(route('legal.accept.store'), ['terms' => '1'])->assertRedirect(route('dashboard'));
        $this->assertTrue($this->tenant->fresh()->terms_accepted_at->equalTo($tenant->terms_accepted_at));
    }

    public function test_accepting_needs_the_box_ticked()
    {
        $this->actingAs($this->organizer)->from(route('legal.accept'))->post(route('legal.accept.store'), [])
            ->assertSessionHasErrors(['terms' => 'Per continuare accetta i termini e l\'accordo sul trattamento dei dati.']);

        $this->assertNull($this->tenant->fresh()->terms_version);
    }

    /**
     * New terms, new acceptance: the old one stays until then.
     */
    public function test_a_new_version_asks_again()
    {
        $this->tenant->forceFill(['terms_version' => '2026-01', 'terms_accepted_at' => now()->subYear(), 'terms_accepted_by' => $this->organizer->id])->save();

        $this->actingAs($this->organizer)->get('/dashboard')->assertRedirect(route('legal.accept'));
        $this->get(route('legal.accept'))->assertInertia(fn (Assert $page) => $page->where('renewal', true));
    }

    /**
     * They can't accept for the association: they carry on.
     */
    public function test_managers_and_volunteers_are_not_stopped()
    {
        $event = Event::factory()->for($this->tenant)->create();
        $manager = Person::factory()->withPassword()->for($this->tenant)->create();
        $area = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id]);
        PersonRole::factory()->for($manager)->for($event)->create(['tenant_id' => $this->tenant->id, 'role' => Role::AreaManager, 'area_id' => $area->id]);
        $volunteer = Person::factory()->for($this->tenant)->create();

        $this->actingAs($volunteer)->get('/me')->assertOk();
        $this->actingAs($manager)->get('/me')->assertOk();
        $this->actingAs($manager)->get(route('legal.accept'))->assertForbidden();
        $this->actingAs($manager)->post(route('legal.accept.store'), ['terms' => '1'])->assertForbidden();
        $this->assertNull($this->tenant->fresh()->terms_version);
    }

    public function test_a_self_hosted_instance_shows_no_terms_and_asks_nothing()
    {
        config(['fieste.legal.saas' => false]);

        $this->actingAs($this->organizer)->get('/dashboard')->assertOk();
        $this->get('/termini')->assertNotFound();
        $this->get('/accordo-trattamento')->assertNotFound();
        // Nothing to accept: on to the dashboard, and nothing saved.
        $this->get(route('legal.accept'))->assertRedirect(route('dashboard'));
        $this->post(route('legal.accept.store'), ['terms' => '1'])->assertRedirect(route('dashboard'));
        $this->assertNull($this->tenant->fresh()->terms_version);
        $this->get('/informativa')->assertOk();
    }

    public function test_registering_through_an_invite_accepts_the_terms()
    {
        $token = RegistrationInvite::issue('nuova@example.com', now()->addDays(14));

        $this->get("/register?invite={$token}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('termsVersion', Legal::TERMS_VERSION));

        $this->post('/register', $this->registration($token))
            ->assertSessionHasErrors(['terms' => 'Per continuare accetta i termini e l\'accordo sul trattamento dei dati.']);
        $this->assertGuest();
        $this->assertSame(1, Tenant::count());

        $this->post('/register', $this->registration($token) + ['terms' => '1'])->assertRedirect(route('dashboard', absolute: false));

        $tenant = Tenant::where('name', 'Seconda Pro Loco')->sole();
        $this->assertSame(Legal::TERMS_VERSION, $tenant->terms_version);
        $this->assertTrue($tenant->terms_accepted_at->equalTo(now()));
        $this->assertTrue($tenant->termsAcceptedBy->is(auth()->user()));
        $this->get('/dashboard')->assertOk();
    }

    public function test_a_self_hosted_sign_up_asks_no_terms()
    {
        config(['fieste.legal.saas' => false]);
        $token = RegistrationInvite::issue('nuova@example.com', now()->addDays(14));

        $this->get("/register?invite={$token}")->assertInertia(fn (Assert $page) => $page->where('termsVersion', null));
        $this->post('/register', $this->registration($token))->assertRedirect(route('dashboard', absolute: false));

        $this->assertNull(Tenant::where('name', 'Seconda Pro Loco')->sole()->terms_version);
    }

    private function registration(string $invite): array
    {
        return [
            'invite' => $invite,
            'name' => 'Nuova Organizzatrice',
            'association' => 'Seconda Pro Loco',
            'email' => 'nuova@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ];
    }
}
