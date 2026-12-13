<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Shift;
use Illuminate\Auth\Access\Response;

/**
 * A shift is run by whoever runs its area (D19, D20). Anyone of the
 * association may offer to work it: the shifts are on show to all (D18).
 *
 * @see docs/review/03-roadmap.md step 9.3
 */
final class ShiftPolicy extends Policy
{
    public function update(Person $person, Shift $shift): Response
    {
        return $this->areaRecord($person, $shift, $shift->area_id);
    }

    public function delete(Person $person, Shift $shift): Response
    {
        return $this->areaRecord($person, $shift, $shift->area_id);
    }

    /**
     * Putting someone on it ("ti metto io"). Who may also confirms their
     * own availability on the spot.
     */
    public function assign(Person $person, Shift $shift): Response
    {
        return $this->areaRecord($person, $shift, $shift->area_id);
    }

    /**
     * The volunteer's own steps: offering, withdrawing, asking for a
     * substitute and taking it back.
     */
    public function signUp(Person $person, Shift $shift): Response
    {
        return $this->ofAnotherAssociation($person, $shift) ? Response::denyAsNotFound() : Response::allow();
    }
}
