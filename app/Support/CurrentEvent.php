<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The "current event" context (D20): management views work on one edition at
 * a time. Organizers switch between every edition of their tenant; area
 * managers only between the events they hold a role in.
 */
class CurrentEvent
{
    /**
     * Events the person may select, oldest edition first.
     *
     * @return Collection<int, Event>
     */
    public static function options(Person $person): Collection
    {
        $eventIds = $person->isOrganizer() ? null : PersonRole::query()
            ->where('person_id', $person->id)
            ->where('role', Role::AreaManager)
            ->distinct()
            ->pluck('event_id');

        return self::editions($person->tenant_id, $eventIds);
    }

    /**
     * The association's editions, oldest first: all of them, or only
     * $eventIds (none, without a query, when it's empty). Editions that
     * start the same day, and drafts, keep the order they were created in:
     * the database alone doesn't promise one.
     *
     * @param  Collection<int, int>|null  $eventIds
     * @return Collection<int, Event>
     */
    public static function editions(?int $tenantId, ?Collection $eventIds = null): Collection
    {
        if ($eventIds !== null && $eventIds->isEmpty()) {
            return new EloquentCollection;
        }

        return Event::query()
            ->where('tenant_id', $tenantId)
            ->when($eventIds !== null, fn ($query) => $query->whereIn('id', $eventIds))
            ->with('phases')
            ->orderBy('id')
            ->get()
            ->sortBy(fn (Event $event) => $event->startsOn()?->toDateString() ?? '9999-12-31')
            ->values();
    }

    /**
     * The event in context: the session choice if still valid, otherwise the
     * edition nearest to today (D15) — the first still-running or upcoming
     * one, else the most recent past.
     */
    public static function resolve(Person $person, ?int $selectedId): ?Event
    {
        return self::pick(self::options($person), $selectedId);
    }

    /**
     * The same choice among options already loaded (Access).
     *
     * @param  Collection<int, Event>  $options
     */
    public static function pick(Collection $options, mixed $selectedId): ?Event
    {
        if ($selectedId !== null) {
            $chosen = $options->firstWhere('id', $selectedId);

            if ($chosen !== null) {
                return $chosen;
            }
        }

        return $options->first(fn (Event $event) => $event->endsOn() === null || $event->endsOn()->gte(today()))
            ?? $options->last();
    }
}
