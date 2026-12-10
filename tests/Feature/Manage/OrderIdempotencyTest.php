<?php

namespace Tests\Feature\Manage;

use App\Actions\RegisterOrder;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A sale sent again finds its order (ADR-008, D29): the till sends the
 * cart's id, client_uuid, and a lost answer no longer means a second order.
 * The concurrent case is OrderIdempotencyRaceTest, on PostgreSQL.
 *
 * @see docs/review/03-roadmap.md step 4.1
 */
class OrderIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private const CART = '0b8f6a52-7f1e-4c4e-9d1a-2f3b4c5d6e7f';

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
        $this->panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Panino', 'price' => 3.50]);
    }

    private function sell(array $cart, ?Person $as = null)
    {
        return $this->actingAs($as ?? $this->organizer)
            ->withSession(['current_event_id' => $this->event->id])
            ->post('/orders', $cart);
    }

    public function test_the_same_client_uuid_twice_makes_one_order()
    {
        $cart = ['items' => [['product_id' => $this->panino->id, 'quantity' => 2]], 'client_uuid' => self::CART];

        $this->sell($cart)->assertRedirect()->assertSessionHasNoErrors();
        $this->sell($cart)->assertRedirect()->assertSessionHasNoErrors();

        $order = Order::with('items')->sole();
        $this->assertSame(self::CART, $order->client_uuid);
        $this->assertSame(1, $order->number);
        $this->assertSame('7.00', $order->total);
        $this->assertCount(1, $order->items);
    }

    public function test_a_retry_after_the_product_was_switched_off_gets_the_order_without_an_error()
    {
        $cart = ['items' => [['product_id' => $this->panino->id, 'quantity' => 1]], 'client_uuid' => self::CART];
        $this->sell($cart)->assertSessionHasNoErrors();

        $this->panino->update(['active' => false]);

        $this->sell($cart)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, Order::count());
    }

    public function test_a_retry_with_other_lines_leaves_the_first_order_as_it_was()
    {
        $birra = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Birra', 'price' => 4]);
        $this->sell(['items' => [['product_id' => $this->panino->id, 'quantity' => 1]], 'client_uuid' => self::CART]);

        $this->sell(['items' => [['product_id' => $birra->id, 'quantity' => 3]], 'paid' => false, 'client_uuid' => self::CART])
            ->assertSessionHasNoErrors();

        $order = Order::with('items')->sole();
        $this->assertSame(['Panino'], $order->items->pluck('name')->all());
        $this->assertSame('3.50', $order->total);
        $this->assertTrue($order->paid);
    }

    public function test_the_id_is_matched_whatever_its_case()
    {
        $cart = ['items' => [['product_id' => $this->panino->id, 'quantity' => 1]]];

        $this->sell([...$cart, 'client_uuid' => strtoupper(self::CART)])->assertSessionHasNoErrors();
        $this->sell([...$cart, 'client_uuid' => self::CART])->assertSessionHasNoErrors();

        $this->assertSame(self::CART, Order::sole()->client_uuid);
    }

    public function test_a_client_uuid_that_is_not_a_uuid_is_refused()
    {
        $this->sell(['items' => [['product_id' => $this->panino->id, 'quantity' => 1]], 'client_uuid' => 'carrello-1'])
            ->assertSessionHasErrors(['client_uuid' => 'Ricarica la pagina e riprova.']);

        $this->assertSame(0, Order::count());
    }

    /**
     * The id is unique within the association: another association's
     * sale with the same id is its own order, and neither sees the other.
     */
    public function test_the_same_client_uuid_in_another_association_is_another_order()
    {
        $this->sell(['items' => [['product_id' => $this->panino->id, 'quantity' => 1]], 'client_uuid' => self::CART]);

        $other = Tenant::factory()->create();
        $theirOrganizer = Person::factory()->organizer()->for($other)->create();
        $theirEvent = Event::factory()->for($other)->create();
        $theirProduct = Product::factory()->for($theirEvent)->create(['tenant_id' => $other->id, 'price' => 2]);

        $this->actingAs($theirOrganizer)->withSession(['current_event_id' => $theirEvent->id])
            ->post('/orders', ['items' => [['product_id' => $theirProduct->id, 'quantity' => 1]], 'client_uuid' => self::CART])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(
            [[$this->tenant->id, '3.50'], [$other->id, '2.00']],
            Order::query()->orderBy('id')->get()->map(fn (Order $o) => [$o->tenant_id, $o->total])->all(),
        );
    }

    public function test_a_manager_of_the_event_sells_through_the_action()
    {
        $manager = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id, 'person_id' => $manager->id, 'event_id' => $this->event->id,
            'area_id' => Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id])->id,
            'role' => Role::AreaManager,
        ]);

        $order = app(RegisterOrder::class)($manager, $this->event, null, [
            'items' => [['product_id' => $this->panino->id, 'quantity' => 1]],
        ]);

        $this->assertTrue($order->wasRecentlyCreated);
        $this->assertSame($manager->id, $order->created_by);
    }

    /**
     * The entry check (D23): the action doesn't trust its caller. Today the
     * route lets in staff only; a device (block 11) will be another way in.
     */
    public function test_the_action_refuses_an_organizer_of_another_association()
    {
        $stranger = Person::factory()->organizer()->for(Tenant::factory())->create();

        $this->expectException(AuthorizationException::class);

        try {
            app(RegisterOrder::class)($stranger, $this->event, null, [
                'items' => [['product_id' => $this->panino->id, 'quantity' => 1]],
            ]);
        } finally {
            $this->assertSame(0, Order::count());
        }
    }

    public function test_the_action_refuses_a_plain_volunteer()
    {
        $volunteer = Person::factory()->for($this->tenant)->create();

        $this->expectException(AuthorizationException::class);

        try {
            app(RegisterOrder::class)($volunteer, $this->event, null, [
                'items' => [['product_id' => $this->panino->id, 'quantity' => 1]],
            ]);
        } finally {
            $this->assertSame(0, Order::count());
        }
    }

    public function test_the_action_refuses_a_manager_of_another_event_only()
    {
        $manager = Person::factory()->for($this->tenant)->create();
        $otherEvent = Event::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id, 'person_id' => $manager->id, 'event_id' => $otherEvent->id,
            'area_id' => Area::factory()->for($otherEvent)->create(['tenant_id' => $this->tenant->id])->id,
            'role' => Role::AreaManager,
        ]);

        $this->expectException(AuthorizationException::class);

        app(RegisterOrder::class)($manager, $this->event, null, [
            'items' => [['product_id' => $this->panino->id, 'quantity' => 1]],
        ]);
    }
}
