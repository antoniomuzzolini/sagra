<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\ShiftSignup;
use Illuminate\Auth\Access\Response;

/**
 * Moderating a signup (confirming, declining, removing it) is for whoever
 * runs the area of its shift, not for the volunteer who made it.
 *
 * @see docs/review/03-roadmap.md step 9.3
 */
final class ShiftSignupPolicy extends Policy
{
    public function update(Person $person, ShiftSignup $signup): Response
    {
        return $this->areaRecord($person, $signup, $signup->shift->area_id);
    }

    public function delete(Person $person, ShiftSignup $signup): Response
    {
        return $this->areaRecord($person, $signup, $signup->shift->area_id);
    }
}
