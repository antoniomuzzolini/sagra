<?php

namespace Tests\Feature\Shifts;

use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Phase;
use App\Models\Shift;
use App\Models\Tenant;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Domain rules (DomainException in the models) that the request lets
 * through: they surface as a 500 instead of an error on the form. Each
 * failing request is the last action of its test (roadmap §4); step 1.2
 * turns them into validation errors.
 *
 * @see docs/review/03-roadmap.md step 0.5
 */
class DomainErrorsTest extends TestCase
{
    use RefreshDatabase;

    /** The day Italy moves the clocks forward in 2027: 02:00 → 03:00. */
    private const DST_DAY = '2027-03-28';

    /** The Sunday before, a plain day. */
    private const PLAIN_DAY = '2027-03-21';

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
     * The overlap check compares the dates as strings: "2027-7-11" sorts
     * after "2027-07-12", so it passes, and the Phase model refuses it.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_bug_adr002_domain_exception_is_a_500()
    {
        $response = $this->actingAs($this->organizer)->put("/events/{$this->event->id}", [
            'name' => 'Sagra',
            'phases' => [
                ['type' => 'service', 'starts_on' => '2027-07-10', 'ends_on' => '2027-07-12'],
                ['type' => 'preparation', 'starts_on' => '2027-7-11', 'ends_on' => '2027-7-11'],
            ],
        ]);

        $this->assertDomainError($response, 'Phases of the same event cannot overlap.');
    }

    /**
     * A shift from 02:30 to 03:00, copied onto the day the clocks move
     * forward: 02:30 does not exist and becomes 03:30, after the end.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_bug_adr002_replicating_a_day_onto_the_dst_day_is_a_500()
    {
        $this->nightShift();

        $response = $this->actingAs($this->organizer)->post("/areas/{$this->area->id}/shifts/replicate-day", [
            'source_date' => self::PLAIN_DAY,
            'target_date' => self::DST_DAY,
        ]);

        $this->assertDomainError($response, 'A shift cannot end before it starts.');
    }

    /**
     * The same shift, in an edition copied to start on the DST day. The
     * copy runs in a transaction: step 1.2 checks that no event is left.
     *
     * @see docs/review/03-roadmap.md step 1.2
     */
    public function test_bug_adr002_replicating_an_edition_onto_the_dst_day_is_a_500()
    {
        Phase::factory()->create(['event_id' => $this->event->id, 'starts_on' => self::PLAIN_DAY, 'ends_on' => self::PLAIN_DAY]);
        $this->nightShift();

        $response = $this->actingAs($this->organizer)->post("/events/{$this->event->id}/replicate", [
            'name' => 'Sagra di primavera',
            'starts_on' => self::DST_DAY,
        ]);

        $this->assertDomainError($response, 'A shift cannot end before it starts.');
    }

    /**
     * A 500, and the right one: the model's rule, not some other failure.
     */
    private function assertDomainError(TestResponse $response, string $message): void
    {
        $response->assertStatus(500);
        $this->assertInstanceOf(DomainException::class, $response->exception);
        $this->assertSame($message, $response->exception->getMessage());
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
