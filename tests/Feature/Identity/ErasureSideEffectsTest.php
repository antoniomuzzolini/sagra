<?php

namespace Tests\Feature\Identity;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Department;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\SeatFreed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * What erasing oneself leaves behind (ADR-010): the seat on a future shift,
 * the past history, the contact and the ways in.
 *
 * @see docs/review/03-roadmap.md step 1.4
 */
class ErasureSideEffectsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->tenant = Tenant::factory()->create();
        $this->area = Area::factory()->for(Event::factory()->for($this->tenant))->create([
            'department_id' => Department::factory()->for($this->tenant)->create()->id,
        ]);
    }

    /**
     * Was test_bug_adr010_self_erasure_frees_the_seat_silently: the seat
     * went and the shift was short of one, but nobody heard it. Now the
     * area's department hears it, as when someone withdraws: since step 5.3
     * that includes who worked there in an earlier edition.
     */
    public function test_self_erasure_tells_the_area_a_seat_is_free()
    {
        $shift = $this->shift(now()->addDays(3), needed: 1);
        $person = $this->assignedTo($shift);
        $colleague = $this->volunteerOfTheArea();

        $this->actingAs($person)->delete('/me/erase')->assertRedirect('/');

        $this->assertSame(0, $shift->signups()->where('status', SignupStatus::Assigned)->count());
        Notification::assertSentTo($colleague, SeatFreed::class, fn (SeatFreed $notification) => $notification->shift->is($shift));
    }

    /**
     * Only the shifts left short are announced: not a past one, not one
     * still covered, not one the person had only offered for.
     */
    public function test_only_a_future_shift_left_short_is_announced()
    {
        $person = Person::factory()->for($this->tenant)->create();
        $past = $this->shift(now()->subDays(3), needed: 1);
        $covered = $this->shift(now()->addDays(3), needed: 1);
        $offered = $this->shift(now()->addDays(4), needed: 1);
        ShiftSignup::factory()->assigned()->for($past)->for($person)->create();
        ShiftSignup::factory()->assigned()->for($covered)->for($person)->create();
        $this->assignedTo($covered);
        ShiftSignup::factory()->for($offered)->for($person)->create(['status' => SignupStatus::Available]);
        $colleague = $this->volunteerOfTheArea();

        $this->actingAs($person)->delete('/me/erase')->assertRedirect('/');

        Notification::assertNotSentTo($colleague, SeatFreed::class);
    }

    /**
     * The past shift keeps the signup, on the anonymous row: it still counts
     * for the year, and says nothing about who it was.
     */
    public function test_past_history_still_counts_as_anonymous()
    {
        $past = $this->shift(now()->subDays(3), needed: 2);
        $person = $this->assignedTo($past);
        $this->assignedTo($past);

        $this->actingAs($person)->delete('/me/erase')->assertRedirect('/');

        $this->assertSame(2, $past->signups()->where('status', SignupStatus::Assigned)->count());
        $kept = ShiftSignup::query()->where('shift_id', $past->id)->where('person_id', $person->id)->firstOrFail();
        $this->assertSame('Utente rimosso', Person::withTrashed()->findOrFail($kept->person_id)->name);
    }

    /**
     * Erasing clears the phone and the email, so a new person of the same
     * association can use them.
     */
    public function test_a_contact_can_be_reused_after_self_erasure()
    {
        $organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $person = Person::factory()->for($this->tenant)->create(['phone' => '+39 333 1112222', 'email' => 'mario@example.com']);

        $this->actingAs($person)->delete('/me/erase')->assertRedirect('/');

        $this->actingAs($organizer)->post('/people', ['name' => 'Di nuovo', 'phone' => '+39 333 1112222', 'email' => 'mario@example.com'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Di nuovo', Person::query()->where('phone', '+39 333 1112222')->sole()->name);
    }

    /**
     * Neither a link sent before nor the old password opens the account.
     */
    public function test_an_erased_person_can_no_longer_get_in()
    {
        Person::factory()->organizer()->for($this->tenant)->create(); // not the last organizer
        $person = Person::factory()->organizer()->withPassword()->for($this->tenant)->create(['email' => 'mario@example.com']);
        $token = $person->createMagicLink();

        $this->actingAs($person)->delete('/me/erase')->assertRedirect('/');
        $this->assertGuest();

        $this->get("/v/{$token}");
        $this->assertGuest();

        $this->post('/login', ['email' => 'mario@example.com', 'password' => 'password']);
        $this->assertGuest();
    }

    private function shift(\DateTimeInterface $startsAt, int $needed): Shift
    {
        return Shift::factory()->for($this->area)->create([
            'starts_at' => $startsAt,
            'ends_at' => (clone $startsAt)->modify('+4 hours'),
            'needed_people' => $needed,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assignedTo(Shift $shift, array $attributes = []): Person
    {
        $person = Person::factory()->for($this->tenant)->create($attributes);
        ShiftSignup::factory()->assigned()->for($shift)->for($person)->create();

        return $person;
    }

    /**
     * Someone who has worked in the area's department, in last year's
     * edition: the seat-freed broadcast goes to them (D18, D28). With an
     * email, so the notification has a channel.
     *
     * @see docs/review/03-roadmap.md step 5.3
     */
    private function volunteerOfTheArea(): Person
    {
        $lastYear = Area::factory()->for(Event::factory()->for($this->tenant))->create(['department_id' => $this->area->department_id]);
        $shift = Shift::factory()->for($lastYear)->create(['starts_at' => now()->subYear(), 'ends_at' => now()->subYear()->addHours(4)]);

        return $this->assignedTo($shift, ['email' => 'collega@example.com']);
    }
}
