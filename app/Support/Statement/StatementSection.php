<?php

namespace App\Support\Statement;

/**
 * What one module adds to the statement: its income, or its expenses, as
 * lines, plus notes on what it left out and why.
 */
final class StatementSection
{
    /**
     * @param  list<StatementLine>  $lines
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly Kind $kind,
        public readonly string $title,
        public readonly array $lines,
        public readonly array $notes = [],
    ) {}

    public function cents(): int
    {
        return array_sum(array_map(fn (StatementLine $line) => $line->cents, $this->lines));
    }
}
