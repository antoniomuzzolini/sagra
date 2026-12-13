<?php

namespace App\Policies;

use App\Models\Person;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use Illuminate\Auth\Access\Response;

/**
 * An invoice or a receipt goes with its supply: who changes the supply
 * adds, downloads and removes its attachments.
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
final class SupplyAttachmentPolicy extends Policy
{
    public function create(Person $person, Supply $supply): Response
    {
        return $this->areaRecord($person, $supply, $supply->area_id);
    }

    public function view(Person $person, SupplyAttachment $attachment): Response
    {
        return $this->areaRecord($person, $attachment->supply, $attachment->supply->area_id);
    }

    public function delete(Person $person, SupplyAttachment $attachment): Response
    {
        return $this->areaRecord($person, $attachment->supply, $attachment->supply->area_id);
    }
}
