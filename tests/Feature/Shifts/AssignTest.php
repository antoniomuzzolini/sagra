<?php

namespace Tests\Feature\Shifts;

use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Tenant;
use App\Notifications\AssignmentConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Manage\RunsTheArea;
use Tests\TestCase;

/**
 * "Ti metto io": whoever runs the area puts a person straight onto a shift,
 * on POST /me/shifts/{shift}/assign (ADR-002).
 *
 * @see docs/review/03-roadmap.md step 0.5
 */
class AssignTest extends TestCase
{
    use RefreshDatabase;
    use RunsTheArea;

    private Area $area;

    private Shift $shift;

    private Person $volunteer;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $tenant = Tenant::factory()->create();
        Person::factory()->organizer()->create(['tenant_id' => $tenant->id]);
        $this->area = Area::factory()->for(Event::factory()->for($tenant))->create(['tenant_id' => $tenant->id]);
        $this->shift = Shift::factory()->for($this->area)->create([
            'tenant_id' => $tenant->id,
            'starts_at' => now()->addDays(3)->setTime(18, 0),
            'ends_at' => now()->addDays(3)->setTime(22, 0),
        ]);
        $this->volunteer = Person::factory()->create(['tenant_id' => $tenant->id, 'email' => 'volontaria@example.com']);
    }

    #[DataProvider('runners')]
    public function test_the_person_is_notified_once_however_many_times_they_are_assigned(string $who)
    {
        $runner = $this->runner($who, $this->area);

        $this->actingAs($runner)->post("/me/shifts/{$this->shift->id}/assign", ['person_id' => $this->volunteer->id])->assertSessionHasNoErrors();
        $this->actingAs($runner)->post("/me/shifts/{$this->shift->id}/assign", ['person_id' => $this->volunteer->id])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->shift->signups()->where('person_id', $this->volunteer->id)->where('status', SignupStatus::Assigned)->count());
        Notification::assertSentToTimes($this->volunteer, AssignmentConfirmed::class, 1);
    }

    #[DataProvider('runners')]
    public function test_assigning_yourself_notifies_nobody(string $who)
    {
        $runner = $this->runner($who, $this->area);

        $this->actingAs($runner)->post("/me/shifts/{$this->shift->id}/assign", ['person_id' => $runner->id])->assertSessionHasNoErrors();

        $this->assertTrue($this->shift->signups()->where('person_id', $runner->id)->where('status', SignupStatus::Assigned)->exists());
        Notification::assertNothingSent();
    }

    #[DataProvider('runners')]
    public function test_assigning_clears_a_pending_substitution_request(string $who)
    {
        $signup = ShiftSignup::factory()->assigned()->create([
            'shift_id' => $this->shift->id,
            'person_id' => $this->volunteer->id,
            'substitution_requested_at' => now()->subHour(),
        ]);

        $this->actingAs($this->runner($who, $this->area))->post("/me/shifts/{$this->shift->id}/assign", ['person_id' => $this->volunteer->id])->assertSessionHasNoErrors();

        $this->assertNull($signup->fresh()->substitution_requested_at);
        Notification::assertNothingSent();
    }

    #[DataProvider('runners')]
    public function test_a_deleted_person_cannot_be_assigned(string $who)
    {
        $this->volunteer->delete();

        $this->actingAs($this->runner($who, $this->area))
            ->post("/me/shifts/{$this->shift->id}/assign", ['person_id' => $this->volunteer->id])
            ->assertNotFound();

        $this->assertSame(0, $this->shift->signups()->count());
    }
}
