<?php

namespace App\Actions;

use App\Enums\Role;
use App\Events\EditionReplicated;
use App\Exceptions\DomainRuleException;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Support\ShiftSchedule;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Copies an edition into a new one, $startsOn onwards (ADR-007, D23): what
 * to set up again, never what happened. The core copies the phases, the
 * areas with their department, their managers and sub-areas, and the
 * shifts, moved by whole days with their clock times; then the modules
 * copy their own records on EditionReplicated (the listino and the tills,
 * for Ordini). Signups, supplies and orders stay with the old edition.
 *
 * @see docs/review/03-roadmap.md step 5.4
 */
final class ReplicateEdition
{
    /**
     * @throws AuthorizationException when $actor is not an organizer of the association
     * @throws ValidationException when the source has no phases to start from
     * @throws DomainRuleException when a shift's time doesn't exist on its new day
     */
    public function __invoke(Person $actor, Event $source, string $name, CarbonInterface $startsOn): Event
    {
        // Entry check (D23).
        if (! $actor->isOrganizer() || $actor->tenant_id !== $source->tenant_id) {
            throw new AuthorizationException;
        }

        $source->load(['phases', 'areas.subAreas', 'areas.shifts', 'areas.managerRoles.person']);

        $sourceStart = $source->startsOn();

        if ($sourceStart === null) {
            throw ValidationException::withMessages([
                'starts_on' => 'Questo evento non ha fasi da replicare.',
            ]);
        }

        // Whole days from the source's first day to the chosen new start.
        $offset = (int) $sourceStart->copy()->startOfDay()->diffInDays($startsOn->copy()->startOfDay(), false);

        return DB::transaction(function () use ($source, $name, $offset) {
            $copy = Event::create([
                'tenant_id' => $source->tenant_id,
                'name' => $name,
                // The new edition runs the same modules as the one it copies.
                'enabled_modules' => $source->enabledModules(),
            ]);

            foreach ($source->phases as $phase) {
                $copy->phases()->create([
                    'tenant_id' => $source->tenant_id,
                    'type' => $phase->type,
                    'starts_on' => $phase->starts_on->copy()->addDays($offset),
                    'ends_on' => $phase->ends_on->copy()->addDays($offset),
                ]);
            }

            $areas = [];
            $subAreas = [];

            foreach ($source->areas as $area) {
                // The same department (step 5.2): within one edition each
                // area has its own, so none repeats here.
                $newArea = $copy->areas()->forceCreate([
                    'tenant_id' => $source->tenant_id,
                    'department_id' => $area->department_id,
                    'name' => $area->name,
                    'family' => $area->family,
                ]);
                $areas[$area->id] = $newArea->id;

                // Responsabili travel; a role whose person is gone (soft
                // deleted) is skipped rather than resurrected.
                foreach ($area->managerRoles as $role) {
                    if ($role->person === null) {
                        continue;
                    }

                    PersonRole::create([
                        'tenant_id' => $source->tenant_id,
                        'person_id' => $role->person_id,
                        'event_id' => $copy->id,
                        'role' => Role::AreaManager,
                        'area_id' => $newArea->id,
                    ]);
                }

                foreach ($area->subAreas as $subArea) {
                    $subAreas[$subArea->id] = $newArea->subAreas()->create([
                        'tenant_id' => $source->tenant_id,
                        'name' => $subArea->name,
                    ])->id;
                }

                foreach ($area->shifts as $shift) {
                    $newArea->shifts()->create([
                        'tenant_id' => $source->tenant_id,
                        'sub_area_id' => $subAreas[$shift->sub_area_id] ?? null,
                        ...ShiftSchedule::moveByDays($shift, $offset),
                        'needed_people' => $shift->needed_people,
                        'notes' => $shift->notes,
                    ]);
                }
            }

            EditionReplicated::dispatch($source, $copy, $areas, $subAreas);

            return $copy;
        });
    }
}
