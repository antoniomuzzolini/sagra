<?php

namespace Tests\Feature\Membership;

use App\Actions\AssignDepartment;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\NewShiftsAvailable;
use App\Notifications\SeatFreed;
use App\Support\NewShiftsNotifier;
use App\Support\SeatFreedNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Soft membership by department (D18, D28): your history in an area counts
 * in every edition of its department, for "your areas" on /me, "nuovi
 * turni" and "si è liberato un posto" alike. The department decides, not
 * the name: of two "Bar" in one edition, only the one you worked in is
 * yours. An area without a department counts for itself alone.
 *
 * @see docs/review/03-roadmap.md step 5.3
 */
class DepartmentMembershipTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $lastYear;

    private Event $thisYear;

    /** Worked in the 2026 Cucina. */
    private Person $cook;

    /** Worked in the first 2026 Bar. */
    private Person $barista;

    /** @var array<string, Area> The 2027 areas. */
    private array $areas;

    private Area $oldKitchen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-01 10:00');
        Notification::fake();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->lastYear = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2026']);
        $this->lastYear->phases()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'starts_on' => '2026-07-03', 'ends_on' => '2026-07-05']);
        $this->thisYear = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2027']);
        $this->thisYear->phases()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'starts_on' => '2027-07-02', 'ends_on' => '2027-07-04']);

        // Two "Bar" each year: the first takes the first one's department.
        $old = [
            'kitchen' => $this->area($this->lastYear, 'Cucina'),
            'bar' => $this->area($this->lastYear, 'Bar'),
            'other bar' => $this->area($this->lastYear, 'Bar'),
        ];
        $this->areas = [
            'kitchen' => $this->area($this->thisYear, 'Cucina'),
            'bar' => $this->area($this->thisYear, 'Bar'),
            'other bar' => $this->area($this->thisYear, 'Bar'),
        ];

        $this->cook = $this->workedIn($old['kitchen']);
        $this->barista = $this->workedIn($old['bar']);
        $this->oldKitchen = $old['kitchen'];
    }

    public function test_your_areas_are_your_departments_in_every_edition()
    {
        $this->assertSame(['kitchen' => true, 'bar' => false, 'other bar' => false], $this->myAreas($this->cook));
        $this->assertSame(['kitchen' => false, 'bar' => true, 'other bar' => false], $this->myAreas($this->barista));
    }

    /**
     * The areas you run count like the ones you worked in. A manager's /me
     * shows the edition they run something in: who ran last year's Cucina
     * and runs this year's Bar sees this year's Cucina among theirs.
     */
    public function test_the_departments_you_ran_are_yours_too()
    {
        $manager = Person::factory()->withPassword()->for($this->tenant)->create();
        foreach ([$this->oldKitchen, $this->areas['bar']] as $area) {
            PersonRole::factory()->for($manager)->create([
                'tenant_id' => $this->tenant->id,
                'event_id' => $area->event_id,
                'role' => Role::AreaManager,
                'area_id' => $area->id,
            ]);
        }

        $this->assertSame(['kitchen' => true, 'bar' => true, 'other bar' => false], $this->myAreas($manager));
    }

    public function test_new_shifts_reach_the_department_and_not_the_namesake()
    {
        NewShiftsNotifier::maybeNotify($this->areas['other bar'], $this->organizer);
        NewShiftsNotifier::maybeNotify($this->areas['kitchen'], $this->organizer);

        Notification::assertSentTo($this->cook, NewShiftsAvailable::class, fn ($notification) => $notification->area->is($this->areas['kitchen']));
        Notification::assertNotSentTo($this->barista, NewShiftsAvailable::class);
    }

    public function test_a_seat_freed_reaches_the_department_and_not_the_namesake()
    {
        SeatFreedNotifier::maybeNotify($this->shiftMissingOne($this->areas['other bar']), $this->organizer);
        $bar = $this->shiftMissingOne($this->areas['bar']);
        SeatFreedNotifier::maybeNotify($bar, $this->organizer);

        Notification::assertSentTo($this->barista, SeatFreed::class, fn ($notification) => $notification->shift->is($bar));
        Notification::assertNotSentTo($this->cook, SeatFreed::class);
    }

    /**
     * An area made before the backfill counts for itself, as before step
     * 5.3; a missing department never joins two areas.
     */
    public function test_an_area_without_a_department_counts_for_itself()
    {
        $legacy = Area::factory()->for($this->lastYear)->create(['tenant_id' => $this->tenant->id, 'name' => 'Parcheggio']);
        $otherLegacy = Area::factory()->for($this->thisYear)->create(['tenant_id' => $this->tenant->id, 'name' => 'Parcheggio']);
        $attendant = $this->workedIn($legacy);

        NewShiftsNotifier::maybeNotify($otherLegacy, $this->organizer);
        SeatFreedNotifier::maybeNotify($this->shiftMissingOne($otherLegacy), $this->organizer);
        Notification::assertNotSentTo($attendant, NewShiftsAvailable::class);
        Notification::assertNotSentTo($attendant, SeatFreed::class);

        NewShiftsNotifier::maybeNotify($legacy, $this->organizer);
        SeatFreedNotifier::maybeNotify($this->shiftMissingOne($legacy), $this->organizer);
        Notification::assertSentTo($attendant, NewShiftsAvailable::class);
        Notification::assertSentTo($attendant, SeatFreed::class);

        $this->assertFalse($this->myAreas($attendant, $otherLegacy)['extra']);
    }

    private function area(Event $edition, string $name): Area
    {
        $area = Area::factory()->for($edition)->create(['tenant_id' => $this->tenant->id, 'name' => $name]);
        (new AssignDepartment)($area);

        return $area->fresh();
    }

    /**
     * A person, reachable by email, assigned to a past shift of $area.
     */
    private function workedIn(Area $area): Person
    {
        $person = Person::factory()->for($this->tenant)->create(['email' => fake()->unique()->safeEmail()]);
        $shift = Shift::factory()->for($area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => '2026-07-04 18:00',
            'ends_at' => '2026-07-04 22:00',
        ]);
        ShiftSignup::factory()->assigned()->for($shift)->for($person)->create();

        return $person;
    }

    /**
     * A future shift of $area for two, with one assigned: one seat is free.
     */
    private function shiftMissingOne(Area $area): Shift
    {
        $shift = Shift::factory()->for($area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => '2027-07-04 18:00',
            'ends_at' => '2027-07-04 22:00',
            'needed_people' => 2,
        ]);
        ShiftSignup::factory()->assigned()->for($shift)->for(Person::factory()->for($this->tenant))->create();

        return $shift;
    }

    /**
     * isMyArea on the person's /me, for a future shift of each 2027 area,
     * and of $extra as 'extra'.
     *
     * @return array<string, bool>
     */
    private function myAreas(Person $person, ?Area $extra = null): array
    {
        $areas = $this->areas + ($extra ? ['extra' => $extra] : []);
        $shiftIds = array_map(fn (Area $area) => $this->shiftMissingOne($area)->id, $areas);
        $shifts = collect($this->actingAs($person)->get('/me')->assertOk()->viewData('page')['props']['shifts'])
            ->keyBy('id');

        return array_map(fn (int $id) => $shifts[$id]['isMyArea'] ?? null, $shiftIds);
    }
}
