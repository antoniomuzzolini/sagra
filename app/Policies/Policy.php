<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\Person;
use App\Support\Access;
use Illuminate\Auth\Access\Response;

/**
 * What every Policy checks the same way (ADR-005): the rule of the area and
 * the organizer's records. The answers come from the actor's Access, so a
 * Policy reads nothing the request hasn't read already.
 *
 * Every record a Policy decides on is scoped to the association, the
 * modules' since step 10.2 and the core's since step 10.3: one of another
 * association is never found, so no Policy asks. The actor's Access is of
 * their own association, whatever the context.
 *
 * A role works in its edition until 30 days after its last day, then only
 * reads it (D27): its records stay in sight, and changing them is
 * forbidden (403), not "not found".
 *
 * @see docs/review/03-roadmap.md steps 9.2, 9.4, 10.2 and 10.3
 */
abstract class Policy
{
    /**
     * The rule of the area: a record of an area is its responsabile's and
     * the organizer's; a record of no area, of the whole event, is the
     * organizer's. The responsabile's while their edition is open (D27).
     */
    protected function runsArea(Person $person, ?int $areaId): bool
    {
        $access = Access::forActor($person);

        return $areaId === null ? $access->isOrganizer() : $access->runsArea($areaId);
    }

    /**
     * Changing a record of $areaId, or adding one: who runs the area may;
     * who had a role on it, in an edition now closed, reads it and may not
     * (403, D27); for anyone else it isn't there (404).
     */
    protected function changeInArea(Person $person, ?int $areaId): Response
    {
        if ($this->runsArea($person, $areaId)) {
            return Response::allow();
        }

        return $areaId !== null && Access::forActor($person)->managesArea($areaId)
            ? Response::deny()
            : Response::denyAsNotFound();
    }

    /**
     * Reading a record of $areaId: who changes it, and who had a role on it
     * in an edition that closed (D27). The others don't find it (404).
     */
    protected function readInArea(Person $person, ?int $areaId): Response
    {
        $access = Access::forActor($person);
        $reads = $areaId === null ? $access->isOrganizer() : $access->managesArea($areaId);

        return $reads ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Working in $event, not only reading it (D27): its association's
     * organizer, or a role in it while the edition is open. Selling at its
     * tills and its kitchen screen are theirs.
     */
    protected function worksIn(Person $person, Event $event): bool
    {
        return Access::forActor($person)->worksIn($event->id);
    }

    /**
     * What only the organizer changes: the others are forbidden (403).
     */
    protected function organizer(Person $person): Response
    {
        return Access::forActor($person)->isOrganizer() ? Response::allow() : Response::deny();
    }
}
