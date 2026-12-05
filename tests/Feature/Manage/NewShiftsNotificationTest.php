<?php

namespace Tests\Feature\Manage;

use App\Enums\Module;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\NewShiftsAvailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every test runs on the three ways to open a shift: the organizer route,
 * which step 9.3 removes (that row goes with it), and the /me route, as the
 * organizer and as the area manager (roadmap step 0.5).
 */
class NewShiftsNotificationTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheArea;

    private Tenant $tenant;

    private Person $organizer;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $event = Event::factory()->for($this->tenant)->create();
        $this->area = Area::factory()->for($event)->create(['tenant_id' => $this->tenant->id]);
    }

    private function areaVolunteer(): Person
    {
        // A volunteer with history in the area, reachable by email.
        $volunteer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'storica@example.com']);
        $pastShift = Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => now()->subDays(2)->setTime(18, 0),
        ]);
        ShiftSignup::factory()->for($pastShift)->for($volunteer)->create([
            'tenant_id' => $this->tenant->id,
            'status' => SignupStatus::Assigned,
        ]);

        return $volunteer;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function entries(): array
    {
        return [
            'organizer route' => ['organizer', 'areas/{area}/shifts'],
            '/me, organizer' => ['organizer', 'me/areas/{area}/shifts'],
            '/me, area manager' => ['manager', 'me/areas/{area}/shifts'],
        ];
    }

    /**
     * Who opens the shifts on this entry (one person per test).
     */
    private Person $actor;

    private string $route;

    private function enter(string $who, string $route): void
    {
        $this->actor = $this->runner($who, $this->area);
        $this->route = '/'.str_replace('{area}', (string) $this->area->id, $route);
    }

    private function createShift(?string $date = null): void
    {
        $this->actingAs($this->actor)->post($this->route, [
            'date' => $date ?? now()->addDays(3)->toDateString(),
            'start_time' => '18:00',
            'end_time' => '22:00',
            'needed_people' => 4,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    #[DataProvider('entries')]
    public function test_opening_shifts_notifies_the_areas_volunteers(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();
        $volunteer = $this->areaVolunteer();

        $this->createShift();

        Notification::assertSentTo($volunteer, NewShiftsAvailable::class);
    }

    #[DataProvider('entries')]
    public function test_a_newcomer_with_no_signups_is_also_notified(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();
        $newcomer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'nuovo@example.com']);

        $this->createShift();

        Notification::assertSentTo($newcomer, NewShiftsAvailable::class);
    }

    #[DataProvider('entries')]
    public function test_a_volunteer_of_another_area_only_is_not_notified(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();

        // History in a different area → not soft-member of this area, and not a newcomer.
        $otherArea = Area::factory()->for($this->area->event)->create(['tenant_id' => $this->tenant->id]);
        $stranger = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'altrove@example.com']);
        $otherShift = Shift::factory()->for($otherArea)->create(['tenant_id' => $this->tenant->id, 'starts_at' => now()->subDays(2)]);
        ShiftSignup::factory()->for($otherShift)->for($stranger)->create([
            'tenant_id' => $this->tenant->id,
            'status' => SignupStatus::Assigned,
        ]);

        $this->createShift();

        Notification::assertNotSentTo($stranger, NewShiftsAvailable::class);
    }

    #[DataProvider('entries')]
    public function test_organizers_and_the_actor_are_not_notified(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();
        $this->areaVolunteer();

        $this->createShift();

        Notification::assertNotSentTo($this->organizer, NewShiftsAvailable::class);
        Notification::assertNotSentTo($this->actor, NewShiftsAvailable::class);
    }

    #[DataProvider('entries')]
    public function test_the_throttle_collapses_a_batch_into_one_nudge(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();
        $volunteer = $this->areaVolunteer();

        $this->createShift();
        $this->createShift();

        Notification::assertSentToTimes($volunteer, NewShiftsAvailable::class, 1);
    }

    #[DataProvider('entries')]
    public function test_past_shifts_do_not_notify(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();
        $this->areaVolunteer();

        $this->createShift(now()->subDays(2)->toDateString());

        Notification::assertNothingSent();
    }

    #[DataProvider('entries')]
    public function test_the_new_shifts_broadcast_can_be_turned_off(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();
        Cache::flush();
        $this->areaVolunteer();
        $this->tenant->update(['settings' => ['notify_new_shifts' => false]]);

        $this->createShift();

        Notification::assertNothingSent();
    }

    /**
     * Was test_bug_adr006_new_shifts_ignore_the_shifts_module: an edition
     * with the shifts module off (a cash-desk-only event) still nudged the
     * area's volunteers. D24 wants the flag to silence it.
     *
     * @see docs/review/03-roadmap.md step 1.6
     */
    #[DataProvider('entries')]
    public function test_new_shifts_skip_an_edition_with_the_shifts_module_off(string $who, string $route)
    {
        $this->enter($who, $route);
        Notification::fake();
        $volunteer = $this->areaVolunteer();
        $this->area->event->update(['enabled_modules' => [Module::Orders->value]]);

        $this->createShift();

        // The shift is there; only the nudge is silent.
        $this->assertSame(1, $this->area->shifts()->where('starts_at', '>=', now())->count());
        Notification::assertNotSentTo($volunteer, NewShiftsAvailable::class);
    }
}
