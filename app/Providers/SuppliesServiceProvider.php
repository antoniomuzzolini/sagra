<?php

namespace App\Providers;

use App\Enums\Module;
use App\Events\StatementRequested;
use App\Exceptions\DomainRuleException;
use App\Models\Event;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Policies\SupplierPolicy;
use App\Policies\SupplyAttachmentPolicy;
use App\Policies\SupplyPolicy;
use App\Support\Statement\Kind;
use App\Support\Statement\StatementLine;
use App\Support\Statement\StatementSection;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Where the supplies module hooks into the core (ADR-006): the core doesn't
 * know about supplies, the module listens to it.
 */
class SuppliesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Who may act on the module's records (ADR-005, step 9.2).
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(Supply::class, SupplyPolicy::class);
        Gate::policy(SupplyAttachment::class, SupplyAttachmentPolicy::class);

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

        Events::listen(StatementRequested::class, fn (StatementRequested $statement) => $this->addExpenses($statement));
    }

    /**
     * The expenses of the event's statement (step 4.6): a line per supply
     * with a cost, by date, the undated last. A supply without a cost, a
     * free loan or a gift, spent nothing: a note counts them.
     */
    private function addExpenses(StatementRequested $statement): void
    {
        if (! $statement->event->hasModule(Module::Supplies)) {
            return;
        }

        $supplies = Supply::query()->where('event_id', $statement->event->id)->with('supplier:id,name')->get()
            ->sortBy(fn (Supply $supply) => [$supply->acquired_on === null, $supply->acquired_on?->toDateString(), $supply->id]);
        [$costly, $free] = $supplies->partition(fn (Supply $supply) => (float) $supply->cost > 0);

        $lines = $costly->map(fn (Supply $supply) => new StatementLine(
            $supply->acquired_on?->toDateString(),
            $supply->description,
            implode(' · ', array_filter([$supply->type->label(), $supply->supplier?->name])),
            (int) round((float) $supply->cost * 100),
        ))->values()->all();

        $notes = [];
        if ($free->isNotEmpty()) {
            $notes[] = $free->count() === 1
                ? 'Una fornitura non ha un costo (un prestito o un regalo): non è tra le uscite.'
                : "{$free->count()} forniture non hanno un costo (prestiti o regali): non sono tra le uscite.";
        }

        $statement->add(new StatementSection(Kind::Expense, 'Uscite: forniture', $lines, $notes));
    }
}
