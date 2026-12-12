<?php

namespace Tests\Feature\Manage;

use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Order numbers come from a counter per event (ADR-008, D29): what a sale
 * finds before the counter, and what it leaves behind. Tills selling at
 * once are OrderNumberRaceTest, on PostgreSQL.
 *
 * @see docs/review/03-roadmap.md step 4.2
 */
class OrderNumberTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $event;

    private Product $panino;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->event = Event::factory()->for($this->tenant)->create();
        $this->panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'price' => 3.50]);
    }

    private function sell(?Event $event = null, ?Product $product = null, array $cart = [])
    {
        return $this->actingAs($this->organizer)
            ->withSession(['current_event_id' => ($event ?? $this->event)->id])
            ->post('/orders', $cart + ['items' => [['product_id' => ($product ?? $this->panino)->id, 'quantity' => 1]]]);
    }

    private function lastNumber(?Event $event = null): ?int
    {
        $value = DB::table('event_order_counters')->where('event_id', ($event ?? $this->event)->id)->value('last_number');

        return $value === null ? null : (int) $value;
    }

    /** @return list<int> */
    private function numbers(?Event $event = null): array
    {
        return Order::query()->where('event_id', ($event ?? $this->event)->id)->orderBy('id')->pluck('number')->all();
    }

    private function orderNumbered(int $number): Order
    {
        return Order::factory()->create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $this->event->id,
            'number' => $number,
        ]);
    }

    public function test_an_event_without_orders_starts_from_1()
    {
        $this->assertNull($this->lastNumber());

        $this->sell()->assertRedirect()->assertSessionHasNoErrors();
        $this->sell()->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([1, 2], $this->numbers());
        $this->assertSame(2, $this->lastNumber());
    }

    public function test_orders_from_before_the_counter_go_on_from_their_last_number()
    {
        foreach (range(1, 5) as $number) {
            $this->orderNumbered($number);
        }

        $this->sell()->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([1, 2, 3, 4, 5, 6], $this->numbers());
        $this->assertSame(6, $this->lastNumber());
    }

    public function test_an_order_that_bypassed_the_counter_does_not_block_the_next_sale()
    {
        $this->sell()->assertSessionHasNoErrors();
        // What a version from before step 4.2 does after the migration:
        // the largest number plus one, without the counter.
        $this->orderNumbered(2);
        $this->assertSame(1, $this->lastNumber());

        $this->sell()->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([1, 2, 3], $this->numbers());
        $this->assertSame(3, $this->lastNumber());
    }

    public function test_a_number_never_comes_back_when_its_order_is_gone()
    {
        $this->sell()->assertSessionHasNoErrors();
        $this->sell()->assertSessionHasNoErrors();
        Order::query()->where('number', 2)->delete();

        $this->sell()->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([1, 3], $this->numbers());
        $this->assertSame(3, $this->lastNumber());
    }

    public function test_each_event_counts_its_own_orders()
    {
        $other = Event::factory()->for($this->tenant)->create();
        $birra = Product::factory()->for($other)->create(['tenant_id' => $this->tenant->id]);

        $this->sell()->assertSessionHasNoErrors();
        $this->sell()->assertSessionHasNoErrors();
        $this->sell($other, $birra)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([1, 2], $this->numbers());
        $this->assertSame([1], $this->numbers($other));
        $this->assertSame(2, $this->lastNumber());
        $this->assertSame(1, $this->lastNumber($other));
    }

    public function test_a_refused_sale_takes_no_number()
    {
        $this->sell(cart: ['items' => [['product_id' => $this->panino->id, 'quantity' => 0]]])->assertSessionHasErrors();

        $this->assertNull($this->lastNumber());

        $this->sell()->assertSessionHasNoErrors();
        $this->assertSame([1], $this->numbers());
    }

    /**
     * Today an event with a counter has orders, and they keep it (D33).
     * Should its orders ever go, the counter alone never holds it back.
     */
    public function test_the_counter_goes_with_its_event()
    {
        $this->sell()->assertSessionHasNoErrors();
        Order::query()->delete();

        $this->event->delete();

        $this->assertNull($this->lastNumber());
    }

    public function test_a_cart_sent_again_takes_no_number()
    {
        $cart = ['client_uuid' => '6f0c2d8e-3b1a-4f5e-8c7d-9a0b1c2d3e4f'];

        $this->sell(cart: $cart)->assertSessionHasNoErrors();
        $this->sell(cart: $cart)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->lastNumber());

        $this->sell()->assertSessionHasNoErrors();

        $this->assertSame([1, 2], $this->numbers());
        $this->assertSame(2, $this->lastNumber());
    }
}
