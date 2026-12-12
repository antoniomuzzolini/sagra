<?php

namespace Tests\Feature\Concurrency;

use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\Product;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\ConcurrencyTestCase;

/**
 * Tills selling at once (ADR-008, ADR-012, D29): at the pilot sagra two
 * tills sell together. Each sale locks its event's counter, so none draws a
 * number another one is about to take, and none fails on the unique index
 * of the numbers. Each child holds the moment between the number and the
 * insert open a little: without the lock, that is where two sales meet.
 *
 * @see docs/review/03-roadmap.md step 4.2
 */
#[Group('pgsql')]
class OrderNumberRaceTest extends ConcurrencyTestCase
{
    private Person $organizer;

    private Event $event;

    private Product $panino;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($tenant)->create();
        $this->event = Event::factory()->for($tenant)->create();
        $this->panino = Product::factory()->for($this->event)->create(['tenant_id' => $tenant->id, 'price' => 3.50]);
    }

    /**
     * Sells one panino with the cart's id, and says how it went: the status,
     * and the first error if the till got one.
     */
    private function sell(string $uuid): string
    {
        $response = $this->actingAs($this->organizer)
            ->withSession(['current_event_id' => $this->event->id])
            ->post('/orders', ['client_uuid' => $uuid, 'items' => [['product_id' => $this->panino->id, 'quantity' => 1]]]);

        $errors = $this->app['session.store']->get('errors');

        return $response->getStatusCode().($errors?->any() ? ' '.$errors->first() : '');
    }

    private function lastNumber(): ?int
    {
        $value = DB::table('event_order_counters')->where('event_id', $this->event->id)->value('last_number');

        return $value === null ? null : (int) $value;
    }

    public function test_four_tills_selling_25_carts_each_lose_no_sale()
    {
        $carts = array_map(fn () => (string) Str::uuid(), range(0, 99));

        $results = $this->inParallel(4, function (int $till) use ($carts) {
            Order::creating(fn () => usleep(20_000));

            return array_map(fn (string $uuid) => $this->sell($uuid), array_slice($carts, $till * 25, 25));
        }, timeout: 120);

        $this->assertSame(array_fill(0, 4, array_fill(0, 25, '302')), $results);
        $this->assertSame(100, Order::count());
        $this->assertEqualsCanonicalizing($carts, Order::query()->pluck('client_uuid')->all());
        $this->assertSame(range(1, 100), Order::query()->orderBy('number')->pluck('number')->all());
        $this->assertSame(100, $this->lastNumber());
    }

    public function test_the_first_sales_of_an_event_at_the_same_moment_all_go_through()
    {
        $this->assertNull($this->lastNumber());
        $carts = array_map(fn () => (string) Str::uuid(), range(0, 7));

        $results = $this->inParallel(8, function (int $till) use ($carts) {
            Order::creating(fn () => usleep(20_000));

            return $this->sell($carts[$till]);
        });

        $this->assertSame(array_fill(0, 8, '302'), $results);
        $this->assertSame(range(1, 8), Order::query()->orderBy('number')->pluck('number')->all());
        $this->assertSame(8, $this->lastNumber());
    }

    public function test_the_same_cart_sent_again_while_the_first_is_running_takes_no_number()
    {
        $cart = (string) Str::uuid();

        $results = $this->inParallel(2, function (int $till) use ($cart) {
            if ($till === 0) {
                // The first sale holds its transaction open with its order in.
                Order::created(fn () => usleep(300_000));

                return [null, $this->sell($cart)];
            }

            // The retry leaves while the first one is still running: its
            // order isn't there yet.
            usleep(100_000);
            $seen = Order::count();

            return [$seen, $this->sell($cart)];
        });

        $this->assertSame([[null, '302'], [0, '302']], $results);
        $this->assertSame(1, Order::query()->sole()->number);
        $this->assertSame(1, $this->lastNumber());

        $this->sell((string) Str::uuid());

        $this->assertSame([1, 2], Order::query()->orderBy('number')->pluck('number')->all());
    }
}
