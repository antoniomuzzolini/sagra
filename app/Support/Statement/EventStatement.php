<?php

namespace App\Support\Statement;

use App\Events\StatementRequested;
use App\Models\Event;

/**
 * An event's statement (rendiconto, step 4.6): what came in, what went out,
 * and the balance. What it holds comes from the modules, on
 * StatementRequested: income first, then expenses. Not a fiscal document
 * (D32): it is what committees, parishes and third-sector bodies attach to
 * the account of a public fundraiser.
 */
final class EventStatement
{
    /**
     * @param  list<StatementSection>  $sections
     */
    private function __construct(
        public readonly Event $event,
        public readonly array $sections,
    ) {}

    public static function for(Event $event): self
    {
        $request = new StatementRequested($event);
        event($request);

        $sections = $request->sections();
        // Income before expenses; within a side, as the modules added them.
        usort($sections, fn (StatementSection $a, StatementSection $b) => ($a->kind === Kind::Expense) <=> ($b->kind === Kind::Expense));

        return new self($event, $sections);
    }

    public function incomeCents(): int
    {
        return $this->sum(Kind::Income);
    }

    public function expenseCents(): int
    {
        return $this->sum(Kind::Expense);
    }

    public function balanceCents(): int
    {
        return $this->incomeCents() - $this->expenseCents();
    }

    private function sum(Kind $kind): int
    {
        $total = 0;
        foreach ($this->sections as $section) {
            if ($section->kind === $kind) {
                $total += $section->cents();
            }
        }

        return $total;
    }
}
