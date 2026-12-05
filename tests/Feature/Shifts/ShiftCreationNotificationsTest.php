<?php

namespace Tests\Feature\Shifts;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\NewShiftsAvailable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Manage\RunsTheArea;
use Tests\TestCase;

/**
 * "Nuovi turni" goes out only for shifts still to come (ADR-002): the
 * boundary is now(), on the routes that stay (/me and the whole-day
 * replica). The clock is pinned to 10:00 so "later today" and "earlier
 * today" never cross midnight.
 *
 * @see docs/review/03-roadmap.md step 0.5
 */
class ShiftCreationNotificationsTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheArea;

    private Area $area;

    private Person $volunteer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->setTime(10, 0));
        Notification::fake();

        $tenant = Tenant::factory()->create();
        Person::factory()->organizer()->create(['tenant_id' => $tenant->id]);
        $this->area = Area::factory()->for(Event::factory()->for($tenant))->create(['tenant_id' => $tenant->id]);

        // A volunteer of the area, by an old signup there.
        $this->volunteer = Person::factory()->create(['tenant_id' => $tenant->id, 'email' => 'storica@example.com']);
        $old = Shift::factory()->for($this->area)->create(['tenant_id' => $tenant->id, 'starts_at' => now()->subWeeks(2)->setTime(18, 0), 'ends_at' => now()->subWeeks(2)->setTime(22, 0)]);
        ShiftSignup::factory()->create(['shift_id' => $old->id, 'person_id' => $this->volunteer->id, 'status' => SignupStatus::Assigned]);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function newShifts(): array
    {
        $cases = [];
        foreach (self::runners() as $label => [$who]) {
            $cases["later today, {$label}"] = [$who, '18:00', true];
            $cases["earlier today, {$label}"] = [$who, '08:00', false];
        }

        return $cases;
    }

    #[DataProvider('newShifts')]
    public function test_a_shift_of_today_notifies_only_if_it_has_not_started(string $who, string $start, bool $notified)
    {
        $this->actingAs($this->runner($who, $this->area))->post("/me/areas/{$this->area->id}/shifts", [
            'date' => today()->toDateString(),
            'start_time' => $start,
            'end_time' => '23:00',
            'needed_people' => 2,
        ])->assertSessionHasNoErrors();

        Notification::assertSentToTimes($this->volunteer, NewShiftsAvailable::class, $notified ? 1 : 0);
    }

    /**
     * @return array<string, array{string, int, bool}>
     */
    public static function replicas(): array
    {
        $cases = [];
        foreach (self::runners() as $label => [$who]) {
            $cases["onto a future day, {$label}"] = [$who, 7, true];
            $cases["onto a past day, {$label}"] = [$who, -7, false];
        }

        return $cases;
    }

    #[DataProvider('replicas')]
    public function test_replicating_a_day_notifies_only_onto_the_future(string $who, int $days, bool $notified)
    {
        $source = today()->subDays(2);
        Shift::factory()->for($this->area)->create(['tenant_id' => $this->area->tenant_id, 'starts_at' => $source->copy()->setTime(18, 0), 'ends_at' => $source->copy()->setTime(22, 0)]);

        $this->actingAs($this->runner($who, $this->area))->post("/areas/{$this->area->id}/shifts/replicate-day", [
            'source_date' => $source->toDateString(),
            'target_date' => $source->copy()->addDays($days)->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->area->shifts()->whereDate('starts_at', $source->copy()->addDays($days)->toDateString())->count());
        Notification::assertSentToTimes($this->volunteer, NewShiftsAvailable::class, $notified ? 1 : 0);
    }
}
