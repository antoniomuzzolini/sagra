<?php

namespace App\Policies;

use App\Models\Area;
use App\Models\Person;
use Illuminate\Auth\Access\Response;

/**
 * An area: its shifts are run by whoever runs it (D19, D20); the area
 * itself (its name, its sub-areas, who runs it) is the organizer's setup.
 *
 * @see docs/review/03-roadmap.md steps 9.3 and 10.3
 */
final class AreaPolicy extends Policy
{
    /**
     * Creating its shifts, copying or deleting a whole day of them.
     */
    public function manageShifts(Person $person, Area $area): Response
    {
        return $this->changeInArea($person, $area->id);
    }

    /**
     * Its name and family, its sub-areas, its responsabili.
     */
    public function update(Person $person, Area $area): Response
    {
        return $this->organizer($person);
    }

    public function delete(Person $person, Area $area): Response
    {
        return $this->organizer($person);
    }
}
