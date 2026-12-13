<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Supply;
use Illuminate\Auth\Access\Response;

/**
 * Forniture (step 1.1): a supply of an area is its responsabile's and the
 * organizer's; an event-level supply, of no area, is the organizer's.
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
final class SupplyPolicy extends Policy
{
    /**
     * A supply in $areaId, or of the whole event (null). Validation keeps
     * the area to the current event; moving a supply asks this for its new
     * area too.
     */
    public function create(Person $person, ?int $areaId): Response
    {
        return $this->runsArea($person, $areaId) ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(Person $person, Supply $supply): Response
    {
        return $this->areaRecord($person, $supply, $supply->area_id);
    }

    public function delete(Person $person, Supply $supply): Response
    {
        return $this->areaRecord($person, $supply, $supply->area_id);
    }
}
