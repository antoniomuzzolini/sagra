<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Product;
use Illuminate\Auth\Access\Response;

/**
 * The listino is the organizer's setup: the routes are behind `organizer`
 * already, and the Policy says it of the record too.
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
final class ProductPolicy extends Policy
{
    public function update(Person $person, Product $product): Response
    {
        return $this->organizerRecord($person, $product);
    }

    public function delete(Person $person, Product $product): Response
    {
        return $this->organizerRecord($person, $product);
    }
}
