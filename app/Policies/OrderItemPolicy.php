<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\OrderItem;
use App\Models\Person;
use Illuminate\Auth\Access\Response;

/**
 * Comande: a line is advanced by whoever runs its area. A line of no area
 * (a product with no kitchen) never reaches a kitchen screen, so nobody
 * advances it, not even the organizer.
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
final class OrderItemPolicy extends Policy
{
    /**
     * The kitchen screen of $event: who works in it (D27), like its tills.
     */
    public function viewAny(Person $person, Event $event): bool
    {
        return $this->worksIn($person, $event);
    }

    public function update(Person $person, OrderItem $item): Response
    {
        return $item->area_id === null
            ? Response::denyAsNotFound()
            : $this->areaRecord($person, $item, $item->area_id);
    }
}
