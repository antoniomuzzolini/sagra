<?php

namespace App\Support;

use App\Enums\SignupStatus;
use App\Models\Event;
use App\Models\Person;

/**
 * How many of an event's active volunteers the automatic notifications
 * reach (ADR-009): those with at least one signup still standing
 * (available or assigned) on its shifts. Each counts once, by the channel
 * the notifications pick (`via()`): web push if they have a subscription,
 * else mail if they have an email, else none. Those with none get no
 * reminder and no notice; the organizer has to tell them by hand.
 *
 * @see docs/review/03-roadmap.md step 3.3
 */
final class NotificationReach
{
    /**
     * Null when the event has no active volunteer.
     *
     * @return array{active: int, push: int, emailOnly: int, none: int, percent: int}|null
     */
    public static function forEvent(Event $event): ?array
    {
        $people = Person::query()
            ->whereHas('signups', fn ($signups) => $signups
                ->whereIn('status', [SignupStatus::Available, SignupStatus::Assigned])
                ->whereHas('shift', fn ($shifts) => $shifts->whereIn('area_id', $event->areas()->select('id'))))
            ->withExists('pushSubscriptions')
            ->get(['id', 'email']);

        if ($people->isEmpty()) {
            return null;
        }

        $push = $people->filter(fn (Person $person) => $person->push_subscriptions_exists)->count();
        $emailOnly = $people->filter(fn (Person $person) => ! $person->push_subscriptions_exists && filled($person->email))->count();

        return [
            'active' => $people->count(),
            'push' => $push,
            'emailOnly' => $emailOnly,
            'none' => $people->count() - $push - $emailOnly,
            'percent' => (int) round(($push + $emailOnly) / $people->count() * 100),
        ];
    }
}
