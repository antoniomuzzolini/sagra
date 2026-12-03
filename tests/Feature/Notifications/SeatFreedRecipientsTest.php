<?php

namespace Tests\Feature\Notifications;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\SeatFreed;
use App\Support\SeatFreedNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Who hears "si è liberato un posto" (ADR-009): the area's volunteers by
 * soft membership (D18), minus whoever acted and whoever is on the shift;
 * nobody when the shift has started or is still covered.
 *
 * @see docs/review/03-roadmap.md step 0.7
 */
class SeatFreedRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Area $area;

    private Person $actor;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->tenant = Tenant::factory()->create();
        $this->area = Area::factory()->for(Event::factory()->for($this->tenant))->create(['tenant_id' => $this->tenant->id]);
        $this->actor = $this->withSignupIn($this->area, SignupStatus::Assigned);
    }

    public function test_the_areas_volunteers_hear_it_and_nobody_else()
    {
        $shift = $this->shiftMissingOne(now()->addDays(3));

        $heard = [
            'worked in the area' => $this->withSignupIn($this->area, SignupStatus::Assigned),
            'offered in the area' => $this->withSignupIn($this->area, SignupStatus::Available),
            'declined in the area' => $this->withSignupIn($this->area, SignupStatus::Declined),
            // Unlike "nuovi turni", organizers are not left out.
            'organizer with history' => $this->withSignupIn($this->area, SignupStatus::Assigned, Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id])),
        ];

        $otherArea = Area::factory()->for($this->area->event)->create(['tenant_id' => $this->tenant->id]);
        $deleted = $this->withSignupIn($this->area, SignupStatus::Assigned);
        $deleted->delete();
        $notHeard = [
            'the actor' => $this->actor,
            'assigned to the shift' => $shift->signups()->firstOrFail()->person,
            'offered on the shift' => $this->onShift($shift, SignupStatus::Available),
            'declined on the shift' => $this->onShift($shift, SignupStatus::Declined),
            'another area only' => $this->withSignupIn($otherArea, SignupStatus::Assigned),
            'no signups at all' => Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'nuova@example.com']),
            'deleted' => $deleted,
        ];

        SeatFreedNotifier::maybeNotify($shift, $this->actor);

        foreach ($heard as $who => $person) {
            $this->assertCount(1, Notification::sent($person, SeatFreed::class), "Not sent to: {$who}");
        }

        foreach ($notHeard as $who => $person) {
            $this->assertCount(0, Notification::sent($person, SeatFreed::class), "Sent to: {$who}");
        }
    }

    public function test_a_past_shift_frees_no_seat()
    {
        $this->withSignupIn($this->area, SignupStatus::Assigned);

        SeatFreedNotifier::maybeNotify($this->shiftMissingOne(now()->subDay()), $this->actor);

        Notification::assertNothingSent();
    }

    public function test_a_shift_already_under_way_frees_no_seat()
    {
        $this->withSignupIn($this->area, SignupStatus::Assigned);

        SeatFreedNotifier::maybeNotify($this->shiftMissingOne(now()->subHour()), $this->actor);

        Notification::assertNothingSent();
    }

    public function test_a_shift_still_covered_frees_no_seat()
    {
        $this->withSignupIn($this->area, SignupStatus::Assigned);
        $shift = $this->shiftMissingOne(now()->addDays(3));
        $this->onShift($shift, SignupStatus::Assigned);

        SeatFreedNotifier::maybeNotify($shift, $this->actor);

        Notification::assertNothingSent();
    }

    /**
     * A shift of the area starting at $start, for two people, with one
     * assigned (reachable by email): one seat is free.
     */
    private function shiftMissingOne(\DateTimeInterface $start): Shift
    {
        $shift = Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => $start,
            'ends_at' => (clone $start)->modify('+4 hours'),
            'needed_people' => 2,
        ]);
        $this->onShift($shift, SignupStatus::Assigned);

        return $shift;
    }

    private function onShift(Shift $shift, SignupStatus $status): Person
    {
        $person = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => fake()->unique()->safeEmail()]);
        ShiftSignup::factory()->create(['shift_id' => $shift->id, 'person_id' => $person->id, 'status' => $status]);

        return $person;
    }

    /**
     * A person with one signup, in $status, on an old shift of $area.
     */
    private function withSignupIn(Area $area, SignupStatus $status, ?Person $person = null): Person
    {
        $person ??= Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => fake()->unique()->safeEmail()]);
        $old = Shift::factory()->for($area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => now()->subWeeks(2)->setTime(18, 0),
            'ends_at' => now()->subWeeks(2)->setTime(22, 0),
        ]);
        ShiftSignup::factory()->create(['shift_id' => $old->id, 'person_id' => $person->id, 'status' => $status]);

        return $person;
    }
}
