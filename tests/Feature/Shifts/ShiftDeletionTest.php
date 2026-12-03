<?php

namespace Tests\Feature\Shifts;

use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Manage\RunsTheArea;
use Tests\TestCase;

/**
 * Deleting shifts that people are assigned to (ADR-002). Today nobody is
 * told: step 1.7 adds ShiftCancelled for future shifts.
 *
 * @see docs/review/03-roadmap.md step 0.5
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
     * A shift on $day at 18:00 with a volunteer assigned, reachable by email.
     */
    private function staffedShift(string $day): Shift
    {
        $shift = Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->area->tenant_id,
            'starts_at' => "{$day} 18:00",
            'ends_at' => "{$day} 22:00",
        ]);
        $volunteer = Person::factory()->create(['tenant_id' => $this->area->tenant_id, 'email' => 'assegnata@example.com']);
        ShiftSignup::factory()->assigned()->create(['shift_id' => $shift->id, 'person_id' => $volunteer->id]);

        return $shift;
    }

    /**
     * @see docs/review/03-roadmap.md step 1.7
     */
    #[DataProvider('runners')]
    public function test_bug_adr002_deleting_a_day_notifies_nobody(string $who)
    {
        $day = now()->addDays(3)->toDateString();
        $shift = $this->staffedShift($day);

        $this->actingAs($this->runner($who, $this->area))->delete("/areas/{$this->area->id}/shifts/day/{$day}")->assertRedirect();

        $this->assertModelMissing($shift);
        Notification::assertNothingSent();
    }

    /**
     * On DELETE /me/shifts/{shift}, the route the interface uses.
     *
     * @see docs/review/03-roadmap.md step 1.7
     */
    #[DataProvider('runners')]
    public function test_bug_adr002_deleting_a_shift_notifies_nobody(string $who)
    {
        $shift = $this->staffedShift(now()->addDays(3)->toDateString());

        $this->actingAs($this->runner($who, $this->area))->delete("/me/shifts/{$shift->id}")->assertRedirect();

        $this->assertModelMissing($shift);
        Notification::assertNothingSent();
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
