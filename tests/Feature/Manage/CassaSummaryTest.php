<?php

namespace Tests\Feature\Manage;

use App\Http\Controllers\OrderSummaryController;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderPaymentChange;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * What each till took, serata by serata (D29): the organizer's page.
 *
 * @see docs/review/03-roadmap.md step 4.4
 */
class CassaSummaryTest extends TestCase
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

    private function order(?Till $till, string $at, string $total, bool $paid = true, string $method = 'cash', int $changes = 0): Order
    {
        // Numbered as created: SQLite reads them in the order of the
        // (event_id, number) index, PostgreSQL in the order of insertion.
        $order = Order::factory()->for($this->event)->create([
            'number' => Order::count() + 1,
            'tenant_id' => $this->tenant->id, 'till_id' => $till?->id, 'created_at' => $at,
            'total' => $total, 'paid' => $paid, 'payment_method' => $method,
        ]);
        for ($i = 0; $i < $changes; $i++) {
            OrderPaymentChange::create(['tenant_id' => $this->tenant->id, 'order_id' => $order->id, 'paid' => $paid, 'payment_method' => $method]);
        }

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function figures(int $orders, string $paid, string $unpaid, string $cash, string $card, string $mixed, int $changes): array
    {
        return ['orders' => $orders, 'paid' => $paid, 'unpaid' => $unpaid, 'byMethod' => ['cash' => $cash, 'card' => $card, 'mixed' => $mixed], 'changes' => $changes];
    }

    private function summary(): array
    {
        return $this->actingAs($this->organizer)->withSession(['current_event_id' => $this->event->id])->get('/cassa/riepilogo')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Manage/CassaSummary'))
            ->viewData('page')['props'];
    }

    public function test_it_adds_up_per_serata_per_till_and_per_method()
    {
        $bar = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Bar']);
        $cucina = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina']);

        // Saturday first in the table, so the serate are put in order.
        $this->order($bar, '2027-06-05 05:00:00', '2.50', method: 'card');
        // Friday: the small hours, until 04:59, are still Friday's serata.
        $this->order($cucina, '2027-06-04 19:30:00', '12.10');
        $this->order($cucina, '2027-06-04 20:00:00', '8.20', method: 'card', changes: 1);
        $this->order($bar, '2027-06-04 21:00:00', '0.10', method: 'mixed');
        $this->order($bar, '2027-06-05 00:30:00', '0.20');
        $this->order($bar, '2027-06-05 04:59:00', '5.00', paid: false, changes: 2);
        $this->order(null, '2027-06-04 22:00:00', '3.00');
        // Saturday, from 05:00.
        $this->order($cucina, '2027-06-05 20:00:00', '7.00', paid: false);
        // Another event of the association: not in this one's summary.
        Order::factory()->for(Event::factory()->for($this->tenant))->create(['tenant_id' => $this->tenant->id, 'created_at' => '2027-06-04 20:00:00', 'total' => '99.00']);

        $props = $this->summary();

        $this->assertSame(['id' => $this->event->id, 'name' => $this->event->name], $props['event']);
        $this->assertSame([['value' => 'cash', 'label' => 'Contanti'], ['value' => 'card', 'label' => 'Carta'], ['value' => 'mixed', 'label' => 'Misto']], $props['methods']);
        $this->assertSame([
            [
                'date' => '2027-06-04',
                'tills' => [
                    ['tillId' => $bar->id, 'till' => 'Bar', ...$this->figures(3, '0.30', '5.00', '0.20', '0.00', '0.10', 2)],
                    ['tillId' => $cucina->id, 'till' => 'Cucina', ...$this->figures(2, '20.30', '0.00', '12.10', '8.20', '0.00', 1)],
                    ['tillId' => null, 'till' => null, ...$this->figures(1, '3.00', '0.00', '3.00', '0.00', '0.00', 0)],
                ],
                'total' => $this->figures(6, '23.60', '5.00', '15.30', '8.20', '0.10', 3),
            ],
            [
                'date' => '2027-06-05',
                'tills' => [
                    ['tillId' => $bar->id, 'till' => 'Bar', ...$this->figures(1, '2.50', '0.00', '0.00', '2.50', '0.00', 0)],
                    ['tillId' => $cucina->id, 'till' => 'Cucina', ...$this->figures(1, '0.00', '7.00', '0.00', '0.00', '0.00', 0)],
                ],
                'total' => $this->figures(2, '2.50', '7.00', '0.00', '2.50', '0.00', 0),
            ],
        ], $props['serate']);
        $this->assertSame($this->figures(8, '26.10', '12.00', '15.30', '10.70', '0.10', 3), $props['total']);
    }

    public function test_an_event_without_orders_has_an_empty_summary()
    {
        $props = $this->summary();

        $this->assertSame([], $props['serate']);
        $this->assertSame($this->figures(0, '0.00', '0.00', '0.00', '0.00', '0.00', 0), $props['total']);
    }

    public function test_an_organizer_without_events_sees_no_event()
    {
        $organizer = Person::factory()->organizer()->for(Tenant::factory())->create();

        $this->actingAs($organizer)->get('/cassa/riepilogo')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('event', null)->where('serate', []));
    }

    public function test_the_serata_ends_at_five_in_the_morning()
    {
        $this->assertSame(
            ['2027-06-04', '2027-06-04', '2027-06-04', '2027-06-05'],
            array_map(fn (string $at) => OrderSummaryController::serata(Carbon::parse($at)),
                ['2027-06-04 05:00:00', '2027-06-04 23:59:59', '2027-06-05 04:59:59', '2027-06-05 05:00:00']),
        );
    }
}
