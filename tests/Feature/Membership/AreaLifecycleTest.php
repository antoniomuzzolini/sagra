<?php

namespace Tests\Feature\Membership;

use App\Enums\AreaFamily;
use App\Enums\Role;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Product;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\SubArea;
use App\Models\Supply;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Renaming and deleting an area of an edition (ADR-007). Deleting is done
 * by the database: foreign keys cascade to shifts (and their signups),
 * sub-areas and roles, and set the area to null on the modules' records.
 * Runs on both engines, since the database does the work.
 *
 * @see docs/review/03-roadmap.md step 0.8
 */
class AreaLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Person $organizer;

    private Area $kitchen;

    private Area $bar;

    /** @var array<string, Model> */
    private array $records;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->create(['tenant_id' => $tenant->id]);
        $event = Event::factory()->for($tenant)->create(['enabled_modules' => ['shifts', 'supplies', 'orders']]);

        $this->kitchen = Area::factory()->for($event)->create(['tenant_id' => $tenant->id, 'name' => 'Cucina', 'family' => AreaFamily::FoodService]);
        $this->bar = Area::factory()->for($event)->create(['tenant_id' => $tenant->id, 'name' => 'Bar']);

        $staff = $this->staff($this->kitchen);
        $this->records = $staff + $this->modules($this->kitchen, $staff['sub-area']);
        $this->records['bar shift'] = $this->staff($this->bar)['shift'];
    }

    public function test_renaming_an_area_changes_its_name_and_family_only()
    {
        $this->actingAs($this->organizer)
            ->put("/areas/{$this->kitchen->id}", ['name' => 'Cucina grande', 'family' => AreaFamily::Logistics->value])
            ->assertSessionHasNoErrors();

        $this->kitchen->refresh();
        $this->assertSame('Cucina grande', $this->kitchen->name);
        $this->assertSame(AreaFamily::Logistics, $this->kitchen->family);

        foreach (['shift', 'sub-area', 'role', 'product', 'till', 'item', 'supply'] as $record) {
            $this->assertSame($this->kitchen->id, $this->records[$record]->fresh()->area_id, $record);
        }
        $this->assertModelExists($this->records['signup']);

        // Still "my area" for whoever works there.
        $this->actingAs($this->records['volunteer']->fresh())->get('/me')->assertOk()->assertInertia(
            fn ($page) => $page->where('shifts.0.id', $this->records['shift']->id)
                ->where('shifts.0.area', 'Cucina grande')
                ->where('shifts.0.isMyArea', true)
        );
    }

    public function test_an_area_needs_a_name()
    {
        $this->actingAs($this->organizer)
            ->put("/areas/{$this->kitchen->id}", ['name' => ''])
            ->assertSessionHasErrors(['name' => "Il nome dell'area è obbligatorio."]);

        $this->assertSame('Cucina', $this->kitchen->fresh()->name);
    }

    /**
     * Assigned people of future shifts aren't told: step 1.7 adds
     * ShiftCancelled for deleted shifts, but lists only the shift routes,
     * not this one.
     */
    public function test_deleting_an_area_takes_its_shifts_signups_sub_areas_and_roles()
    {
        $this->actingAs($this->organizer)->delete("/areas/{$this->kitchen->id}")->assertRedirect();

        $this->assertModelMissing($this->kitchen);
        foreach (['shift', 'signup', 'sub-area', 'role'] as $record) {
            $this->assertModelMissing($this->records[$record]);
        }

        // The people stay; the manager isn't one any more.
        $this->assertNotSoftDeleted($this->records['volunteer']);
        $this->assertNotSoftDeleted($this->records['manager']);
        $this->assertTrue($this->records['manager']->fresh()->managedAreaIds()->isEmpty());

        // The other area is untouched.
        $this->assertModelExists($this->bar);
        $this->assertModelExists($this->records['bar shift']);

        Notification::assertNothingSent();
    }

    public function test_the_modules_records_outlive_the_area_with_no_area()
    {
        $this->actingAs($this->organizer)->delete("/areas/{$this->kitchen->id}")->assertRedirect();

        foreach (['product', 'till', 'item', 'supply'] as $record) {
            $fresh = $this->records[$record]->fresh();
            $this->assertNotNull($fresh, "{$record} survives");
            $this->assertNull($fresh->area_id, "{$record}.area_id");

            if ($record !== 'till') {
                $this->assertNull($fresh->sub_area_id, "{$record}.sub_area_id");
            }
        }

        $this->assertTrue($this->records['till']->fresh()->products()->whereKey($this->records['product']->id)->exists());
    }

    /**
     * A future shift of the area in its sub-area, with an assigned volunteer
     * reachable by email, and a manager whose only role is this area.
     *
     * @return array<string, Model>
     */
    private function staff(Area $area): array
    {
        $subArea = SubArea::factory()->create(['tenant_id' => $area->tenant_id, 'area_id' => $area->id, 'name' => "Postazione {$area->name}"]);
        $shift = Shift::factory()->for($area)->create([
            'tenant_id' => $area->tenant_id,
            'sub_area_id' => $subArea->id,
            'starts_at' => now()->addDays(5)->setTime(18, 0),
            'ends_at' => now()->addDays(5)->setTime(22, 0),
        ]);
        $volunteer = Person::factory()->create(['tenant_id' => $area->tenant_id, 'email' => fake()->unique()->safeEmail()]);
        $signup = ShiftSignup::factory()->create(['shift_id' => $shift->id, 'person_id' => $volunteer->id, 'status' => SignupStatus::Assigned]);
        $manager = Person::factory()->withPassword()->create(['tenant_id' => $area->tenant_id]);
        $role = PersonRole::factory()->for($manager)->create([
            'tenant_id' => $area->tenant_id,
            'event_id' => $area->event_id,
            'role' => Role::AreaManager,
            'area_id' => $area->id,
        ]);

        return ['sub-area' => $subArea, 'shift' => $shift, 'volunteer' => $volunteer, 'signup' => $signup, 'manager' => $manager, 'role' => $role];
    }

    /**
     * A product, a till selling it, an order line and a supply of the area
     * and its sub-area.
     *
     * @return array<string, Model>
     */
    private function modules(Area $area, SubArea $subArea): array
    {
        $product = Product::factory()->create(['event_id' => $area->event_id, 'area_id' => $area->id, 'sub_area_id' => $subArea->id]);
        $till = Till::factory()->create(['event_id' => $area->event_id, 'area_id' => $area->id]);
        $till->products()->attach($product);
        $order = Order::factory()->create(['event_id' => $area->event_id, 'till_id' => $till->id, 'paid' => true]);
        $item = OrderItem::create([
            'tenant_id' => $area->tenant_id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'unit_price' => $product->price,
            'quantity' => 1,
            'status' => 'pending',
            'area_id' => $area->id,
            'sub_area_id' => $subArea->id,
        ]);
        $supply = Supply::factory()->create(['event_id' => $area->event_id, 'area_id' => $area->id, 'sub_area_id' => $subArea->id]);

        return ['product' => $product, 'till' => $till, 'item' => $item, 'supply' => $supply];
    }
}
