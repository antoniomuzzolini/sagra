<?php

namespace Tests\Feature\Shifts;

use App\Actions\CancelShifts;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\ShiftCancelled;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Manage\RunsTheArea;
use Tests\TestCase;

/**
 * Deleting shifts that people are assigned to (ADR-002). Since step 1.7
 * every way in goes through CancelShifts, and whoever was assigned to a
 * future shift gets ShiftCancelled.
 *
 * @see docs/review/03-roadmap.md step 0.5
 * @see docs/review/03-roadmap.md step 1.7
 */
class ShiftDeletionTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheArea;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $tenant = Tenant::factory()->create();
        Person::factory()->organizer()->create(['tenant_id' => $tenant->id]);
        $this->area = Area::factory()->for(Event::factory()->for($tenant))->create(['tenant_id' => $tenant->id]);
    }

    /**
     * The volunteer assigned by staffedShift().
     */
    private Person $assigned;

    /**
     * A shift on $day at 18:00 with a volunteer assigned, reachable by email.
     */
    private function staffedShift(string $day): Shift
    {
        $shift = Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->area->tenant_id,
            'starts_at' => "{$day} 18:00",
            'ends_at' => "{$day} 22:00",
        ]);
        $this->assigned = Person::factory()->create(['tenant_id' => $this->area->tenant_id, 'email' => 'assegnata@example.com']);
        ShiftSignup::factory()->assigned()->create(['shift_id' => $shift->id, 'person_id' => $this->assigned->id]);

        return $shift;
    }

    /**
     * The notice names the area, the edition and the time of the shift
     * that is gone: the text of ShiftCancelled::of() taken before deleting.
     */
    private function sameNotice(ShiftCancelled $expected): \Closure
    {
        return fn (ShiftCancelled $notice) => [$notice->area, $notice->event, $notice->when]
            === [$expected->area, $expected->event, $expected->when];
    }

    /**
     * Was test_bug_adr002_deleting_a_day_notifies_nobody.
     */
    #[DataProvider('runners')]
    public function test_deleting_a_day_tells_who_was_assigned(string $who)
    {
        $day = now()->addDays(3)->toDateString();
        $shift = $this->staffedShift($day);
        $expected = ShiftCancelled::of($shift);

        $this->actingAs($this->runner($who, $this->area))->delete("/areas/{$this->area->id}/shifts/day/{$day}")->assertRedirect();

        $this->assertModelMissing($shift);
        Notification::assertSentTo($this->assigned, ShiftCancelled::class, $this->sameNotice($expected));
    }

    /**
     * Was test_bug_adr002_deleting_a_shift_notifies_nobody. On DELETE
     * /me/shifts/{shift}, the route the interface uses.
     */
    #[DataProvider('runners')]
    public function test_deleting_a_shift_tells_who_was_assigned(string $who)
    {
        $shift = $this->staffedShift(now()->addDays(3)->toDateString());
        $expected = ShiftCancelled::of($shift);

        $this->actingAs($this->runner($who, $this->area))->delete("/me/shifts/{$shift->id}")->assertRedirect();

        $this->assertModelMissing($shift);
        Notification::assertSentTo($this->assigned, ShiftCancelled::class, $this->sameNotice($expected));
    }

    /**
     * The organizer's own route, while it exists.
     */
    public function test_the_organizers_route_tells_who_was_assigned_too()
    {
        $shift = $this->staffedShift(now()->addDays(3)->toDateString());
        $expected = ShiftCancelled::of($shift);

        $this->actingAs($this->runner('organizer', $this->area))->delete("/shifts/{$shift->id}")->assertRedirect();

        $this->assertModelMissing($shift);
        Notification::assertSentTo($this->assigned, ShiftCancelled::class, $this->sameNotice($expected));
    }

    /**
     * Only the assigned hear it: not who had only offered, not who deleted
     * a shift they were on themselves.
     */
    public function test_only_the_others_assigned_hear_it()
    {
        $day = now()->addDays(3)->toDateString();
        $shift = $this->staffedShift($day);
        $offered = Person::factory()->create(['tenant_id' => $this->area->tenant_id, 'email' => 'offerta@example.com']);
        ShiftSignup::factory()->create(['shift_id' => $shift->id, 'person_id' => $offered->id, 'status' => SignupStatus::Available]);
        $manager = $this->runner('manager', $this->area);
        $manager->update(['email' => 'resp@example.com']);
        ShiftSignup::factory()->assigned()->create(['shift_id' => $shift->id, 'person_id' => $manager->id]);

        $this->actingAs($manager)->delete("/areas/{$this->area->id}/shifts/day/{$day}")->assertRedirect();

        Notification::assertSentTo($this->assigned, ShiftCancelled::class);
        Notification::assertNotSentTo($offered, ShiftCancelled::class);
        Notification::assertNotSentTo($manager, ShiftCancelled::class);
    }

    /**
     * A day takes all its shifts, and every one tells its own people.
     */
    public function test_a_day_tells_each_shifts_people()
    {
        $day = now()->addDays(3)->toDateString();
        $evening = $this->staffedShift($day);
        $first = $this->assigned;
        $lunch = Shift::factory()->for($this->area)->create(['starts_at' => "{$day} 11:00", 'ends_at' => "{$day} 15:00"]);
        $second = Person::factory()->create(['tenant_id' => $this->area->tenant_id, 'email' => 'pranzo@example.com']);
        ShiftSignup::factory()->assigned()->create(['shift_id' => $lunch->id, 'person_id' => $second->id]);
        $expected = [$first->id => ShiftCancelled::of($evening), $second->id => ShiftCancelled::of($lunch)];

        $this->actingAs($this->runner('organizer', $this->area))->delete("/areas/{$this->area->id}/shifts/day/{$day}")->assertRedirect();

        $this->assertSame(0, $this->area->shifts()->count());
        foreach ([$first, $second] as $person) {
            Notification::assertSentToTimes($person, ShiftCancelled::class, 1);
            Notification::assertSentTo($person, ShiftCancelled::class, $this->sameNotice($expected[$person->id]));
        }
    }

    /**
     * The queue sends it after the shift is gone: it must not need it.
     */
    public function test_the_notice_survives_the_shift()
    {
        $shift = $this->staffedShift(now()->addDays(3)->toDateString());

        $this->actingAs($this->runner('organizer', $this->area))->delete("/me/shifts/{$shift->id}")->assertRedirect();

        $sent = Notification::sent($this->assigned, ShiftCancelled::class)->sole();
        $restored = unserialize(serialize($sent));
        $this->assertSame('Turno annullato', $restored->toWebPush($this->assigned)->toArray()['title']);
    }

    /**
     * The entry check of CancelShifts (D23), past the routes': a manager of
     * another area, or of another association, deletes nothing.
     */
    public function test_only_who_runs_the_area_may_cancel()
    {
        $shift = $this->staffedShift(now()->addDays(3)->toDateString());
        $otherArea = Area::factory()->for($this->area->event)->create();
        $elsewhere = $this->runner('manager', $otherArea);
        $stranger = Person::factory()->organizer()->create();
        $cancel = app(CancelShifts::class);

        foreach (['a manager of another area' => $elsewhere, 'an organizer of another association' => $stranger] as $who => $actor) {
            try {
                $cancel($actor, [$shift]);
                $this->fail("{$who} cancelled the shift");
            } catch (AuthorizationException) {
                $this->assertModelExists($shift);
            }
        }

        Notification::assertNothingSent();
    }

    /**
     * D36: the route reads the shift from the database. On PostgreSQL its
     * 18:00 came back as 18:00 UTC, 20:00 in Rome, so at 19:00 a shift under
     * way still looked future and its people were told it was cancelled.
     *
     * @see docs/review/03-roadmap.md step 1.8
     */
    #[DataProvider('aroundSix')]
    public function test_a_shift_under_way_goes_quietly(string $now, int $told)
    {
        $shift = $this->staffedShift('2027-06-12');

        $this->travelTo("2027-06-12 {$now}");
        $this->actingAs($this->runner('organizer', $this->area))->delete("/me/shifts/{$shift->id}")->assertRedirect();

        $this->assertModelMissing($shift);
        Notification::assertSentToTimes($this->assigned, ShiftCancelled::class, $told);
    }

    public static function aroundSix(): array
    {
        return ['at 17:59' => ['17:59', 1], 'at 19:00' => ['19:00', 0]];
    }

    /**
     * Green today and after step 1.7: a day already gone is history.
     */
    #[DataProvider('runners')]
    public function test_deleting_a_past_day_never_notifies(string $who)
    {
        $day = now()->subDays(3)->toDateString();
        $shift = $this->staffedShift($day);

        $this->actingAs($this->runner($who, $this->area))->delete("/areas/{$this->area->id}/shifts/day/{$day}")->assertRedirect();

        $this->assertModelMissing($shift);
        Notification::assertNothingSent();
    }
}
