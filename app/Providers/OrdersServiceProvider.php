<?php

namespace App\Providers;

use App\Exceptions\DomainRuleException;
use App\Models\Event;
use App\Models\Order;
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
    }
}
