<?php

namespace App\Providers;

use App\Enums\Module;
use App\Enums\PaymentMethod;
use App\Events\EditionReplicated;
use App\Events\StatementRequested;
use App\Exceptions\DomainRuleException;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Till;
use App\Policies\OrderItemPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ProductPolicy;
use App\Policies\TillPolicy;
use App\Support\Statement\Kind;
use App\Support\Statement\StatementLine;
use App\Support\Statement\StatementSection;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Where the orders module hooks into the core (ADR-006): the core doesn't
 * know about orders, the module listens to it.
 */
class OrdersServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Who may act on the module's records (ADR-005, step 9.2).
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(OrderItem::class, OrderItemPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Till::class, TillPolicy::class);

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
        Events::listen(StatementRequested::class, fn (StatementRequested $statement) => $this->addTakings($statement));
    }

    /**
     * The takings of the event's statement (step 4.6): the paid orders, a
     * line per serata and payment method. An order still to pay isn't
     * income yet: a note says how many there are, and how much.
     */
    private function addTakings(StatementRequested $statement): void
    {
        if (! $statement->event->hasModule(Module::Orders)) {
            return;
        }

        $orders = Order::query()->where('event_id', $statement->event->id)->get(['id', 'total', 'paid', 'payment_method', 'created_at']);
        $cents = fn (Order $order) => (int) round((float) $order->total * 100);
        [$paid, $unpaid] = $orders->partition(fn (Order $order) => $order->paid);

        // By serata, then in the order the till lists the methods.
        $methodOrder = array_flip(array_column(PaymentMethod::cases(), 'value'));
        $lines = [];
        foreach ($paid->groupBy(fn (Order $order) => $order->serata())->sortKeys() as $day => $ofDay) {
            $byMethod = $ofDay->groupBy('payment_method')->sortBy(fn ($group, string $method) => $methodOrder[$method] ?? PHP_INT_MAX);
            foreach ($byMethod as $method => $group) {
                $lines[] = new StatementLine($day, 'Incassi della cassa', PaymentMethod::tryFrom($method)?->label() ?? $method, $group->sum($cents));
            }
        }

        $notes = [];
        if ($unpaid->isNotEmpty()) {
            $amount = number_format($unpaid->sum($cents) / 100, 2, ',', '.');
            $notes[] = $unpaid->count() === 1
                ? "Un ordine è ancora da pagare, per {$amount} €: non è tra le entrate."
                : "{$unpaid->count()} ordini sono ancora da pagare, per {$amount} €: non sono tra le entrate.";
        }

        $statement->add(new StatementSection(Kind::Income, 'Entrate della cassa', $lines, $notes));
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
