<?php

namespace Tests\Feature\Legal;

use App\Models\Person;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The privacy notice each association gives its volunteers (ADR-010, step
 * 8): linked from /join, where they sign up, and readable before signing
 * up. The association is the controller, so the notice names it and its
 * privacy contact, escaped like any data.
 *
 * @see docs/review/03-roadmap.md step 8
 */
class PrivacyNoticeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create([
            'name' => 'Pro Loco Esempio',
            'settings' => ['privacy_contact' => 'privacy@prolocoesempio.it'],
        ]);
    }

    public function test_join_links_the_associations_privacy_notice()
    {
        $token = $this->tenant->inviteToken();

        $this->get("/join/{$token}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Volunteer/Join')->where('token', $token));

        $this->get(route('privacy.join', $token))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Legal/Document')
            ->where('title', 'Informativa sulla privacy')
            ->where('html', fn (string $html) => str_contains($html, '<strong>Pro Loco Esempio</strong>')
                && str_contains($html, 'privacy@prolocoesempio.it')));
    }

    public function test_an_unknown_invite_has_no_notice()
    {
        $this->get('/join/nope/informativa')->assertNotFound();
    }

    public function test_a_volunteer_reads_their_associations_notice_and_a_guest_the_generic_one()
    {
        $volunteer = Person::factory()->for($this->tenant)->create();

        $this->actingAs($volunteer)->get('/informativa')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('html', fn (string $html) => str_contains($html, 'Pro Loco Esempio')));

        auth()->logout();
        $this->get('/informativa')->assertOk()->assertInertia(fn (Assert $page) => $page->where('html', fn (string $html) => ! str_contains($html, 'Pro Loco Esempio')
            && str_contains($html, 'l&#039;associazione che ti ha invitato')
            && str_contains($html, 'i referenti dell&#039;associazione che ti hanno invitato')
            && ! str_contains($html, '{')));
    }

    /**
     * An organizer types the name and the contact: neither is markup.
     */
    public function test_the_associations_name_and_contact_are_escaped()
    {
        $this->tenant->update([
            'name' => '<img src=x onerror=alert(1)> [clic](javascript:alert(2))',
            'settings' => ['privacy_contact' => '<script>alert(3)</script>'],
        ]);

        $this->get(route('privacy.join', $this->tenant->inviteToken()))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('html', fn (string $html) => ! str_contains($html, '<img')
                && ! str_contains($html, '<script')
                && ! str_contains($html, 'href="javascript')
                && str_contains($html, '&lt;img src=x onerror=alert(1)&gt;')));
    }

    public function test_the_organizer_sets_the_privacy_contact()
    {
        $organizer = Person::factory()->organizer()->for($this->tenant)->create();

        $this->actingAs($organizer)->put('/organization', [
            'name' => 'Pro Loco Esempio',
            'notify_seat_freed' => true,
            'notify_new_shifts' => true,
            'privacy_contact' => 'Mario Rossi, 333 1234567',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Mario Rossi, 333 1234567', $this->tenant->fresh()->setting('privacy_contact'));
        $this->get('/organization')->assertInertia(fn (Assert $page) => $page->where('organization.privacyContact', 'Mario Rossi, 333 1234567'));
        $this->get('/informativa')->assertInertia(fn (Assert $page) => $page->where('html', fn (string $html) => str_contains($html, 'Mario Rossi, 333 1234567')));
    }
}
