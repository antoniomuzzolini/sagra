<?php

namespace Tests\Feature\Concurrency;

use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\ConcurrencyTestCase;

/**
 * The same carts sent by four tills at once (ADR-008, ADR-012): a till that
 * retries while the first request is still running. Each child holds its
 * transaction open for a moment after the order is in, while the others
 * wait for the event's counter. Once it commits, the next one checks the
 * cart's id again under the lock and gets the first one's order instead of
 * a 500 or a second order.
 *
 * @see docs/review/03-roadmap.md steps 4.1 and 4.2
 */
#[Group('pgsql')]
class OrderIdempotencyRaceTest extends ConcurrencyTestCase
{
    public function test_four_tills_sending_the_same_25_carts_make_25_orders()
    {
        $tenant = Tenant::factory()->create();
        $organizer = Person::factory()->organizer()->for($tenant)->create();
        $event = Event::factory()->for($tenant)->create();
        $panino = Product::factory()->for($event)->create(['tenant_id' => $tenant->id, 'price' => 3.50]);
        $birra = Product::factory()->for($event)->create(['tenant_id' => $tenant->id, 'price' => 4.00]);

        // Cart $i: one panino and $i + 1 beers, so an order shows whose lines it has.
        $carts = array_map(fn () => (string) Str::uuid(), range(0, 24));

        $results = $this->inParallel(4, function () use ($organizer, $event, $panino, $birra, $carts) {
            Order::created(fn () => usleep(50_000));

            $answers = [];
            foreach ($carts as $i => $uuid) {
                $response = $this->actingAs($organizer)
                    ->withSession(['current_event_id' => $event->id])
                    ->post('/orders', [
                        'client_uuid' => $uuid,
                        'items' => [
                            ['product_id' => $panino->id, 'quantity' => 1],
                            ['product_id' => $birra->id, 'quantity' => $i + 1],
                        ],
                    ]);

                $errors = $this->app['session.store']->get('errors');
                $answers[] = $response->getStatusCode().($errors?->any() ? ' '.$errors->first() : '');
            }

            return $answers;
        }, timeout: 120);

        $this->assertSame(array_fill(0, 4, array_fill(0, 25, '302')), $results);

        $orders = Order::query()->with('items')->get()->keyBy('client_uuid');
        $this->assertSame(25, Order::count());
        $this->assertEqualsCanonicalizing(range(1, 25), $orders->pluck('number')->all());

        foreach ($carts as $i => $uuid) {
            $order = $orders[$uuid];
            $this->assertSame(
                [[$panino->id, 1], [$birra->id, $i + 1]],
                $order->items->sortBy('id')->map(fn ($item) => [$item->product_id, $item->quantity])->values()->all(),
                "cart {$i} has the lines of one sale",
            );
            $this->assertSame(number_format(3.50 + 4 * ($i + 1), 2, '.', ''), $order->total);
        }
    }
}
