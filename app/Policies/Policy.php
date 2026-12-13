<?php

namespace App\Policies;

use App\Models\Person;
use App\Support\Access;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * What every Policy checks the same way (ADR-005): the record's
 * association, and the rule of the area. The answers come from the actor's
 * Access, so a Policy reads nothing the request hasn't read already.
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
abstract class Policy
{
    /**
     * Another association's record is not found, never forbidden. Every
     * Policy asks this first, also for records of no area, until step 10
     * scopes every query to the association (it goes in 10.2).
     */
    protected function ofAnotherAssociation(Person $person, Model $record): bool
    {
        return $record->tenant_id !== $person->tenant_id;
    }

    /**
     * The rule of the area: a record of an area is its responsabile's and
     * the organizer's; a record of no area, of the whole event, is the
     * organizer's.
     */
    protected function runsArea(Person $person, ?int $areaId): bool
    {
        $access = Access::forActor($person);

        return $areaId === null ? $access->isOrganizer() : $access->managesArea($areaId);
    }

    /**
     * A record of the association that belongs to an area: whoever doesn't
     * run it doesn't find it, as before the Policies (404).
     */
    protected function areaRecord(Person $person, Model $record, ?int $areaId): Response
    {
        return ! $this->ofAnotherAssociation($person, $record) && $this->runsArea($person, $areaId)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * A record of the association that only the organizer changes: another
     * association's is not found, the others are forbidden (403).
     */
    protected function organizerRecord(Person $person, Model $record): Response
    {
        if ($this->ofAnotherAssociation($person, $record)) {
            return Response::denyAsNotFound();
        }

        return Access::forActor($person)->isOrganizer() ? Response::allow() : Response::deny();
    }
}
