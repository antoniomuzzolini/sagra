<?php

namespace App\Providers;

use App\Exceptions\DomainRuleException;
use App\Models\Event;
use App\Models\Supply;
use Illuminate\Support\ServiceProvider;

/**
 * Where the supplies module hooks into the core (ADR-006): the core doesn't
 * know about supplies, the module listens to it.
 */
class SuppliesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // An event's supplies are its expenses, with their invoices: an event
        // that has some can't be deleted (D33). The restricted foreign key is
        // the last guard. Attachments belong to a supply, so they count here.
        Event::deleting(function (Event $event) {
            $supplies = Supply::query()->where('event_id', $event->id)->count();

            if ($supplies > 0) {
                throw new DomainRuleException(sprintf(
                    'L\'evento «%s» ha già %s: per questo non si può eliminare.',
                    $event->name,
                    $supplies === 1 ? 'una fornitura, cioè una spesa' : "{$supplies} forniture, cioè delle spese",
                ));
            }
        });
    }
}
