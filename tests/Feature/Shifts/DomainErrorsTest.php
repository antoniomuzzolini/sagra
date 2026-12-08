<?php

namespace Tests\Feature\Shifts;

use App\Exceptions\DomainRuleException;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Phase;
use App\Models\Shift;
use App\Models\Tenant;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Domain rules (DomainRuleException in the models and in ShiftSchedule)
 * reach the person as an error on the form, in Italian: a redirect back,
 * never a 500 (D35). Until step 1.2 they were a 500: the three tests below
 * froze that, and step 1.2 inverted them.
 *
 * @see docs/review/03-roadmap.md step 0.5
 * @see docs/review/03-roadmap.md step 1.2
 */
class DomainErrorsTest extends TestCase
{
    use RefreshDatabase;

    /** The day Italy moves the clocks forward in 2027: 02:00 → 03:00. */
    private const DST_DAY = '2027-03-28';

    /** The Sunday before, a plain day. */
    private const PLAIN_DAY = '2027-03-21';

    private const DST_MESSAGE = "Il turno 02:30–03:00 non si può copiare al 28/03/2027: quel giorno le 02:30 non esistono, perché scatta l'ora legale.";

    private Person $organizer;

    private Event $event;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->create(['tenant_id' => $tenant->id]);
        $this->event = Event::factory()->create(['tenant_id' => $tenant->id]);
        $this->area = Area::factory()->for($this->event)->create(['tenant_id' => $tenant->id]);
    }

    /**
     * "2027-7-11" sorts after "2027-07-12" as text: the overlap check
     * compared strings, let it pass, and the Phase model refused it with a
     * 500. Compared as dates, the form says why. Was
     * test_bug_adr002_domain_exception_is_a_500.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_overlapping_phases_without_leading_zeros_are_refused_by_the_form()
    {
        $this->actingAs($this->organizer)->from("/events/{$this->event->id}/edit")->put("/events/{$this->event->id}", [
            'name' => 'Sagra',
            'phases' => [
                ['type' => 'service', 'starts_on' => '2027-07-10', 'ends_on' => '2027-07-12'],
                ['type' => 'preparation', 'starts_on' => '2027-7-11', 'ends_on' => '2027-7-11'],
            ],
        ])->assertRedirect("/events/{$this->event->id}/edit")->assertSessionHasErrors(['phases' => 'Le fasi non possono sovrapporsi.']);

        $this->assertSame(0, $this->event->phases()->count());
    }

    /**
     * Sorted as text, "2027-07-10" comes before "2027-7-1", and July 1-2
     * would seem to overlap July 10-20.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_phases_without_leading_zeros_that_do_not_overlap_are_accepted()
    {
        $this->actingAs($this->organizer)->put("/events/{$this->event->id}", [
            'name' => 'Sagra',
            'phases' => [
                ['type' => 'service', 'starts_on' => '2027-07-10', 'ends_on' => '2027-07-20'],
                ['type' => 'preparation', 'starts_on' => '2027-7-1', 'ends_on' => '2027-7-2'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->event->phases()->count());
    }

    /**
     * A shift from 02:30 to 03:00, copied onto the day the clocks move
     * forward: 02:30 does not exist. It was a 500; now the form says so and
     * nothing is copied. Was
     * test_bug_adr002_replicating_a_day_onto_the_dst_day_is_a_500.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_replicating_a_day_onto_the_dst_day_is_refused()
    {
        $this->nightShift();

        $this->replicateDay()->assertRedirect('/manage/shifts')->assertSessionHasErrors(['domain' => self::DST_MESSAGE]);

        $this->assertSame(1, Shift::count());
    }

    /**
     * Only the end falls in the missing hour: the model would accept
     * 01:30-03:30, a shift an hour longer on the clock.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_a_shift_ending_in_the_missing_hour_is_refused_too()
    {
        Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->area->tenant_id,
            'starts_at' => self::PLAIN_DAY.' 01:30',
            'ends_at' => self::PLAIN_DAY.' 02:30',
        ]);

        $this->replicateDay()->assertSessionHasErrors([
            'domain' => "Il turno 01:30–02:30 non si può copiare al 28/03/2027: quel giorno le 02:30 non esistono, perché scatta l'ora legale.",
        ]);

        $this->assertSame(1, Shift::count());
    }

    /**
     * The whole day or nothing: the evening shift isn't copied either.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_a_day_that_cannot_be_copied_whole_is_not_copied_at_all()
    {
        Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->area->tenant_id,
            'starts_at' => self::PLAIN_DAY.' 18:00',
            'ends_at' => self::PLAIN_DAY.' 22:00',
        ]);
        $this->nightShift();

        $this->replicateDay()->assertSessionHasErrors('domain');

        $this->assertSame(0, Shift::query()->whereDate('starts_at', self::DST_DAY)->count());
        $this->assertSame(2, Shift::count());
    }

    /**
     * Control: on a plain day the same shifts are copied, clock times kept.
     */
    public function test_replicating_a_day_keeps_the_clock_times()
    {
        $this->nightShift();

        $this->replicateDay('2027-03-14')->assertSessionHasNoErrors();

        $copy = Shift::query()->whereDate('starts_at', '2027-03-14')->sole();
        $this->assertSame(['02:30', '03:00'], [$copy->starts_at->format('H:i'), $copy->ends_at->format('H:i')]);
    }

    /**
     * The same shift, in an edition copied to start on the DST day. It was
     * a 500; now the form says so, and the copy's transaction leaves no
     * event behind. Was
     * test_bug_adr002_replicating_an_edition_onto_the_dst_day_is_a_500.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_replicating_an_edition_onto_the_dst_day_is_refused()
    {
        Phase::factory()->create(['event_id' => $this->event->id, 'starts_on' => self::PLAIN_DAY, 'ends_on' => self::PLAIN_DAY]);
        $this->nightShift();

        $this->actingAs($this->organizer)->from("/events/{$this->event->id}")->post("/events/{$this->event->id}/replicate", [
            'name' => 'Sagra di primavera',
            'starts_on' => self::DST_DAY,
        ])->assertRedirect("/events/{$this->event->id}")->assertSessionHasErrors(['domain' => self::DST_MESSAGE]);

        $this->assertSame(1, Event::count());
        $this->assertSame(1, Phase::count());
        $this->assertSame(1, Shift::count());
    }

    /**
     * An edition copied across the change of time: its evening shift keeps
     * 18:00-22:00, though the clocks went forward in between. Only a time
     * that doesn't exist on the new day stops the copy (above).
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_replicating_an_edition_across_the_dst_change_keeps_the_clock_times()
    {
        Phase::factory()->create(['event_id' => $this->event->id, 'starts_on' => self::PLAIN_DAY, 'ends_on' => self::PLAIN_DAY]);
        Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->area->tenant_id,
            'starts_at' => self::PLAIN_DAY.' 18:00',
            'ends_at' => self::PLAIN_DAY.' 22:00',
        ]);

        $this->actingAs($this->organizer)->post("/events/{$this->event->id}/replicate", [
            'name' => 'Sagra di primavera',
            'starts_on' => self::DST_DAY,
        ])->assertSessionHasNoErrors();

        $copy = Shift::query()->whereDate('starts_at', self::DST_DAY)->sole();
        $this->assertSame(['18:00', '22:00'], [$copy->starts_at->format('H:i'), $copy->ends_at->format('H:i')]);
    }

    /**
     * Any rule of the models goes the same way: here one thrown by a route
     * of the test.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_a_domain_rule_is_an_error_on_the_form_and_is_not_reported()
    {
        Exceptions::fake();
        Route::middleware('web')->post('/_test/domain-rule', fn () => throw new DomainRuleException('Regola violata.'));

        $this->from('/manage/shifts')->post('/_test/domain-rule')
            ->assertRedirect('/manage/shifts')
            ->assertSessionHasErrors(['domain' => 'Regola violata.']);

        Exceptions::assertNothingReported();
    }

    /**
     * A DomainException from a library is a bug, not the person's mistake:
     * it stays a 500, and it is reported.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_a_plain_domain_exception_stays_a_500()
    {
        Exceptions::fake();
        Route::middleware('web')->post('/_test/domain-exception', fn () => throw new DomainException('Internal.'));

        $this->post('/_test/domain-exception')->assertStatus(500);

        Exceptions::assertReported(DomainException::class);
    }

    private function replicateDay(string $target = self::DST_DAY): TestResponse
    {
        return $this->actingAs($this->organizer)->from('/manage/shifts')->post("/areas/{$this->area->id}/shifts/replicate-day", [
            'source_date' => self::PLAIN_DAY,
            'target_date' => $target,
        ]);
    }

    private function nightShift(): Shift
    {
        return Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->area->tenant_id,
            'starts_at' => self::PLAIN_DAY.' 02:30',
            'ends_at' => self::PLAIN_DAY.' 03:00',
        ]);
    }
}
