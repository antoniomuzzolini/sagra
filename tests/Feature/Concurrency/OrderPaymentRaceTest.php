<?php

namespace Tests\Feature\Concurrency;

use App\Models\Event;
use App\Models\Order;
use App\Models\OrderPaymentChange;
use App\Models\Person;
use App\Models\Tenant;
use PHPUnit\Framework\Attributes\Group;
use Tests\ConcurrencyTestCase;

/**
 * Four cashiers marking the same orders unpaid at once (D29): a badge
 * tapped on two tablets, or twice on one. Each child waits a moment between
 * reading the order and writing it, so without the row lock they would all
 * read "paid" and each record a change. With it, the first one changes the
 * order and the others find it already unpaid: one change per order.
 *
 * @see docs/review/03-roadmap.md step 4.4
 */
#[Group('pgsql')]
class OrderPaymentRaceTest extends ConcurrencyTestCase
{
    public function test_four_cashiers_marking_the_same_20_orders_record_one_change_each()
    {
        $tenant = Tenant::factory()->create();
        $organizer = Person::factory()->organizer()->for($tenant)->create();
        $event = Event::factory()->for($tenant)->create();
        $orders = Order::factory()->count(20)->for($event)->create(['tenant_id' => $tenant->id, 'paid' => true, 'paid_by' => $organizer->id]);

        $results = $this->inParallel(4, function () use ($organizer, $orders) {
            Order::updating(fn () => usleep(50_000));

            $answers = [];
            foreach ($orders as $order) {
                $response = $this->actingAs($organizer)->put("/orders/{$order->id}", ['paid' => false]);

                $errors = $this->app['session.store']->get('errors');
                $answers[] = $response->getStatusCode().($errors?->any() ? ' '.$errors->first() : '');
            }

            return $answers;
        }, timeout: 120);

        $this->assertSame(array_fill(0, 4, array_fill(0, 20, '302')), $results);
        $this->assertSame(0, Order::where('paid', true)->count());
        $this->assertSame(
            array_fill_keys($orders->pluck('id')->all(), 1),
            OrderPaymentChange::query()->selectRaw('order_id, count(*) as n')->groupBy('order_id')->orderBy('order_id')->pluck('n', 'order_id')->map(fn ($n) => (int) $n)->all(),
        );
    }
}
