<?php

namespace App\Support\Statement;

/**
 * One line of a statement: a day's takings by one method, one expense.
 * Money in cents, so the totals add up to the cent.
 */
final class StatementLine
{
    /**
     * @param  string|null  $date  the day, as Y-m-d; null when unknown
     * @param  string  $item  what it is
     * @param  string|null  $detail  how it was paid, what kind of expense, from whom
     */
    public function __construct(
        public readonly ?string $date,
        public readonly string $item,
        public readonly ?string $detail,
        public readonly int $cents,
    ) {}
}
