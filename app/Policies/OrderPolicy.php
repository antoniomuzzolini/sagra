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
 * A role works at the tills of its edition until 30 days after its last
 * day (D27).
 *
 * @see docs/review/03-roadmap.md steps 9.2 and 9.4
 */
final class OrderPolicy extends Policy
{
    /**
     * Selling at $event, and opening its till: its association's
     * organizer, or someone with a role in it while it is open. There is no
     * record yet, so a refusal is a 403.
     */
    public function create(Person $person, Event $event): bool
    {
        return $this->worksIn($person, $event);
    }

    /**
     * Marking it paid or unpaid, or correcting its method. At a till, the
     * till's rule: its area's responsabile and the organizer, the organizer
     * only at a till of no area. With no till (an event without tills, or
     * older orders), the organizer and anyone with a role in its event. A
     * role of an edition that closed changes none (D27).
     */
    public function changePayment(Person $person, Order $order): Response
    {
        if ($this->ofAnotherAssociation($person, $order)) {
            return Response::denyAsNotFound();
        }

        $till = $order->till;

        $allowed = $till === null
            ? Access::forActor($person)->worksIn($order->event_id)
            : $this->runsArea($person, $till->area_id);

        return $allowed ? Response::allow() : Response::deny();
    }
}
