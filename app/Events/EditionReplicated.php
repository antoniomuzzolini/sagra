<?php

namespace App\Events;

use App\Models\Event;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An edition was copied into a new one (ADR-007, ADR-006): the core has
 * copied phases, areas, sub-areas, managers and shifts, and tells the
 * modules which new area and sub-area stands for which old one, so they
 * copy their own records. Dispatched inside the copy's transaction: a
 * listener that throws undoes the whole copy.
 *
 * The full module contract of ADR-006 stays deferred (D42): this is the
 * one hook replication needs.
 *
 * @see docs/review/03-roadmap.md step 5.4
 */
final class EditionReplicated
{
    use Dispatchable;

    /**
     * @param  array<int, int>  $areas  old area id => new area id
     * @param  array<int, int>  $subAreas  old sub-area id => new sub-area id
     */
    public function __construct(
        public readonly Event $source,
        public readonly Event $copy,
        public readonly array $areas,
        public readonly array $subAreas,
    ) {}
}
