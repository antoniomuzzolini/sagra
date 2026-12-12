<?php

namespace App\Events;

use App\Models\Event;
use App\Support\Statement\StatementSection;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The statement of an event is being drawn up (ADR-006, D3): the core asks,
 * and each module with money in it adds its section, if it is enabled on
 * the event. The orders module adds the takings, the supplies module the
 * expenses; neither reads the other.
 *
 * Like EditionReplicated, the one hook this needs, not the module contract
 * of ADR-006 (D42).
 *
 * @see docs/review/03-roadmap.md step 4.6
 */
final class StatementRequested
{
    use Dispatchable;

    /** @var list<StatementSection> */
    private array $sections = [];

    public function __construct(public readonly Event $event) {}

    public function add(StatementSection $section): void
    {
        $this->sections[] = $section;
    }

    /**
     * @return list<StatementSection>
     */
    public function sections(): array
    {
        return $this->sections;
    }
}
