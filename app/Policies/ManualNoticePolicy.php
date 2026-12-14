<?php

namespace App\Policies;

use App\Models\ManualNotice;
use App\Models\Person;
use Illuminate\Auth\Access\Response;

/**
 * Marking an entry of the list "da avvisare" as done is for whoever runs
 * its area, the same who sees it in Gestione turni (ADR-009 B).
 *
 * @see docs/review/03-roadmap.md step 12
 */
final class ManualNoticePolicy extends Policy
{
    public function update(Person $person, ManualNotice $notice): Response
    {
        return $this->changeInArea($person, $notice->area_id);
    }
}
