<?php

namespace Tests\Feature\Membership;

use App\Enums\Role;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\NewShiftsAvailable;
use App\Notifications\SeatFreed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Soft membership across editions (ADR-007, D18, D28). Every edition has
 * its own areas: until step 5.3 "your areas" were compared by area id, and
 * once the organizer replicated the edition, last year's volunteer of
 * "Cucina" was a stranger to the new "Cucina". Now they are compared by
 * department, which the replica carries. The scenario of ADR-007, on the
 * real flow: the organizer makes the Cucina from the form, so it has its
 * department.
 *
 * Each test has a control in the same scenario: someone with history in
 * the new area. Since step 5.5 the manager's roster follows the department
 * too, for the last three editions.
 *
 * @see docs/review/03-roadmap.md step 0.8
 * @see docs/review/03-roadmap.md step 5.3
 * @see docs/review/03-roadmap.md step 5.5
 */
class CrossEditionMembershipTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    /** Worked in the 2026 Cucina, nothing else. */
    private Person $veteran;

    /** Ran the 2026 Cucina: the replica makes them run the 2027 one too. */
    private Person $manager;

    /** The 2027 Cucina, made by the replica. */
    private Area $kitchen;

    /** The 2027 copy of last year's shift. */
    private Shift $copiedShift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-03-01 10:00');

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id]);

        $lastYear = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2026']);
        $lastYear->phases()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'starts_on' => '2026-07-03', 'ends_on' => '2026-07-05']);
        $this->actingAs($this->organizer)
            ->post("/events/{$lastYear->id}/areas", ['name' => 'Cucina', 'family' => 'food_service'])
            ->assertSessionHasNoErrors();
        $oldKitchen = $lastYear->areas()->where('name', 'Cucina')->sole();
        $oldShift = Shift::factory()->for($oldKitchen)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => '2026-07-04 18:00',
            'ends_at' => '2026-07-04 22:00',
            'needed_people' => 2,
        ]);

        $this->veteran = Person::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Veterana', 'email' => 'veterana@example.com']);
        ShiftSignup::factory()->create(['shift_id' => $oldShift->id, 'person_id' => $this->veteran->id, 'status' => SignupStatus::Assigned]);

        $this->manager = Person::factory()->withPassword()->create(['tenant_id' => $this->tenant->id, 'name' => 'Responsabile']);
        PersonRole::factory()->for($this->manager)->create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $lastYear->id,
            'role' => Role::AreaManager,
            'area_id' => $oldKitchen->id,
        ]);

        $this->actingAs($this->organizer)
            ->post("/events/{$lastYear->id}/replicate", ['name' => 'Sagra 2027', 'starts_on' => '2027-07-02'])
            ->assertSessionHasNoErrors();

        $thisYear = Event::query()->where('name', 'Sagra 2027')->firstOrFail();
        $this->kitchen = $thisYear->areas()->where('name', 'Cucina')->firstOrFail();
        $this->copiedShift = $this->kitchen->shifts()->firstOrFail();
    }

    public function test_the_replica_keeps_the_kitchens_department()
    {
        $this->assertNotNull($this->kitchen->department_id);
        $this->assertSame(
            [$this->kitchen->department_id],
            Area::query()->where('name', 'Cucina')->distinct()->pluck('department_id')->all(),
        );
    }

    /**
     * Was test_bug_adr007_veteran_misses_new_shifts_of_the_next_edition:
     * only the newcomer heard of the new Cucina's shifts.
     *
     * @see docs/review/03-roadmap.md step 5.3
     */
    public function test_the_veteran_hears_of_new_shifts_of_the_next_edition()
    {
        Notification::fake();
        $newcomer = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'nuova@example.com']);

        $this->actingAs($this->organizer)->post("/me/areas/{$this->kitchen->id}/shifts", [
            'date' => '2027-07-04',
            'start_time' => '18:00',
            'end_time' => '22:00',
            'needed_people' => 3,
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($newcomer, NewShiftsAvailable::class);
        Notification::assertSentTo($this->veteran, NewShiftsAvailable::class);
    }

    /**
     * Was test_bug_adr007_veteran_misses_seat_freed_of_the_next_edition:
     * only who had worked in the new Cucina heard of the free seat.
     *
     * @see docs/review/03-roadmap.md step 5.3
     */
    public function test_the_veteran_hears_of_a_seat_freed_in_the_next_edition()
    {
        $leaving = $this->signUp($this->copiedShift, SignupStatus::Assigned);
        $colleague = $this->withHistoryInTheNewKitchen();
        Notification::fake();

        $this->actingAs($this->organizer)
            ->put("/me/signups/{$leaving->id}", ['status' => 'available'])
            ->assertSessionHasNoErrors();

        Notification::assertSentTo($colleague, SeatFreed::class);
        Notification::assertSentTo($this->veteran, SeatFreed::class);
    }

    /**
     * Was test_bug_adr007_new_edition_area_is_not_my_area: the new Cucina
     * was the veteran's area no more.
     *
     * @see docs/review/03-roadmap.md step 5.3
     */
    public function test_the_next_editions_kitchen_is_the_veterans_area()
    {
        $colleague = $this->withHistoryInTheNewKitchen();
        $stranger = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => 'estranea@example.com']);

        $this->assertSame(true, $this->isMyArea($this->veteran));
        $this->assertSame(true, $this->isMyArea($colleague));
        $this->assertSame(false, $this->isMyArea($stranger));
    }

    /**
     * Was test_bug_adr007_roster_forgets_last_years_volunteers: the manager,
     * carried over by the replica, opened their roster for the new edition
     * and last year's kitchen volunteers weren't there. D28 wants the
     * department's veterans of the last three editions, contacts masked.
     *
     * @see docs/review/03-roadmap.md step 5.5
     */
    public function test_the_roster_keeps_last_years_volunteers()
    {
        $colleague = $this->withHistoryInTheNewKitchen();

        $this->actingAs($this->manager)->get('/manage/people')->assertOk()->assertInertia(function (Assert $page) use ($colleague) {
            $rows = collect($page->toArray()['props']['people'])->keyBy('id');

            $this->assertTrue($rows->has($colleague->id) && $rows->has($this->veteran->id));
            $this->assertFalse($rows[$colleague->id]['veteran']);
            $this->assertTrue($rows[$this->veteran->id]['veteran']);
            $this->assertSame('v•••@example.com', $rows[$this->veteran->id]['email']);
            $this->assertTrue($rows[$this->veteran->id]['contactHidden']);
        });
    }

    /**
     * `isMyArea` of the copied shift on the person's /me.
     */
    private function isMyArea(Person $person): ?bool
    {
        $shifts = $this->actingAs($person->fresh())->get('/me')->assertOk()->viewData('page')['props']['shifts'];
        $row = collect($shifts)->firstWhere('id', $this->copiedShift->id);
        $this->assertNotNull($row, 'The copied shift is on /me.');

        return $row['isMyArea'];
    }

    /**
     * Someone assigned to another shift of the new Cucina.
     */
    private function withHistoryInTheNewKitchen(): Person
    {
        $other = Shift::factory()->for($this->kitchen)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => '2027-07-05 18:00',
            'ends_at' => '2027-07-05 22:00',
        ]);

        return $this->signUp($other, SignupStatus::Assigned)->person;
    }

    private function signUp(Shift $shift, SignupStatus $status): ShiftSignup
    {
        $person = Person::factory()->create(['tenant_id' => $this->tenant->id, 'email' => fake()->unique()->safeEmail()]);

        return ShiftSignup::factory()->create(['shift_id' => $shift->id, 'person_id' => $person->id, 'status' => $status]);
    }
}
