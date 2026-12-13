<?php

namespace Tests\Feature\Manage;

use App\Actions\ChangeOrderPayment;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderPaymentChange;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Who took the money, when, and how (D29): set at the sale, and every
 * change after it kept with its author.
 *
 * @see docs/review/03-roadmap.md step 4.4
 */
class OrderPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $event;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->event = Event::factory()->for($this->tenant)->create();
        $this->product = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'price' => 3.50]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function sell(Person $cashier, array $extra = []): TestResponse
    {
        return $this->actingAs($cashier)->withSession(['current_event_id' => $this->event->id])->post('/orders', [
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
            ...$extra,
        ]);
    }

    /**
     * Someone with a role in the event: they sell at any till (step 1.1).
     */
    private function staff(): Person
    {
        $person = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id, 'person_id' => $person->id, 'event_id' => $this->event->id,
            'area_id' => Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id])->id, 'role' => Role::AreaManager,
        ]);

        return $person;
    }

    public function test_a_paid_sale_records_the_cashier_and_the_time()
    {
        $this->travelTo('2027-06-05 21:15:00');
        $cashier = $this->staff();

        $this->sell($cashier)->assertRedirect()->assertSessionHasNoErrors();

        $order = Order::sole();
        $this->assertTrue($order->paid);
        $this->assertSame($cashier->id, $order->paid_by);
        $this->assertSame('2027-06-05 21:15:00', $order->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame($cashier->id, $order->payer->id);
        // The sale itself is no change: the table keeps what happens after.
        $this->assertSame(0, OrderPaymentChange::count());
    }

    public function test_an_unpaid_sale_has_no_payer()
    {
        $this->sell($this->organizer, ['paid' => false])->assertSessionHasNoErrors();

        $order = Order::sole();
        $this->assertFalse($order->paid);
        $this->assertNull($order->paid_by);
        $this->assertNull($order->paid_at);
    }

    public function test_the_payment_method_is_saved_and_cash_is_the_default()
    {
        $this->sell($this->organizer, ['payment_method' => 'card'])->assertSessionHasNoErrors();
        $this->sell($this->organizer, ['payment_method' => 'mixed'])->assertSessionHasNoErrors();
        $this->sell($this->organizer, ['payment_method' => null])->assertSessionHasNoErrors();
        $this->sell($this->organizer)->assertSessionHasNoErrors();

        $this->assertSame(['card', 'mixed', 'cash', 'cash'], Order::orderBy('id')->pluck('payment_method')->all());
    }

    public function test_an_unknown_payment_method_is_refused()
    {
        $this->sell($this->organizer, ['payment_method' => 'bitcoin'])
            ->assertSessionHasErrors(['payment_method' => 'Scegli contanti, carta o misto.']);

        $this->assertSame(0, Order::count());
    }

    public function test_the_receipt_number_of_an_external_register_is_saved()
    {
        $this->sell($this->organizer, ['receipt_number' => '0042-0017'])->assertSessionHasNoErrors();
        $this->sell($this->organizer)->assertSessionHasNoErrors();

        $this->assertSame(['0042-0017', null], Order::orderBy('id')->pluck('receipt_number')->all());
    }

    public function test_a_receipt_number_is_at_most_50_characters()
    {
        $this->sell($this->organizer, ['receipt_number' => str_repeat('1', 50)])->assertSessionHasNoErrors();
        $this->sell($this->organizer, ['receipt_number' => str_repeat('1', 51)])
            ->assertSessionHasErrors(['receipt_number' => 'Il numero dello scontrino è al massimo di 50 caratteri.']);

        $this->assertSame(1, Order::count());
    }

    public function test_the_till_lists_how_each_order_was_paid()
    {
        $this->sell($this->organizer, ['payment_method' => 'card', 'receipt_number' => '0042-0017'])->assertSessionHasNoErrors();

        $this->actingAs($this->organizer)->withSession(['current_event_id' => $this->event->id])->get('/cassa')
            ->assertInertia(fn ($page) => $page->where('orders.0.paymentMethod', 'card')->where('orders.0.receiptNumber', '0042-0017'));
    }

    public function test_marking_unpaid_and_paid_again_leaves_a_row_each_with_its_author()
    {
        $till = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $order = Order::factory()->for($this->event)->create([
            'tenant_id' => $this->tenant->id, 'till_id' => $till->id, 'paid' => true,
            'paid_at' => '2027-06-05 20:00:00', 'paid_by' => $this->organizer->id,
        ]);
        $other = Person::factory()->organizer()->for($this->tenant)->create();

        $this->travelTo('2027-06-05 21:00:00');
        $this->actingAs($this->organizer)->put("/orders/{$order->id}", ['paid' => false])->assertRedirect()->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertFalse($order->paid);
        $this->assertNull($order->paid_at);
        $this->assertNull($order->paid_by);

        $this->travelTo('2027-06-05 21:30:00');
        $this->actingAs($other)->put("/orders/{$order->id}", ['paid' => true])->assertRedirect()->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertTrue($order->paid);
        $this->assertSame('2027-06-05 21:30:00', $order->paid_at->format('Y-m-d H:i:s'));
        $this->assertSame($other->id, $order->paid_by);

        $this->assertSame([
            [false, 'cash', $this->organizer->id, '2027-06-05 21:00:00'],
            [true, 'cash', $other->id, '2027-06-05 21:30:00'],
        ], $order->paymentChanges()->orderBy('id')->get()
            ->map(fn (OrderPaymentChange $c) => [$c->paid, $c->payment_method, $c->person_id, $c->created_at->format('Y-m-d H:i:s')])
            ->all());
        $this->assertSame($this->tenant->id, $order->paymentChanges()->value('tenant_id'));
    }

    public function test_correcting_the_method_is_a_change_and_keeps_who_took_the_money()
    {
        $cashier = $this->staff();
        $order = Order::factory()->for($this->event)->create([
            'tenant_id' => $this->tenant->id, 'paid' => true, 'payment_method' => 'cash',
            'paid_at' => '2027-06-05 20:00:00', 'paid_by' => $cashier->id,
        ]);

        $this->actingAs($this->organizer)->put("/orders/{$order->id}", ['payment_method' => 'card'])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('card', $order->payment_method);
        $this->assertTrue($order->paid);
        $this->assertSame($cashier->id, $order->paid_by);
        $this->assertSame('2027-06-05 20:00:00', $order->paid_at->format('Y-m-d H:i:s'));
        $change = $order->paymentChanges()->sole();
        $this->assertTrue($change->paid);
        $this->assertSame('card', $change->payment_method);
        $this->assertSame($this->organizer->id, $change->person->id);
    }

    public function test_paid_and_method_change_together_in_one_row()
    {
        $order = Order::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'paid' => false, 'payment_method' => 'cash']);

        $this->actingAs($this->organizer)->put("/orders/{$order->id}", ['paid' => true, 'payment_method' => 'mixed'])->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertTrue($order->paid);
        $this->assertSame('mixed', $order->payment_method);
        $this->assertSame($this->organizer->id, $order->paid_by);
        $this->assertSame([[true, 'mixed']], $order->paymentChanges->map(fn ($c) => [$c->paid, $c->payment_method])->all());
    }

    /**
     * Two cashiers tapping the same badge, or one tapping twice: the second
     * asks for what's already there, and nothing happened to record.
     */
    public function test_asking_for_what_is_already_there_records_nothing()
    {
        $order = Order::factory()->for($this->event)->create([
            'tenant_id' => $this->tenant->id, 'paid' => true, 'payment_method' => 'card',
            'paid_at' => '2027-06-05 20:00:00', 'paid_by' => $this->organizer->id,
        ]);

        foreach ([['paid' => true], ['payment_method' => 'card'], ['paid' => true, 'payment_method' => 'card']] as $input) {
            $this->actingAs($this->organizer)->put("/orders/{$order->id}", $input)->assertRedirect()->assertSessionHasNoErrors();
        }

        $this->assertSame(0, OrderPaymentChange::count());
        $this->assertSame('2027-06-05 20:00:00', $order->fresh()->paid_at->format('Y-m-d H:i:s'));
    }

    public function test_a_change_needs_paid_or_a_known_method()
    {
        $order = Order::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'paid' => true]);

        $this->actingAs($this->organizer)->put("/orders/{$order->id}", [])
            ->assertSessionHasErrors(['paid' => 'Indica se l\'ordine è pagato.']);
        $this->actingAs($this->organizer)->put("/orders/{$order->id}", ['paid' => 'forse'])
            ->assertSessionHasErrors(['paid' => 'Indica se l\'ordine è pagato.']);
        $this->actingAs($this->organizer)->put("/orders/{$order->id}", ['payment_method' => 'assegno'])
            ->assertSessionHasErrors(['payment_method' => 'Scegli contanti, carta o misto.']);

        $this->assertSame(0, OrderPaymentChange::count());
        $this->assertTrue($order->fresh()->paid);
    }

    /**
     * The route finds no order of another association (404) before the
     * Action is asked; the Action checks the tenant on its own all the same
     * (D23), for the callers to come.
     */
    public function test_the_action_refuses_an_order_of_another_association()
    {
        $order = Order::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'paid' => true]);
        $stranger = Person::factory()->organizer()->for(Tenant::factory())->create();

        $this->assertFalse(Gate::forUser($stranger)->allows('changePayment', $order));

        try {
            app(ChangeOrderPayment::class)($stranger, $order, ['paid' => false]);
            $this->fail('An organizer of another association changed the payment.');
        } catch (AuthorizationException) {
        }

        $this->assertTrue($order->fresh()->paid);
        $this->assertSame(0, OrderPaymentChange::count());
    }

    public function test_the_action_follows_the_tills_area()
    {
        $cassa = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $bar = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $managerOf = function (Area $area) {
            $person = Person::factory()->for($this->tenant)->create();
            PersonRole::factory()->create([
                'tenant_id' => $this->tenant->id, 'person_id' => $person->id, 'event_id' => $this->event->id,
                'area_id' => $area->id, 'role' => Role::AreaManager,
            ]);

            return $person;
        };
        $cassaManager = $managerOf($cassa);
        $barManager = $managerOf($bar);
        $nobody = Person::factory()->for($this->tenant)->create();
        $order = fn (?Till $till) => Order::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'till_id' => $till?->id]);
        $atCassa = $order(Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'area_id' => $cassa->id]));
        $atNoArea = $order(Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'area_id' => null]));
        $loose = $order(null);
        $allows = fn (Person $p, Order $order) => Gate::forUser($p)->allows('changePayment', $order);

        $this->assertSame(
            [[true, true, true], [true, false, true], [false, false, true], [false, false, false]],
            array_map(fn (Person $p) => [$allows($p, $atCassa), $allows($p, $atNoArea), $allows($p, $loose)],
                [$this->organizer, $cassaManager, $barManager, $nobody]),
        );
    }

    public function test_the_organization_turns_the_receipt_number_on()
    {
        $this->actingAs($this->organizer)->withSession(['current_event_id' => $this->event->id])->get('/cassa')
            ->assertInertia(fn ($page) => $page->where('externalReceipts', false));
        $this->actingAs($this->organizer)->get('/organization')
            ->assertInertia(fn ($page) => $page->where('organization.externalReceipts', false));

        $settings = ['name' => $this->tenant->name, 'notify_seat_freed' => true, 'notify_new_shifts' => true];
        $this->actingAs($this->organizer)->put('/organization', [...$settings, 'external_receipts' => true])->assertSessionHasNoErrors();

        $this->assertTrue($this->tenant->fresh()->setting('external_receipts'));
        $this->actingAs($this->organizer->fresh())->withSession(['current_event_id' => $this->event->id])->get('/cassa')
            ->assertInertia(fn ($page) => $page->where('externalReceipts', true));
        $this->actingAs($this->organizer->fresh())->get('/organization')
            ->assertInertia(fn ($page) => $page->where('organization.externalReceipts', true));

        // A form from before the switch existed leaves it as it is.
        $this->actingAs($this->organizer->fresh())->put('/organization', $settings)->assertSessionHasNoErrors();
        $this->assertTrue($this->tenant->fresh()->setting('external_receipts'));

        $this->actingAs($this->organizer->fresh())->put('/organization', [...$settings, 'external_receipts' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->tenant->fresh()->setting('external_receipts'));

        $this->actingAs($this->organizer->fresh())->put('/organization', [...$settings, 'external_receipts' => 'sì'])
            ->assertSessionHasErrors('external_receipts');
    }
}
