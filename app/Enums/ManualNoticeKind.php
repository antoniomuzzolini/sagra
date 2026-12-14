<?php

namespace App\Enums;

/**
 * What a person on the list "da avvisare" is to be told (ADR-009 B): the
 * notifications that ask them to act.
 *
 * @see docs/review/03-roadmap.md step 12
 */
enum ManualNoticeKind: string
{
    /** Their shift starts within a day (ShiftReminder). */
    case Reminder = 'reminder';

    /** They are confirmed on a shift (AssignmentConfirmed). */
    case Confirmed = 'confirmed';

    /** Their shift was cancelled (ShiftCancelled). */
    case Cancelled = 'cancelled';
}
