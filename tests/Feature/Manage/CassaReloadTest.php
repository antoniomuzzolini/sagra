<?php

namespace Tests\Feature\Manage;

use App\Enums\Role;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * What the till costs the server (ADR-008): after a sale the page reloads
 * only the orders, and nothing on it costs a query per till.
 *
 * @see docs/review/03-roadmap.md step 4.3
 */
class CassaReloadTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Event $event;

    private Area $bar;

    private Person $manager;

    private Product $birra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->event = Event::factory()->for($this->tenant)->create();
        $this->bar = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Bar']);
        // The responsabile of the bar, who runs its till.
        $this->manager = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id, 'person_id' => $this->manager->id,
            'event_id' => $this->event->id, 'area_id' => $this->bar->id, 'role' => Role::AreaManager,
        ]);
        $this->birra = Product::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => 'Birra', 'price' => 4]);

        // The page's till, first by name, with three sales.
        $this->till('A Bar', $this->bar);
        foreach ([1, 2, 3] as $quantity) {
            $this->sell($quantity);
        }
    }

    public function test_reloading_the_orders_sends_only_the_orders()
    {
        $props = null;
        $this->queries(function () use (&$props) {
            $props = $this->reloadOrders()->assertOk()->json('props');
        });

        $this->assertEqualsCanonicalizing(['errors', 'orders'], array_keys($props));
        // Nor does it compute the rest: no listino, menus, areas or products.
        $read = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $sql) => preg_match('/\b(products|product_till|areas|sub_areas)\b/', str_replace('"', '', $sql)));
        $this->assertSame([], $read->values()->all());
        $this->assertSame([3, 2, 1], array_column($props['orders'], 'number'));
        $this->assertSame([true, true, true], array_column($props['orders'], 'canChangePayment'));
    }

    public function test_reloading_the_orders_costs_the_same_with_1_and_10_tills_and_less_than_the_page()
    {
        $withOne = $this->queries(fn () => $this->reloadOrders()->assertOk());
        $this->nineMoreTills();
        $withTen = $this->queries(fn () => $this->reloadOrders()->assertOk());
        $page = $this->queries(fn () => $this->page()->assertOk());

        $this->assertSame($withOne, $withTen);
        $this->assertLessThan($page, $withTen);
    }

    public function test_reloading_the_orders_costs_the_same_with_3_and_30_orders()
    {
        $withThree = $this->queries(fn () => $this->reloadOrders()->assertOk());
        foreach (range(4, 30) as $quantity) {
            $this->sell($quantity);
        }
        $response = null;
        $withThirty = $this->queries(function () use (&$response) {
            $response = $this->reloadOrders()->assertOk();
        });

        $this->assertSame($withThree, $withThirty);
        $this->assertCount(30, $response->json('props.orders'));
    }

    public function test_the_page_costs_the_same_with_1_and_10_tills()
    {
        $withOne = $this->queries(fn () => $this->page()->assertOk());
        $this->nineMoreTills();
        $response = null;
        $withTen = $this->queries(function () use (&$response) {
            $response = $this->page()->assertOk();
        });

        $this->assertSame($withOne, $withTen);
        // The menus and who configures each till are still there.
        $tills = collect($response->viewData('page')['props']['tills'])->keyBy('name');
        $this->assertCount(10, $tills);
        $this->assertSame([$this->birra->id], $tills['B1']['productIds']);
        $this->assertTrue($tills['B1']['canManage']);
        $this->assertFalse($tills['B2']['canManage']);
    }

    /**
     * Step 9.1: the page measured 30 queries after step 4.3, five of them on
     * `events` to work out the same current event again. With the request's
     * Access it reads the events once, and stays within 30 - 4.
     */
    public function test_the_page_reads_the_events_once_and_stays_within_26_queries()
    {
        foreach ([1, 10] as $tills) {
            if ($tills === 10) {
                $this->nineMoreTills();
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page()->assertOk();
            DB::disableQueryLog();
            $log = collect(DB::getQueryLog())->pluck('query');

            $this->assertLessThanOrEqual(26, $log->count(), "with {$tills} tills");
            $this->assertCount(1, $log->filter(fn (string $sql) => preg_match('/from [`"]?events[`"]?\b/', $sql)), "with {$tills} tills");
        }
    }

    private function till(string $name, ?Area $area): Till
    {
        $till = Till::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'name' => $name, 'area_id' => $area?->id]);
        $till->products()->sync([$this->birra->id]);

        return $till;
    }

    /**
     * Nine more tills after the page's, each with its menu: odd ones at the
     * bar, even ones at an area of their own.
     */
    private function nineMoreTills(): void
    {
        foreach (range(1, 9) as $i) {
            $area = $i % 2 === 1 ? $this->bar : Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
            $till = $this->till("B{$i}", $area);
            Order::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id, 'till_id' => $till->id, 'number' => 100 + $i]);
        }
    }

    private function sell(int $quantity): void
    {
        $this->actingAs($this->manager)->withSession(['current_event_id' => $this->event->id])
            ->post('/orders', ['items' => [['product_id' => $this->birra->id, 'quantity' => $quantity]]])
            ->assertSessionHasNoErrors();
    }

    /**
     * Each request with the manager as loaded from the database, as a real
     * request has it: no relation left loaded by the previous one.
     */
    private function page(): TestResponse
    {
        return $this->actingAs($this->manager->fresh())->withSession(['current_event_id' => $this->event->id])->get('/cassa');
    }

    /**
     * The request the till makes after a sale: a partial reload of `orders`.
     */
    private function reloadOrders(): TestResponse
    {
        return $this->actingAs($this->manager->fresh())->withSession(['current_event_id' => $this->event->id])->get('/cassa', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
            'X-Inertia-Partial-Component' => 'Manage/Cassa',
            'X-Inertia-Partial-Data' => 'orders',
        ]);
    }

    private function queries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
