<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Till;
use Illuminate\Auth\Access\Response;

/**
 * A till is configured by the responsabile of its area; a till of no area
 * is the organizer's (step 1.1). Selling at it is the order's question.
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
final class TillPolicy extends Policy
{
    /**
     * A till in $areaId, or of the whole event (null). Moving a till to
     * another area hands it over: it asks this for the new area too.
     */
    public function create(Person $person, ?int $areaId): Response
    {
        return $this->runsArea($person, $areaId) ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * Its name, its area, its menu.
     */
    public function update(Person $person, Till $till): Response
    {
        return $this->areaRecord($person, $till, $till->area_id);
    }

    public function delete(Person $person, Till $till): Response
    {
        return $this->areaRecord($person, $till, $till->area_id);
    }
}
