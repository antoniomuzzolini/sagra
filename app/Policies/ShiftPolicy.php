<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Shift;
use Illuminate\Auth\Access\Response;

/**
 * A shift is run by whoever runs its area (D19, D20). Anyone of the
 * association may offer to work it: the shifts are on show to all (D18).
 *
 * @see docs/review/03-roadmap.md steps 9.3 and 10.3
 */
final class ShiftPolicy extends Policy
{
    public function update(Person $person, Shift $shift): Response
    {
        return $this->changeInArea($person, $shift->area_id);
    }

    public function delete(Person $person, Shift $shift): Response
    {
        return $this->changeInArea($person, $shift->area_id);
    }

    /**
     * Putting someone on it ("ti metto io"). Who may also confirms their
     * own availability on the spot.
     */
    public function assign(Person $person, Shift $shift): Response
    {
        return $this->changeInArea($person, $shift->area_id);
    }

    /**
     * The volunteer's own steps: offering, withdrawing, asking for a
     * substitute and taking it back. Anyone who finds the shift may: a
     * shift of another association is never found (step 10.3).
     */
    public function signUp(Person $person, Shift $shift): Response
    {
        return Response::allow();
    }
}
