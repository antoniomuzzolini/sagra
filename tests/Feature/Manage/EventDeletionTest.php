<?php

namespace Tests\Feature\Manage;

use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Person;
use App\Models\Product;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Deleting an event (D33). The event has no soft delete, so the foreign
 * keys cascade: the takings and the supplies go with it, and the attachment
 * rows go without the model's hook that removes their files.
 *
 * @see docs/review/03-roadmap.md step 0.10
 */
class EventDeletionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Step 1.3 refuses to delete an event with orders, supplies or
     * attachments.
     *
     * @see docs/review/03-roadmap.md step 1.3
     */
    public function test_bug_d33_deleting_an_event_wipes_orders_and_orphans_invoices()
    {
        Storage::fake(SupplyAttachment::DISK);

        $tenant = Tenant::factory()->create();
        $organizer = Person::factory()->organizer()->for($tenant)->create();
        $event = Event::factory()->for($tenant)->create();
        $other = Event::factory()->for($tenant)->create();

        $sold = $this->sale($event);
        $kept = $this->sale($other);
        $supply = Supply::factory()->for($event)->create(['tenant_id' => $tenant->id]);
        $this->actingAs($organizer)->post("/supplies/{$supply->id}/attachments", [
            'file' => UploadedFile::fake()->create('fattura.pdf', 20, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $invoice = SupplyAttachment::firstOrFail()->path;

        $this->actingAs($organizer)->delete("/events/{$event->id}")->assertRedirect(route('events.index'));

        $this->assertModelMissing($event);
        foreach ($sold as $what => $record) {
            $this->assertNull($record->fresh(), "{$what} is gone");
        }
        $this->assertModelMissing($supply);
        $this->assertSame(0, SupplyAttachment::count());

        // The invoice stays on disk with no row pointing at it.
        Storage::disk(SupplyAttachment::DISK)->assertExists($invoice);

        // The other event keeps its takings.
        foreach ($kept as $what => $record) {
            $this->assertNotNull($record->fresh(), "{$what} of the other event");
        }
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
}
