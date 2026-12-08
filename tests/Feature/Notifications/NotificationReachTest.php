<?php

namespace Tests\Feature\Notifications;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Support\NotificationReach;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * How many of an event's active volunteers the automatic notifications
 * reach (ADR-009), by the channel the notifications pick: web push, else
 * mail, else none. Shown to the organizer in Panoramica.
 *
 * @see docs/review/03-roadmap.md step 3.3
 */
class NotificationReachTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Event $event;

    private Shift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->event = Event::factory()->for($this->tenant)->create();
        $this->shift = $this->shiftOf($this->event);
    }

    public function test_each_volunteer_counts_once_by_the_channel_the_notifications_pick()
    {
        $this->signUp($this->volunteer(push: true));
        $this->signUp($this->volunteer(email: 'mail@proloco.it'));
        $this->signUp($this->volunteer(push: true, email: 'both@proloco.it'));
        $this->signUp($this->volunteer());

        $this->assertSame(
            ['active' => 4, 'push' => 2, 'emailOnly' => 1, 'none' => 1, 'percent' => 75],
            NotificationReach::forEvent($this->event),
        );
    }

    /**
     * Active: at least one signup still standing (available or assigned)
     * on the event's shifts, by a person not deleted.
     */
    public function test_only_active_volunteers_of_the_event_count()
    {
        $twice = $this->volunteer(email: 'twice@proloco.it');
        $this->signUp($twice, SignupStatus::Assigned);
        $this->signUp($twice, SignupStatus::Available, $this->shiftOf($this->event));
        $this->signUp($this->volunteer(), SignupStatus::Available);

        $this->signUp($this->volunteer(push: true), SignupStatus::Declined);
        $this->signUp($this->volunteer(push: true), SignupStatus::Assigned, $this->shiftOf(Event::factory()->for($this->tenant)->create()));
        $deleted = $this->volunteer(push: true);
        $this->signUp($deleted);
        $deleted->delete();

        $this->assertSame(
            ['active' => 2, 'push' => 0, 'emailOnly' => 1, 'none' => 1, 'percent' => 50],
            NotificationReach::forEvent($this->event),
        );
    }

    public function test_the_share_is_rounded_to_a_whole_percent()
    {
        $this->signUp($this->volunteer(push: true));
        $this->signUp($this->volunteer(push: true));
        $this->signUp($this->volunteer());

        $this->assertSame(67, NotificationReach::forEvent($this->event)['percent']);
    }

    public function test_an_event_without_active_volunteers_has_no_reach()
    {
        $this->signUp($this->volunteer(push: true), SignupStatus::Declined);

        $this->assertNull(NotificationReach::forEvent($this->event));
    }

    public function test_panoramica_shows_the_reach_of_the_current_event()
    {
        $organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->signUp($this->volunteer(push: true));
        $this->signUp($this->volunteer());

        $this->actingAs($organizer)->get('/dashboard')->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('reach', ['active' => 2, 'push' => 1, 'emailOnly' => 0, 'none' => 1, 'percent' => 50]));
    }

    /**
     * Without the shifts module no shift notification goes out (step 1.6),
     * and without active volunteers there is nothing to measure.
     */
    public function test_panoramica_has_no_reach_without_the_shifts_module_or_volunteers()
    {
        $organizer = Person::factory()->organizer()->for($this->tenant)->create();

        $this->actingAs($organizer)->get('/dashboard')->assertInertia(fn ($page) => $page->where('reach', null));

        $this->signUp($this->volunteer(push: true));
        $this->event->update(['enabled_modules' => ['supplies']]);

        $this->actingAs($organizer)->get('/dashboard')->assertInertia(fn ($page) => $page->where('reach', null));
    }

    private function shiftOf(Event $event): Shift
    {
        $area = Area::factory()->for($event)->create(['tenant_id' => $event->tenant_id]);

        return Shift::factory()->for($area)->create(['tenant_id' => $event->tenant_id]);
    }

    private function volunteer(bool $push = false, ?string $email = null): Person
    {
        $person = Person::factory()->for($this->tenant)->create(['email' => $email]);
        if ($push) {
            $person->updatePushSubscription("https://push.test/{$person->id}", 'key', 'auth');
        }

        return $person;
    }

    private function signUp(Person $person, SignupStatus $status = SignupStatus::Assigned, ?Shift $shift = null): void
    {
        ShiftSignup::factory()->for($shift ?? $this->shift)->for($person)->create(['status' => $status]);
    }
}
