<?php

namespace App\Support;

use App\Exceptions\DomainRuleException;
use App\Models\Shift;
use Illuminate\Support\Carbon;

/**
 * Moving shifts to other days, when a day or an edition is replicated. A
 * shift keeps its clock times: 18:00-22:00 stays 18:00-22:00 on the new
 * day, whatever the clocks did in between.
 *
 * @see docs/review/03-roadmap.md step 1.2
 */
final class ShiftSchedule
{
    /**
     * $shift's start and end, $days later at the same clock times. A time
     * that doesn't exist on the new day (02:30 when the clocks go forward)
     * is refused: the copy would quietly start or end an hour later.
     *
     * @return array{starts_at: Carbon, ends_at: Carbon}
     */
    public static function moveByDays(Shift $shift, int $days): array
    {
        $moved = [];

        foreach (['starts_at', 'ends_at'] as $field) {
            // Shift times are the event's local clock (D36). PostgreSQL hands
            // them back labelled UTC: read them as local time, as the cast of
            // step 1.8 will do everywhere.
            $from = $shift->{$field}->copy()->shiftTimezone(config('app.timezone'));
            $to = $from->copy()->addDays($days);

            if ($to->format('H:i') !== $from->format('H:i')) {
                throw new DomainRuleException(sprintf(
                    'Il turno %s–%s non si può copiare al %s: quel giorno le %s non esistono, perché scatta l\'ora legale.',
                    $shift->starts_at->format('H:i'),
                    $shift->ends_at->format('H:i'),
                    $to->format('d/m/Y'),
                    $from->format('H:i'),
                ));
            }

            $moved[$field] = $to;
        }

        return $moved;
    }
}
