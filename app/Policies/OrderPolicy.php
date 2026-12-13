<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Support\Access;
use Illuminate\Auth\Access\Response;

/**
 * Selling and the payment of an order (step 1.1). Both are Actions
 * (RegisterOrder, ChangeOrderPayment), which ask these on entry (D23).
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
final class OrderPolicy extends Policy
{
    /**
     * Selling at $event: its association's organizer, or someone with a
     * role in it, as the point of sale lets in. There is no record yet, so
     * a refusal is a 403.
     */
    public function create(Person $person, Event $event): bool
    {
        $access = Access::forActor($person);

        return $event->tenant_id === $person->tenant_id
            && ($access->isOrganizer() || $access->hasRoleIn($event->id));
    }

    /**
     * Marking it paid or unpaid, or correcting its method. At a till, the
     * till's rule: its area's responsabile and the organizer, the organizer
     * only at a till of no area. With no till (an event without tills, or
     * older orders), the organizer and anyone with a role in its event.
     */
    public function changePayment(Person $person, Order $order): Response
    {
        if ($this->ofAnotherAssociation($person, $order)) {
            return Response::denyAsNotFound();
        }

        $access = Access::forActor($person);
        $till = $order->till;

        $allowed = $till === null
            ? $access->isOrganizer() || $access->hasRoleIn($order->event_id)
            : $this->runsArea($person, $till->area_id);

        return $allowed ? Response::allow() : Response::deny();
    }
}
