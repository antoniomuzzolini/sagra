<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Supplier;
use Illuminate\Auth\Access\Response;

/**
 * The suppliers are the association's, shared by every area and edition:
 * any staff adds one, only the organizer changes or removes one (step 1.1).
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
final class SupplierPolicy extends Policy
{
    public function update(Person $person, Supplier $supplier): Response
    {
        return $this->organizerRecord($person, $supplier);
    }

    public function delete(Person $person, Supplier $supplier): Response
    {
        return $this->organizerRecord($person, $supplier);
    }
}
