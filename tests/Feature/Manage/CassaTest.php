<?php

namespace Tests\Feature\Manage;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CassaTest extends TestCase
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
        $this->event = Event::factory()->for($this->tenant)->create();
    }

    private function evSession(): array
    {
        return ['current_event_id' => $this->event->id];
    }

    public function test_an_organizer_adds_a_product()
    {
        $area = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/products', [
            'name' => 'Panino', 'price' => 3.5, 'area_id' => $area->id, 'active' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('products', ['name' => 'Panino', 'event_id' => $this->event->id, 'area_id' => $area->id]);
    }

    public function test_a_manager_cannot_manage_the_listino()
    {
        $manager = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id, 'person_id' => $manager->id,
            'event_id' => $this->event->id, 'area_id' => Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id])->id,
            'role' => Role::AreaManager,
        ]);

        $this->actingAs($manager)->withSession($this->evSession())->post('/products', ['name' => 'X', 'price' => 1])->assertForbidden();
    }

    public function test_staff_ring_up_an_order_and_the_total_is_computed()
    {
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'price' => 3.50]);
        $birra = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'price' => 4.00]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [
                ['product_id' => $panino->id, 'quantity' => 2],
                ['product_id' => $birra->id, 'quantity' => 1],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $order = Order::firstOrFail();
        $this->assertSame('11.00', $order->total); // 2*3.50 + 4.00
        $this->assertSame(1, $order->number);
        $this->assertTrue($order->paid);
        $this->assertSame($this->organizer->id, $order->created_by);
        $this->assertCount(2, $order->items);
    }

    public function test_order_lines_snapshot_the_product()
    {
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Panino', 'price' => 3.50]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $panino->id, 'quantity' => 1]],
        ]);

        $panino->update(['name' => 'Panino grande', 'price' => 5]);

        $item = Order::firstOrFail()->items->first();
        $this->assertSame('Panino', $item->name); // snapshot, not the new name
        $this->assertSame('3.50', $item->unit_price);
    }

    public function test_order_numbers_are_sequential_per_event()
    {
        $p = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        foreach (range(1, 3) as $_) {
            $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
                'items' => [['product_id' => $p->id, 'quantity' => 1]],
            ]);
        }

        $this->assertSame([1, 2, 3], Order::orderBy('number')->pluck('number')->all());
    }

    public function test_a_product_of_another_event_is_rejected()
    {
        $foreign = Product::factory()->for(Event::factory()->for($this->tenant))->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $foreign->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('items.0.product_id');

        $this->assertSame(0, Order::count());
    }

    public function test_paid_can_be_toggled()
    {
        $order = Order::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'paid' => true]);

        $this->actingAs($this->organizer)->put("/orders/{$order->id}", ['paid' => false])->assertRedirect();

        $this->assertFalse($order->fresh()->paid);
    }

    public function test_a_plain_volunteer_cannot_reach_the_till()
    {
        $volunteer = Person::factory()->for($this->tenant)->create();

        $this->actingAs($volunteer)->get('/cassa')->assertForbidden();
        $this->actingAs($volunteer)->post('/orders', ['items' => []])->assertForbidden();
    }

    /**
     * Block 4 rewrites the sale (4.1) and the page's props (4.3); these
     * pin what they do today and must stay green.
     *
     * @see docs/review/03-roadmap.md block 4, before the change
     */
    public function test_an_inactive_product_cannot_be_sold()
    {
        $off = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'active' => false]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $off->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('items.0.product_id');

        $this->assertSame(0, Order::count());
    }

    /**
     * The till shows why a sale was refused (step 4.3): in Italian, for a
     * product switched off or taken off the till's menu while it sold.
     *
     * @see docs/review/03-roadmap.md step 4.3
     */
    public function test_a_product_no_longer_on_sale_is_refused_with_a_message_for_the_till()
    {
        $message = 'Un prodotto del carrello non è più in vendita a questa cassa: toglilo e riprova.';
        $off = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'active' => false]);
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $birra = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $sell = fn (Product $product) => $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $panino->id, 'quantity' => 1], ['product_id' => $product->id, 'quantity' => 1]],
        ]);

        // Switched off, at an event without tills (exists).
        $sell($off)->assertSessionHasErrors(['items.1.product_id' => $message]);
        // Active, but off the till's menu (in).
        Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id])->products()->sync([$panino->id]);
        $sell($birra)->assertSessionHasErrors(['items.1.product_id' => $message]);

        $this->assertSame(0, Order::count());
    }

    /**
     * @see docs/review/03-roadmap.md block 4, before the change
     */
    public function test_an_order_can_be_left_unpaid()
    {
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $panino->id, 'quantity' => 1]],
            'paid' => false,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertFalse(Order::firstOrFail()->paid);
    }

    /**
     * @see docs/review/03-roadmap.md block 4, before the change
     */
    public function test_quantity_must_be_between_1_and_999()
    {
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        foreach ([0, 1000] as $quantity) {
            $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
                'items' => [['product_id' => $panino->id, 'quantity' => $quantity]],
            ])->assertSessionHasErrors('items.0.quantity');
        }
        $this->assertSame(0, Order::count());

        foreach ([1, 999] as $quantity) {
            $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
                'items' => [['product_id' => $panino->id, 'quantity' => $quantity]],
            ])->assertSessionHasNoErrors();
        }
        $this->assertSame([1, 999], Order::with('items')->orderBy('number')->get()->map(fn ($o) => $o->items->first()->quantity)->all());
    }

    /**
     * @see docs/review/03-roadmap.md block 4, before the change
     */
    public function test_notes_and_cash_method_are_stored()
    {
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $panino->id, 'quantity' => 1]],
            'notes' => 'Senza cipolla',
        ])->assertSessionHasNoErrors();

        $order = Order::firstOrFail();
        $this->assertSame('Senza cipolla', $order->notes);
        $this->assertSame('cash', $order->payment_method);
    }

    /**
     * What the point of sale reads: the page's own props, and the shape of
     * each row.
     *
     * @see docs/review/03-roadmap.md block 4, before the change
     */
    public function test_the_pos_props_shape()
    {
        $cucina = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina']);
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Panino', 'price' => 3.50, 'area_id' => $cucina->id]);
        $till = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cassa 1']);
        $till->products()->sync([$panino->id]);
        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $panino->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();

        $response = $this->actingAs($this->organizer)->withSession($this->evSession())->get('/cassa')->assertOk();

        $shared = ['errors', 'name', 'quote', 'auth', 'flash', 'eventContext', 'modules'];
        $this->assertEqualsCanonicalizing(
            ['event', 'canManageListino', 'tills', 'currentTillId', 'externalReceipts', 'paymentMethods', 'listino', 'areas', 'products', 'orders'],
            array_values(array_diff(array_keys($response->viewData('page')['props']), $shared)),
        );

        $response->assertInertia(fn (Assert $page) => $page
            ->component('Manage/Cassa')
            ->where('event', ['id' => $this->event->id, 'name' => $this->event->name])
            ->where('canManageListino', true)
            ->where('currentTillId', $till->id)
            ->where('externalReceipts', false)
            ->where('paymentMethods', [
                ['value' => 'cash', 'label' => 'Contanti'],
                ['value' => 'card', 'label' => 'Carta'],
                ['value' => 'mixed', 'label' => 'Misto'],
            ])
            ->has('tills', 1, fn (Assert $t) => $t
                ->where('id', $till->id)->where('name', 'Cassa 1')->where('areaId', null)
                ->where('canManage', true)->where('productIds', [$panino->id]))
            ->has('listino', 1, fn (Assert $p) => $p->where('id', $panino->id)->where('name', 'Panino')->where('price', '3.50'))
            ->has('areas', 1, fn (Assert $a) => $a->where('id', $cucina->id)->where('name', 'Cucina')->where('subAreas', []))
            ->has('products', 1, fn (Assert $p) => $p
                ->where('id', $panino->id)->where('name', 'Panino')->where('price', '3.50')
                ->where('areaId', $cucina->id)->where('area', 'Cucina')->where('subAreaId', null))
            ->has('orders', 1, fn (Assert $o) => $o
                ->where('id', Order::firstOrFail()->id)->where('number', 1)->where('total', '7.00')
                ->where('paid', true)->where('paymentMethod', 'cash')->where('receiptNumber', null)
                ->where('canChangePayment', true)->has('createdAt')
                ->where('items', [['name' => 'Panino', 'quantity' => 2]])));
    }

    /**
     * @see docs/review/03-roadmap.md block 4, before the change
     */
    public function test_the_pos_lists_the_last_30_orders_of_the_current_till()
    {
        $here = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'A']);
        $there = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'B']);
        foreach (range(1, 35) as $number) {
            Order::factory()->for($this->event)->create([
                'tenant_id' => $this->tenant->id,
                'till_id' => $number <= 32 ? $here->id : $there->id,
                'number' => $number,
            ]);
        }

        $numbers = collect($this->actingAs($this->organizer)
            ->withSession([...$this->evSession(), 'current_till_id' => $here->id])
            ->get('/cassa')->assertOk()
            ->viewData('page')['props']['orders'])->pluck('number')->all();

        $this->assertSame(range(32, 3), $numbers);
    }

    /**
     * Step 4.1 adds `client_uuid` to make a retried sale idempotent. Without
     * one nothing is deduplicated: two identical carts are two sales. Must
     * stay green after 4.1.
     *
     * @see docs/review/03-roadmap.md step 0.10
     */
    public function test_an_order_without_client_uuid_is_still_accepted()
    {
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'price' => 3.50]);
        $cart = ['items' => [['product_id' => $panino->id, 'quantity' => 2]], 'paid' => true];

        foreach (range(1, 2) as $_) {
            $this->actingAs($this->organizer)->withSession($this->evSession())
                ->post('/orders', $cart)
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        $orders = Order::query()->orderBy('number')->get();
        $this->assertSame([1, 2], $orders->pluck('number')->all());
        $this->assertSame(['7.00', '7.00'], $orders->pluck('total')->all());
    }

    /**
     * With one till the page hides the selector and works at that till; the
     * sale goes there too, though nothing put it in the session. So the
     * till's list of recent orders shows it, and the till's menu holds.
     * Was test_bug_adr008_single_till_orders_have_no_till.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_a_single_till_records_its_orders()
    {
        $panino = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $birra = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $till = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cassa 1']);
        $till->products()->sync([$panino->id]);

        $this->actingAs($this->organizer)->withSession($this->evSession())->get('/cassa')
            ->assertInertia(fn ($page) => $page->has('tills', 1)->where('currentTillId', $till->id)->has('products', 1));

        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $panino->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($till->id, Order::firstOrFail()->till_id);

        $this->actingAs($this->organizer)->withSession($this->evSession())->get('/cassa')
            ->assertInertia(fn ($page) => $page->where('currentTillId', $till->id)->has('orders', 1));

        // Not on the till's menu: refused.
        $this->actingAs($this->organizer)->withSession($this->evSession())->post('/orders', [
            'items' => [['product_id' => $birra->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('items.0.product_id');

        $this->assertSame(1, Order::count());
    }
}
