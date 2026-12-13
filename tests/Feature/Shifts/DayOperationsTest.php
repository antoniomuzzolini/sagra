<?php

namespace Tests\Feature\Shifts;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Phase;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\SubArea;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The whole-day operations of Gestione turni (D20): copying a day of an
 * area onto another, and deleting it. Open to whoever runs the area: the
 * organizer and the area's responsabile. Step 9.3 moves them to the
 * controller that stays, with the same URLs.
 *
 * @see docs/review/03-roadmap.md steps 9 (prima del cambio) and 9.4
 */
class DayOperationsTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-07-04';

    private const NEXT_WEEK = '2026-07-11';

    /** @var array<string, Person> */
    private array $people;

    private Area $cucina;

    private Area $bar;

    private Area $past;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        // The days below stay to come, whatever day the suite runs.
        $this->travelTo('2026-06-15 10:00');

        $tenant = Tenant::factory()->create();
        $event = Event::factory()->for($tenant)->create();
        $pastEvent = Event::factory()->for($tenant)->create(['name' => 'Sagra passata']);
        // It ended in May, more than 30 days ago (D27). Its shift keeps the
        // day of the others, so the day operations ask for the same day.
        Phase::factory()->create(['event_id' => $pastEvent->id, 'starts_on' => '2026-04-30', 'ends_on' => '2026-05-02']);
        $this->cucina = Area::factory()->for($event)->create(['tenant_id' => $tenant->id, 'name' => 'Cucina']);
        $this->bar = Area::factory()->for($event)->create(['tenant_id' => $tenant->id, 'name' => 'Bar']);
        $this->past = Area::factory()->for($pastEvent)->create(['tenant_id' => $tenant->id, 'name' => 'Cucina passata']);

        $person = fn (array $attributes = []) => Person::factory()->create(['tenant_id' => $tenant->id, ...$attributes]);
        $this->people = [
            'organizer' => $person(['is_organizer' => true]),
            'cucina' => $person(),
            'bar' => $person(),
            'ex' => $person(),
            'volunteer' => $person(),
            'stranger' => Person::factory()->organizer()->create(),
        ];
        PersonRole::factory()->create(['person_id' => $this->people['cucina']->id, 'area_id' => $this->cucina->id]);
        PersonRole::factory()->create(['person_id' => $this->people['bar']->id, 'area_id' => $this->bar->id]);
        PersonRole::factory()->create(['person_id' => $this->people['ex']->id, 'area_id' => $this->past->id]);

        // The Cucina's day: two shifts, one of them staffed, at a station.
        $station = SubArea::factory()->create(['area_id' => $this->cucina->id, 'name' => 'Griglia']);
        $staffed = $this->shift($this->cucina, self::DAY, '18:00', '22:00', ['sub_area_id' => $station->id, 'needed_people' => 4, 'notes' => 'Grembiule']);
        ShiftSignup::factory()->assigned()->create(['shift_id' => $staffed->id, 'person_id' => $this->people['volunteer']->id]);
        $this->shift($this->cucina, self::DAY, '11:00', '15:00', ['needed_people' => 2]);
        // What the day operations must leave alone: the Cucina the day
        // after, and the Bar the same day.
        $this->shift($this->cucina, '2026-07-05', '18:00', '22:00');
        $this->shift($this->bar, self::DAY, '18:00', '22:00');
        $this->shift($this->past, self::DAY, '18:00', '22:00');
    }

    private function shift(Area $area, string $day, string $from, string $to, array $attributes = []): Shift
    {
        return Shift::factory()->for($area)->create([
            'tenant_id' => $area->tenant_id,
            'starts_at' => "{$day} {$from}",
            'ends_at' => "{$day} {$to}",
            'needed_people' => 3,
            'notes' => null,
            ...$attributes,
        ]);
    }

    private function replicate(string $who, Area $area): TestResponse
    {
        return $this->actingAs($this->people[$who])->post("/areas/{$area->id}/shifts/replicate-day", [
            'source_date' => self::DAY,
            'target_date' => self::NEXT_WEEK,
        ]);
    }

    private function deleteDay(string $who, Area $area, string $day = self::DAY): TestResponse
    {
        return $this->actingAs($this->people[$who])->delete("/areas/{$area->id}/shifts/day/{$day}");
    }

    /**
     * Every shift, as area, start, end, station, headcount, notes and
     * signups: what an operation changed.
     *
     * @return list<string>
     */
    private function shifts(): array
    {
        return Shift::query()->with('area', 'subArea')->withCount('signups')->orderBy('starts_at')->orderBy('area_id')->get()
            ->map(fn (Shift $s) => implode(' ', [
                $s->area->name, $s->starts_at->format('Y-m-d H:i'), $s->ends_at->format('H:i'),
                $s->subArea?->name ?? '-', $s->needed_people, $s->notes ?? '-', "{$s->signups_count} iscritti",
            ]))->all();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function runners(): array
    {
        return ['the organizer' => ['organizer'], 'the area\'s responsabile' => ['cucina']];
    }

    #[DataProvider('runners')]
    public function test_copying_a_day_brings_times_station_headcount_and_notes_but_no_signups(string $who)
    {
        $before = $this->shifts();

        $this->replicate($who, $this->cucina)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing([...$before,
            'Cucina 2026-07-11 11:00 15:00 - 2 - 0 iscritti',
            'Cucina 2026-07-11 18:00 22:00 Griglia 4 Grembiule 0 iscritti',
        ], $this->shifts());
    }

    #[DataProvider('runners')]
    public function test_deleting_a_day_removes_that_day_of_that_area_only(string $who)
    {
        $this->deleteDay($who, $this->cucina)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing([
            'Cucina 2026-07-05 18:00 22:00 - 3 - 0 iscritti',
            'Bar 2026-07-04 18:00 22:00 - 3 - 0 iscritti',
            'Cucina passata 2026-07-04 18:00 22:00 - 3 - 0 iscritti',
        ], $this->shifts());
        $this->assertSame(0, ShiftSignup::query()->where('status', SignupStatus::Assigned)->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outsiders(): array
    {
        return [
            'the responsabile of another area' => ['bar'],
            'a volunteer' => ['volunteer'],
            'the organizer of another association' => ['stranger'],
        ];
    }

    #[DataProvider('outsiders')]
    public function test_anyone_else_finds_no_area_and_changes_nothing(string $who)
    {
        $before = $this->shifts();

        $this->replicate($who, $this->cucina)->assertNotFound();
        $this->deleteDay($who, $this->cucina)->assertNotFound();

        $this->assertSame($before, $this->shifts());
    }

    /**
     * A day with no shifts is still the area's: whoever doesn't run it
     * learns nothing, not even that the day is empty. Asked by the
     * mutations of step 9.3: CancelShifts checks each shift, and an empty
     * day has none.
     */
    #[DataProvider('outsiders')]
    public function test_an_empty_day_of_an_area_you_dont_run_is_not_found_either(string $who)
    {
        $before = $this->shifts();

        $this->deleteDay($who, $this->cucina, self::NEXT_WEEK)->assertNotFound();

        $this->assertSame($before, $this->shifts());
    }

    public function test_a_day_that_is_not_a_date_is_not_found()
    {
        $before = $this->shifts();

        $this->deleteDay('organizer', $this->cucina, '4-7-2026')->assertNotFound();

        $this->assertSame($before, $this->shifts());
    }

    public function test_copying_onto_the_same_day_is_refused()
    {
        $this->actingAs($this->people['organizer'])->post("/areas/{$this->cucina->id}/shifts/replicate-day", [
            'source_date' => self::DAY,
            'target_date' => self::DAY,
        ])->assertSessionHasErrors(['target_date' => 'Scegli un giorno diverso da quello di partenza.']);
    }

    /**
     * D27: the role of a past edition gives no more operations. Was
     * test_bug_adr005_past_role_copies_a_day_of_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_copies_no_day_of_its_past_edition()
    {
        $this->replicate('ex', $this->past)->assertForbidden();

        $this->assertSame(0, $this->past->shifts()->whereDate('starts_at', self::NEXT_WEEK)->count());
    }

    /**
     * D27: the role of a past edition gives no more operations. Was
     * test_bug_adr005_past_role_deletes_a_day_of_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_deletes_no_day_of_its_past_edition()
    {
        $before = $this->past->shifts()->count();

        $this->deleteDay('ex', $this->past)->assertForbidden();

        $this->assertGreaterThan(0, $before);
        $this->assertSame($before, $this->past->shifts()->count());
    }
}
