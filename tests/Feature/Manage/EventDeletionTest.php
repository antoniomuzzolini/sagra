<?php

namespace Tests\Feature\Manage;

use App\Enums\Module;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Phase;
use App\Models\Product;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\SubArea;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Deleting an event (D33). An event with orders or supplies keeps them: the
 * modules refuse with a domain error, and the foreign keys refuse after them.
 * An event without takings or expenses goes with its skeleton.
 *
 * @see docs/review/03-roadmap.md step 1.3
 */
class EventDeletionTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->event = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2027']);
    }

    /**
     * Was test_bug_d33_deleting_an_event_wipes_orders_and_orphans_invoices:
     * the foreign keys cascaded, so the takings and the supplies went with
     * the event, and the invoice stayed on disk with no row pointing at it.
     */
    public function test_an_event_with_orders_and_invoices_is_not_deleted()
    {
        Storage::fake(SupplyAttachment::DISK);

        $other = Event::factory()->for($this->tenant)->create();
        $sold = $this->sale($this->event);
        $kept = $this->sale($other);
        $supply = Supply::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($this->organizer)->post("/supplies/{$supply->id}/attachments", [
            'file' => UploadedFile::fake()->create('fattura.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $invoice = SupplyAttachment::firstOrFail();

        $this->actingAs($this->organizer)->from("/events/{$this->event->id}")
            ->delete("/events/{$this->event->id}")
            ->assertRedirect("/events/{$this->event->id}")
            ->assertSessionHasErrors('domain');

        $this->assertModelExists($this->event);
        foreach ($sold as $what => $record) {
            $this->assertNotNull($record->fresh(), "{$what} is kept");
        }
        foreach ($kept as $what => $record) {
            $this->assertNotNull($record->fresh(), "{$what} of the other event");
        }
        $this->assertModelExists($supply);
        $this->assertModelExists($invoice);
        Storage::disk(SupplyAttachment::DISK)->assertExists($invoice->path);
    }

    /**
     * The orders are the event's takings. The flag only hides the module, so
     * an edition that switched it off still has them.
     */
    public function test_an_event_with_orders_is_not_deleted_even_with_the_module_off()
    {
        $this->sale($this->event);
        $this->event->update(['enabled_modules' => [Module::Shifts->value]]);

        $this->actingAs($this->organizer)->delete("/events/{$this->event->id}")
            ->assertSessionHasErrors(['domain' => 'L\'evento «Sagra 2027» ha già un ordine, cioè un incasso: per questo non si può eliminare.']);

        $this->assertModelExists($this->event);
    }

    public function test_an_event_with_supplies_alone_is_not_deleted()
    {
        Supply::factory()->count(2)->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)->delete("/events/{$this->event->id}")
            ->assertSessionHasErrors(['domain' => 'L\'evento «Sagra 2027» ha già 2 forniture, cioè delle spese: per questo non si può eliminare.']);

        $this->assertModelExists($this->event);
        $this->assertSame(2, Supply::count());
    }

    public function test_the_message_counts_the_orders()
    {
        $this->sale($this->event);
        $this->sale($this->event);
        $this->sale($this->event);

        $this->actingAs($this->organizer)->delete("/events/{$this->event->id}")
            ->assertSessionHasErrors(['domain' => 'L\'evento «Sagra 2027» ha già 3 ordini, cioè un incasso: per questo non si può eliminare.']);
    }

    public function test_the_message_says_one_supply()
    {
        Supply::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)->delete("/events/{$this->event->id}")
            ->assertSessionHasErrors(['domain' => 'L\'evento «Sagra 2027» ha già una fornitura, cioè una spesa: per questo non si può eliminare.']);
    }

    /**
     * An event without takings or expenses goes, and takes its skeleton:
     * phases, areas, shifts, signups, responsabili, the price list and the
     * tills. Another event keeps its own, and its orders and supplies don't
     * count for this one.
     */
    public function test_an_event_without_orders_or_supplies_is_deleted_with_what_it_holds()
    {
        $held = $this->skeleton($this->event);
        $other = Event::factory()->for($this->tenant)->create();
        $kept = $this->skeleton($other)
            + array_combine(['sold order', 'sold item', 'sale till', 'sold product'], $this->sale($other))
            + ['supply' => Supply::factory()->for($other)->create(['tenant_id' => $this->tenant->id])];

        $this->actingAs($this->organizer)->delete("/events/{$this->event->id}")
            ->assertRedirect(route('events.index'))
            ->assertSessionHasNoErrors();

        $this->assertModelMissing($this->event);
        foreach ($held as $what => $record) {
            $this->assertNull($record->fresh(), "{$what} goes with the event");
        }
        foreach ($kept as $what => $record) {
            $this->assertNotNull($record->fresh(), "{$what} of the other event");
        }
    }

    /**
     * The confirmation says what deleting takes with it: the page gets the
     * counts of this event only.
     */
    public function test_the_event_page_counts_what_deletion_takes()
    {
        $this->skeleton($this->event);
        $area = Area::factory()->for($this->event)->create();
        $shift = Shift::factory()->for($area)->create();
        ShiftSignup::factory()->count(2)->for($shift)->create();
        // A second role of the same responsabile: still one person.
        $manager = PersonRole::firstOrFail()->person;
        PersonRole::factory()->for($manager)->create(['area_id' => $area->id, 'role' => Role::AreaManager]);
        $this->skeleton(Event::factory()->for($this->tenant)->create());

        $this->actingAs($this->organizer)->get("/events/{$this->event->id}")
            ->assertInertia(fn ($page) => $page
                ->component('Events/Show')
                ->has('event.areas', 2)
                ->where('event.deletes', ['shifts' => 2, 'signups' => 3, 'managers' => 1]));
    }

    /**
     * The foreign key refuses on its own, should an order slip in between
     * the check and the delete. A mass delete skips the model events, so
     * only the key is left. The query fails as the last action (§4).
     */
    public function test_the_database_keeps_an_event_with_orders()
    {
        $this->sale($this->event);

        $this->expectException(QueryException::class);

        Event::query()->whereKey($this->event->id)->delete();
    }

    public function test_the_database_keeps_an_event_with_supplies()
    {
        Supply::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        $this->expectException(QueryException::class);

        Event::query()->whereKey($this->event->id)->delete();
    }

    /**
     * A paid order of $event at a till, with one line.
     *
     * @return array{order: Order, item: OrderItem, till: Till, product: Product}
     */
    private function sale(Event $event): array
    {
        $product = Product::factory()->for($event)->create(['tenant_id' => $event->tenant_id, 'price' => 3.50]);
        $till = Till::factory()->for($event)->create(['tenant_id' => $event->tenant_id]);
        $order = Order::factory()->for($event)->create(['tenant_id' => $event->tenant_id, 'till_id' => $till->id, 'total' => 3.50]);
        $item = OrderItem::create([
            'tenant_id' => $event->tenant_id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'unit_price' => $product->price,
            'quantity' => 1,
            'status' => 'served',
        ]);

        return ['order' => $order, 'item' => $item, 'till' => $till, 'product' => $product];
    }

    /**
     * What an edition holds before it takes a euro: a phase, an area with a
     * sub-area, a shift with a signup, a responsabile, a product and a till.
     *
     * @return array<string, Model>
     */
    private function skeleton(Event $event): array
    {
        $area = Area::factory()->for($event)->create();
        $shift = Shift::factory()->for($area)->create();

        return [
            'phase' => Phase::factory()->for($event)->create(),
            'area' => $area,
            'sub-area' => SubArea::factory()->for($area)->create(),
            'shift' => $shift,
            'signup' => ShiftSignup::factory()->for($shift)->assigned()->create(),
            'role' => PersonRole::factory()->for(Person::factory()->for($event->tenant))->create([
                'area_id' => $area->id, 'role' => Role::AreaManager,
            ]),
            'product' => Product::factory()->for($event)->create(),
            'till' => Till::factory()->for($event)->create(),
        ];
    }
}
