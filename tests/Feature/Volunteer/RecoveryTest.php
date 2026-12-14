<?php

namespace Tests\Feature\Volunteer;

use App\Models\Person;
use App\Models\Tenant;
use App\Notifications\MagicLinkRecovery;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_person_with_an_email_gets_a_fresh_link_automatically()
    {
        Notification::fake();
        $person = Person::factory()->create(['email' => 'maria@example.com']);

        $this->post('/recover', ['contact' => 'maria@example.com'])
            ->assertRedirect()
            ->assertSessionHas('recoveryRequested', true);

        Notification::assertSentTo($person, MagicLinkRecovery::class);
        $this->assertSame(1, $person->magicLinks()->whereNull('last_used_at')->count());
    }

    public function test_a_phone_only_person_flags_the_request_for_the_organizer()
    {
        Notification::fake();
        $person = Person::factory()->create(['phone' => '+39 333 1234567', 'email' => null]);

        // Different formatting, same number.
        $this->post('/recover', ['contact' => '3331234567'])->assertRedirect();

        Notification::assertNothingSent();
        $this->assertNotNull($person->fresh()->link_requested_at);
    }

    public function test_an_unknown_contact_gets_the_same_neutral_answer()
    {
        Notification::fake();

        $this->post('/recover', ['contact' => 'nessuno@example.com'])
            ->assertRedirect()
            ->assertSessionHas('recoveryRequested', true);

        Notification::assertNothingSent();
    }

    public function test_the_same_email_in_two_tenants_recovers_both_people()
    {
        Notification::fake();
        $one = Person::factory()->create(['email' => 'maria@example.com']);
        $two = Person::factory()->create(['email' => 'maria@example.com']);

        $this->post('/recover', ['contact' => 'maria@example.com']);

        Notification::assertSentTo($one, MagicLinkRecovery::class);
        Notification::assertSentTo($two, MagicLinkRecovery::class);
    }

    /**
     * Recovery has no association to start from: the contact is looked up
     * in every one (ADR-003). A tenant scope (step 10) must leave it so.
     *
     * @see docs/review/03-roadmap.md step 10
     */
    public function test_recovery_by_phone_flags_people_in_every_tenant()
    {
        Notification::fake();
        $one = Person::factory()->create(['phone' => '+39 333 1234567', 'email' => null]);
        $two = Person::factory()->create(['phone' => '333 123 4567', 'email' => null]);
        $this->assertNotSame($one->tenant_id, $two->tenant_id);
        $other = Person::factory()->create(['phone' => '+39 333 7654321', 'email' => null]);

        $this->post('/recover', ['contact' => '3331234567'])->assertRedirect();

        Notification::assertNothingSent();
        $this->assertNotNull($one->fresh()->link_requested_at);
        $this->assertNotNull($two->fresh()->link_requested_at);
        $this->assertNull($other->fresh()->link_requested_at);
    }

    public function test_generating_a_new_link_clears_the_pending_request()
    {
        $user = Person::factory()->organizer()->for(Tenant::factory())->create();
        $person = Person::factory()->create([
            'tenant_id' => $user->tenant_id,
            'link_requested_at' => now(),
        ]);

        $this->actingAs($user)->post("/people/{$person->id}/magic-link");

        $this->assertNull($person->fresh()->link_requested_at);
    }

    /**
     * Was test_bug_adr004_recovery_rotates_remember_token: anyone who knew
     * someone's email logged them out of every device, as the recovery link
     * rotated remember_token like the organizer's kill switch.
     *
     * @see docs/review/03-roadmap.md step 1.5
     */
    public function test_recovery_keeps_the_remembered_devices()
    {
        Notification::fake();
        $person = Person::factory()->create(['email' => 'maria@example.com', 'remember_token' => 'sessione-ricordata']);

        $this->post('/recover', ['contact' => 'maria@example.com']);

        Notification::assertSentTo($person, MagicLinkRecovery::class);
        $this->assertSame('sessione-ricordata', $person->fresh()->remember_token);
    }

    /**
     * Was test_bug_adr004_recovery_is_case_sensitive: emails are stored
     * lower-case, recovery compared what was typed, so the capital letter a
     * phone keyboard adds found nobody. Spaces around it too.
     *
     * @see docs/review/03-roadmap.md step 1.5
     */
    public function test_recovery_ignores_case_and_spaces()
    {
        Notification::fake();
        $person = Person::factory()->create(['email' => 'maria@example.com']);

        $this->post('/recover', ['contact' => ' Maria@Example.com '])->assertSessionHas('recoveryRequested', true);

        Notification::assertSentTo($person, MagicLinkRecovery::class);
        $this->assertSame(1, $person->magicLinks()->count());
    }

    /**
     * A recovery replaces the pending link: one link per person (D17).
     *
     * @see docs/review/03-roadmap.md step 1.5
     */
    public function test_recovery_replaces_the_pending_link()
    {
        Notification::fake();
        $person = Person::factory()->create(['email' => 'maria@example.com']);
        $old = $person->createMagicLink();

        $this->post('/recover', ['contact' => 'maria@example.com']);

        $this->assertSame(1, $person->magicLinks()->count());
        $this->get("/v/{$old}");
        $this->assertGuest();
    }

    /**
     * Fixed with S.2b: the forgot-password form trims and lower-cases the
     * email before looking for the account.
     */
    public function test_forgot_password_ignores_case_and_spaces()
    {
        Notification::fake();
        $account = Person::factory()->withPassword()->create(['email' => 'maria@example.com']);

        $this->post('/forgot-password', ['email' => ' Maria@Example.com '])->assertSessionHasNoErrors();

        Notification::assertSentTo($account, ResetPassword::class);
    }

    /**
     * The kill switch stays the organizer's: a new link logs the person out
     * of every remembered device. Must stay green after step 1.5.
     */
    public function test_organizer_regeneration_still_kills_sessions()
    {
        $organizer = Person::factory()->organizer()->create();
        $person = Person::factory()->create(['tenant_id' => $organizer->tenant_id, 'remember_token' => 'sessione-ricordata']);

        $this->actingAs($organizer)->post("/people/{$person->id}/magic-link")->assertSessionHas('magicLink');

        $this->assertNotSame('sessione-ricordata', $person->fresh()->remember_token);
    }
}
