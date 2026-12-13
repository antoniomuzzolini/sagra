<?php

namespace Tests\Feature\Manage;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManageSignupsTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheArea;

    private ShiftSignup $signup;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::factory()->create();
        $event = Event::factory()->create(['tenant_id' => $tenant->id]);
        $area = Area::factory()->for($event)->create(['tenant_id' => $tenant->id]);
        $shift = Shift::factory()->for($area)->create(['tenant_id' => $tenant->id]);
        $person = Person::factory()->create(['tenant_id' => $tenant->id]);
        $this->signup = ShiftSignup::factory()->for($shift)->for($person)->create();
    }

    /**
     * Formerly also test_an_organizer_can_confirm_an_availability,
     * on the organizer's route that step 9.3 removed.
     */
    #[DataProvider('runners')]
    public function test_whoever_runs_the_area_can_confirm_an_availability_on_me(string $who)
    {
        $runner = $this->runner($who, $this->signup->shift->area);

        $this->actingAs($runner)
            ->put("/me/signups/{$this->signup->id}", ['status' => 'assigned'])
            ->assertRedirect();

        $this->signup->refresh();
        $this->assertSame(SignupStatus::Assigned, $this->signup->status);
        $this->assertNotNull($this->signup->assigned_at);
        $this->assertSame($runner->id, $this->signup->assigned_by);
    }

    /**
     * Formerly also test_an_organizer_can_decline_an_availability,
     * on the organizer's route that step 9.3 removed.
     */
    #[DataProvider('runners')]
    public function test_whoever_runs_the_area_can_decline_an_availability_on_me(string $who)
    {
        $this->actingAs($this->runner($who, $this->signup->shift->area))
            ->put("/me/signups/{$this->signup->id}", ['status' => 'declined']);

        $this->assertSame(SignupStatus::Declined, $this->signup->fresh()->status);
    }

    /**
     * Formerly also test_unassigning_clears_the_assignment_metadata,
     * on the organizer's route that step 9.3 removed.
     */
    #[DataProvider('runners')]
    public function test_unassigning_on_me_clears_the_assignment_metadata(string $who)
    {
        $runner = $this->runner($who, $this->signup->shift->area);
        $this->signup->update([
            'status' => SignupStatus::Assigned,
            'assigned_at' => now(),
            'assigned_by' => $runner->id,
            'substitution_requested_at' => now(),
        ]);

        $this->actingAs($runner)->put("/me/signups/{$this->signup->id}", ['status' => 'available']);

        $this->signup->refresh();
        $this->assertSame(SignupStatus::Available, $this->signup->status);
        $this->assertNull($this->signup->assigned_at);
        $this->assertNull($this->signup->assigned_by);
        $this->assertNull($this->signup->substitution_requested_at);
    }

    /**
     * Formerly also test_an_organizer_can_remove_a_signup,
     * on the organizer's route that step 9.3 removed.
     */
    #[DataProvider('runners')]
    public function test_whoever_runs_the_area_can_remove_a_signup_on_me(string $who)
    {
        $this->actingAs($this->runner($who, $this->signup->shift->area))
            ->delete("/me/signups/{$this->signup->id}");

        $this->assertDatabaseMissing('shift_signups', ['id' => $this->signup->id]);
    }

    /**
     * Formerly also test_cross_tenant_signups_are_invisible,
     * on the organizer's route that step 9.3 removed.
     */
    #[DataProvider('runners')]
    public function test_cross_tenant_signups_are_invisible_on_me(string $who)
    {
        $foreign = $this->runner($who, Area::factory()->create());

        $this->actingAs($foreign)
            ->put("/me/signups/{$this->signup->id}", ['status' => 'assigned'])
            ->assertNotFound();
        $this->actingAs($foreign)->delete("/me/signups/{$this->signup->id}")->assertNotFound();
        $this->assertSame(SignupStatus::Available, $this->signup->fresh()->status);
    }
}
