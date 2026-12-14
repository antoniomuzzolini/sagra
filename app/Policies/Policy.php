<?php

namespace App\Policies;

use App\Models\Event;
use App\Models\Person;
use App\Support\Access;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * What every Policy checks the same way (ADR-005): the record's
 * association, and the rule of the area. The answers come from the actor's
 * Access, so a Policy reads nothing the request hasn't read already.
 *
 * The module records are scoped to the association since step 10.2: one of
 * another association is never found, so their Policies don't ask. The core
 * ones still do, until step 10.3.
 *
 * A role works in its edition until 30 days after its last day, then only
 * reads it (D27): its records stay in sight, and changing them is
 * forbidden (403), not "not found".
 *
 * @see docs/review/03-roadmap.md steps 9.2, 9.4 and 10.2
 */
abstract class Policy
{
    /**
     * Another association's record is not found, never forbidden. The core
     * Policies ask this first, also for records of no area, until step 10.3
     * scopes their models to the association.
     */
    protected function ofAnotherAssociation(Person $person, Model $record): bool
    {
        return $record->tenant_id !== $person->tenant_id;
    }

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
     * Changing a core record that belongs to an area: whoever doesn't see it
     * doesn't find it, as before the Policies (404).
     */
    protected function areaRecord(Person $person, Model $record, ?int $areaId): Response
    {
        return $this->ofAnotherAssociation($person, $record)
            ? Response::denyAsNotFound()
            : $this->changeInArea($person, $areaId);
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
        return $event->tenant_id === $person->tenant_id && Access::forActor($person)->worksIn($event->id);
    }

    /**
     * A core record that only the organizer changes: another association's
     * is not found, the others are forbidden (403).
     */
    protected function organizerRecord(Person $person, Model $record): Response
    {
        return $this->ofAnotherAssociation($person, $record)
            ? Response::denyAsNotFound()
            : $this->organizer($person);
    }

    /**
     * What only the organizer changes: the others are forbidden (403).
     */
    protected function organizer(Person $person): Response
    {
        return Access::forActor($person)->isOrganizer() ? Response::allow() : Response::deny();
    }
}
