<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Who is asking, and what they may see (ADR-005 D, step 9.1): the current
 * event and the areas the actor runs, computed once per request and read by
 * middleware and controllers, instead of each of them asking again.
 *
 * The actor is a person, or nobody (a guest). A paired device (block 11)
 * will be another actor of this class. The rules stay where they were:
 * CurrentEvent picks the edition (D15, D20), and the areas follow
 * Person::managedAreaIds(): every area of the association for the
 * organizer, the areas of their roles for a responsabile, in every edition.
 *
 * A role works in its edition until 30 days after its last day (D27,
 * step 9.4); then it only reads it. What one reads, the "manages" methods
 * say; what one changes, runsArea() and worksIn(). The organizer has no
 * role to end: they work in every edition of the association.
 *
 * Controllers take it as a parameter; middleware calls Access::of();
 * Policies and Actions ask Access::forActor(), which is the request's when
 * the actor is the one asking. Out of a request (a job, a test),
 * Access::forPerson() computes it afresh.
 *
 * @see docs/review/03-roadmap.md steps 9.1 and 9.2
 */
final class Access
{
    /** @var Collection<int, PersonRole>|null the person's area manager roles */
    private ?Collection $roles = null;

    /** @var Collection<int, PersonRole>|null those of an edition still open (D27) */
    private ?Collection $openRoles = null;

    /** @var Collection<int, Event>|null */
    private ?Collection $eventOptions = null;

    private ?Event $currentEvent = null;

    private bool $currentEventPicked = false;

    /** @var Collection<int, int>|null */
    private ?Collection $managedAreaIds = null;

    /** @var Collection<int, int>|null */
    private ?Collection $currentAreaIds = null;

    private function __construct(
        private readonly ?Person $person,
        private readonly mixed $selectedEventId,
    ) {}

    /**
     * The request's access, computed at most once: again only if the
     * person (a login, a logout) or the selected event changes meanwhile.
     */
    public static function of(Request $request): self
    {
        $person = $request->user();
        $selected = $request->hasSession() ? $request->session()->get('current_event_id') : null;
        $access = $request->attributes->get(self::class);

        if (! $access instanceof self || $access->person !== $person || $access->selectedEventId !== $selected) {
            $access = new self($person, $selected);
            $request->attributes->set(self::class, $access);
        }

        return $access;
    }

    /**
     * Outside a request: an Action, a job, a test.
     */
    public static function forPerson(?Person $person, ?int $selectedEventId = null): self
    {
        return new self($person, $selectedEventId);
    }

    /**
     * The access of $person as an actor (a Policy, an Action): the
     * request's when they're the one asking, so nothing is read again;
     * computed for them otherwise (a job, Gate::forUser()).
     */
    public static function forActor(Person $person): self
    {
        $access = app(self::class);

        return $access->person() === $person ? $access : self::forPerson($person);
    }

    public function person(): ?Person
    {
        return $this->person;
    }

    public function isOrganizer(): bool
    {
        return $this->person?->isOrganizer() ?? false;
    }

    /**
     * Gestione turni and the modules' pages (D20): the organizer, or anyone
     * with an area manager role. A role of an edition that closed still
     * reads them (D27); what it may change, the Policies decide.
     */
    public function isStaff(): bool
    {
        return $this->isOrganizer() || $this->roles()->isNotEmpty();
    }

    /**
     * Works in edition $eventId, not only reads it (D27): the organizer in
     * every edition of the association, anyone else with a role in it until
     * 30 days after its last day. They sell at its tills (step 1.1).
     */
    public function worksIn(int $eventId): bool
    {
        return $this->isOrganizer()
            ? $this->eventOptions()->contains('id', $eventId)
            : $this->openRoles()->contains('event_id', $eventId);
    }

    /**
     * Has an area of their own, in any edition: the manager's pages and
     * role (D19), also after the edition closed (D27).
     */
    public function managesAnyArea(): bool
    {
        return $this->managedAreaIds()->isNotEmpty();
    }

    /**
     * Runs at least one area now (D27): they add volunteers and suppliers.
     */
    public function runsAnyArea(): bool
    {
        return $this->isOrganizer() ? $this->managesAnyArea() : $this->openRoles()->isNotEmpty();
    }

    /**
     * The editions the actor may select, oldest first (D20).
     *
     * @return Collection<int, Event>
     */
    public function eventOptions(): Collection
    {
        return $this->eventOptions ??= match (true) {
            $this->person?->tenant_id === null => collect(),
            $this->isOrganizer() => CurrentEvent::editions($this->person->tenant_id),
            default => CurrentEvent::editions($this->person->tenant_id, $this->roles()->pluck('event_id')->unique()->values()),
        };
    }

    /**
     * The event in context (D15, D20): the selected one if still allowed,
     * else the edition nearest to today.
     */
    public function currentEvent(): ?Event
    {
        if (! $this->currentEventPicked) {
            $this->currentEvent = CurrentEvent::pick($this->eventOptions(), $this->selectedEventId);
            $this->currentEventPicked = true;
        }

        return $this->currentEvent;
    }

    /**
     * The areas of the actor, in every edition (Person::managedAreaIds()):
     * what they read. Those they change are runsArea()'s.
     *
     * @return Collection<int, int>
     */
    public function managedAreaIds(): Collection
    {
        return $this->managedAreaIds ??= match (true) {
            $this->person === null => collect(),
            $this->isOrganizer() => Area::query()->where('tenant_id', $this->person->tenant_id)->pluck('id'),
            default => $this->roles()->pluck('area_id'),
        };
    }

    public function managesArea(int $areaId): bool
    {
        return $this->managedAreaIds()->contains($areaId);
    }

    /**
     * Changes the records of $areaId (D27): the organizer, any area of the
     * association; anyone else, an area of their roles whose edition is
     * still open. The edition is the area's, not the one selected.
     */
    public function runsArea(int $areaId): bool
    {
        return $this->isOrganizer() ? $this->managesArea($areaId) : $this->openRoles()->contains('area_id', $areaId);
    }

    /**
     * The areas of the actor within the current event (organizer: all of
     * them), also of an edition that closed (D27); none without an event.
     *
     * @return Collection<int, int>
     */
    public function currentAreaIds(): Collection
    {
        if ($this->currentAreaIds === null) {
            $current = $this->currentEvent();
            $this->currentAreaIds = $current === null ? collect() : Area::query()
                ->whereIn('id', $this->managedAreaIds())
                ->where('event_id', $current->id)
                ->pluck('id');
        }

        return $this->currentAreaIds;
    }

    /**
     * A list of the current event's records as the actor sees it: all of
     * them for the organizer, those of their areas in it for anyone else.
     * The caller keeps the event's own filter.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public function scope(Builder $query, string $areaColumn = 'area_id'): Builder
    {
        return $this->isOrganizer() ? $query : $query->whereIn($areaColumn, $this->currentAreaIds());
    }

    /**
     * @return Collection<int, PersonRole>
     */
    private function roles(): Collection
    {
        return $this->roles ??= $this->person === null ? collect() : PersonRole::query()
            ->where('person_id', $this->person->id)
            ->where('role', Role::AreaManager)
            ->get(['event_id', 'area_id']);
    }

    /**
     * The roles of an edition still open (D27). The editions are the
     * options, already read with their dates: nothing more to read.
     *
     * @return Collection<int, PersonRole>
     */
    private function openRoles(): Collection
    {
        if ($this->openRoles === null) {
            $open = $this->eventOptions()->reject(fn (Event $event) => $event->isClosedToRoles())->pluck('id');
            $this->openRoles = $this->roles()->whereIn('event_id', $open)->values();
        }

        return $this->openRoles;
    }
}
