<?php

namespace Tests\Feature\Shifts;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\AssignmentConfirmed;
use App\Notifications\SeatFreed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Manage\RunsTheArea;
use Tests\TestCase;

/**
 * The moderation of a signup on PUT /me/signups/{signup} (ADR-002): every
 * starting state × requested state × who runs the area, with its effects
 * on the signup and its notifications.
 *
 * - "Sei confermato" (AssignmentConfirmed) goes to the person when the
 *   signup becomes assigned, unless it already was.
 * - "Si è liberato un posto" (SeatFreed) goes to the area's volunteers when
 *   an assigned signup stops being so and the shift drops below its
 *   headcount.
 *
 * @see docs/review/03-roadmap.md step 0.5
 */
class ModerationStateTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheArea;

    private Area $area;

    private Shift $shift;

    private Person $volunteer;

    private Person $areaVolunteer;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $tenant = Tenant::factory()->create();
        Person::factory()->organizer()->create(['tenant_id' => $tenant->id]);
        $event = Event::factory()->create(['tenant_id' => $tenant->id]);
        $this->area = Area::factory()->for($event)->create(['tenant_id' => $tenant->id]);
        $this->shift = Shift::factory()->for($this->area)->create([
            'tenant_id' => $tenant->id,
            'starts_at' => now()->addDays(3)->setTime(18, 0),
            'ends_at' => now()->addDays(3)->setTime(22, 0),
            'needed_people' => 1,
        ]);
        $this->volunteer = Person::factory()->create(['tenant_id' => $tenant->id, 'email' => 'volontaria@example.com']);

        // Someone who worked in the area: the audience of SeatFreed.
        $this->areaVolunteer = Person::factory()->create(['tenant_id' => $tenant->id, 'email' => 'storico@example.com']);
        $other = Shift::factory()->for($this->area)->create(['tenant_id' => $tenant->id, 'starts_at' => now()->addDays(4)->setTime(18, 0), 'ends_at' => now()->addDays(4)->setTime(22, 0)]);
        ShiftSignup::factory()->assigned()->create(['shift_id' => $other->id, 'person_id' => $this->areaVolunteer->id]);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function transitions(): array
    {
        $cases = [];
        foreach (['available', 'assigned', 'declined'] as $from) {
            foreach (['available', 'assigned', 'declined'] as $to) {
                foreach (self::runners() as $label => [$who]) {
                    $cases["{$from} → {$to}, {$label}"] = [$from, $to, $who];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('transitions')]
    public function test_a_moderation_moves_the_signup_and_notifies_as_the_states_say(string $from, string $to, string $who)
    {
        $runner = $this->runner($who, $this->area);
        $signup = ShiftSignup::factory()->create([
            'shift_id' => $this->shift->id,
            'person_id' => $this->volunteer->id,
            'status' => $from,
            'assigned_at' => $from === 'assigned' ? now()->subDay() : null,
            'assigned_by' => null,
            'substitution_requested_at' => now()->subHour(),
        ]);

        $this->actingAs($runner)->put("/me/signups/{$signup->id}", ['status' => $to])->assertRedirect()->assertSessionHasNoErrors();

        $signup->refresh();
        $this->assertSame(SignupStatus::from($to), $signup->status);
        $this->assertSame($to === 'assigned', $signup->assigned_at !== null, 'assigned_at');
        $this->assertSame($to === 'assigned' ? $runner->id : null, $signup->assigned_by, 'assigned_by');
        $this->assertNull($signup->substitution_requested_at, 'a moderation clears the substitution request');

        $confirmed = $to === 'assigned' && $from !== 'assigned';
        $freed = $from === 'assigned' && $to !== 'assigned';
        Notification::assertSentToTimes($this->volunteer, AssignmentConfirmed::class, $confirmed ? 1 : 0);
        Notification::assertSentToTimes($this->areaVolunteer, SeatFreed::class, $freed ? 1 : 0);
        Notification::assertNotSentTo($this->volunteer, SeatFreed::class);
        Notification::assertNotSentTo($runner, SeatFreed::class);
    }

    public function test_a_manager_confirming_their_own_availability_gets_no_notification()
    {
        $manager = $this->runner('manager', $this->area);
        $signup = ShiftSignup::factory()->create(['shift_id' => $this->shift->id, 'person_id' => $manager->id, 'status' => SignupStatus::Available]);

        $this->actingAs($manager)->put("/me/signups/{$signup->id}", ['status' => 'assigned'])->assertRedirect();

        $this->assertSame(SignupStatus::Assigned, $signup->fresh()->status);
        Notification::assertNothingSent();
    }

    public function test_a_seat_freed_on_a_shift_still_covered_notifies_nobody()
    {
        $this->shift->update(['needed_people' => 1]);
        $signup = ShiftSignup::factory()->assigned()->create(['shift_id' => $this->shift->id, 'person_id' => $this->volunteer->id]);
        ShiftSignup::factory()->assigned()->create(['shift_id' => $this->shift->id, 'person_id' => Person::factory()->create(['tenant_id' => $this->area->tenant_id])->id]);

        $this->actingAs($this->runner('manager', $this->area))->put("/me/signups/{$signup->id}", ['status' => 'available'])->assertRedirect();

        Notification::assertNotSentTo($this->areaVolunteer, SeatFreed::class);
    }
}
