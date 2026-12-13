<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Supplier;
use App\Support\Access;
use Illuminate\Auth\Access\Response;

/**
 * The suppliers are the association's, shared by every area and edition:
 * any staff adds one, only the organizer changes or removes one (step 1.1).
 * A role whose edition closed only reads them (D27).
 *
 * @see docs/review/03-roadmap.md steps 9.2 and 9.4
 */
final class SupplierPolicy extends Policy
{
    /**
     * Adding one to the association's book: the organizer, or who runs an
     * area now.
     */
    public function create(Person $person): bool
    {
        $access = Access::forActor($person);

        return $access->isOrganizer() || $access->runsAnyArea();
    }

    public function update(Person $person, Supplier $supplier): Response
    {
        return $this->organizerRecord($person, $supplier);
    }

    public function delete(Person $person, Supplier $supplier): Response
    {
        return $this->organizerRecord($person, $supplier);
    }
}
