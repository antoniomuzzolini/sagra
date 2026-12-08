<?php

namespace App\Providers;

use App\Events\EditionReplicated;
use App\Exceptions\DomainRuleException;
use App\Models\Event;
use App\Models\Order;
use App\Models\Product;
use App\Models\Till;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\ServiceProvider;

/**
 * Where the orders module hooks into the core (ADR-006): the core doesn't
 * know about orders, the module listens to it.
 */
class OrdersServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // An event's orders are its takings: an event that has some can't be
        // deleted (D33). The restricted foreign key is the last guard.
        Event::deleting(function (Event $event) {
            $orders = Order::query()->where('event_id', $event->id)->count();

            if ($orders > 0) {
                throw new DomainRuleException(sprintf(
                    'L\'evento «%s» ha già %s, cioè un incasso: per questo non si può eliminare.',
                    $event->name,
                    $orders === 1 ? 'un ordine' : "{$orders} ordini",
                ));
            }
        });

        Events::listen(EditionReplicated::class, fn (EditionReplicated $replicated) => $this->replicateListinoAndTills($replicated));
    }

    /**
     * The new edition gets the listino and the tills (step 5.4): each
     * product with its price, its state and the area and sub-area that
     * prepare it, each till with its area and its menu, all pointing at
     * the new edition's copies. The orders stay behind.
     */
    private function replicateListinoAndTills(EditionReplicated $replicated): void
    {
        $products = [];

        foreach (Product::query()->where('event_id', $replicated->source->id)->orderBy('id')->get() as $product) {
            $products[$product->id] = Product::create([
                'tenant_id' => $replicated->copy->tenant_id,
                'event_id' => $replicated->copy->id,
                'area_id' => $replicated->areas[$product->area_id] ?? null,
                'sub_area_id' => $replicated->subAreas[$product->sub_area_id] ?? null,
                'name' => $product->name,
                'price' => $product->price,
                'active' => $product->active,
            ])->id;
        }

        $tills = Till::query()->where('event_id', $replicated->source->id)->with('products')->orderBy('id')->get();

        foreach ($tills as $till) {
            Till::create([
                'tenant_id' => $replicated->copy->tenant_id,
                'event_id' => $replicated->copy->id,
                'area_id' => $replicated->areas[$till->area_id] ?? null,
                'name' => $till->name,
            ])->products()->attach($till->products->map(fn (Product $product) => $products[$product->id]));
        }
    }
}
