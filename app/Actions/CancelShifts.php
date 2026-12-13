<?php

namespace App\Actions;

use App\Enums\SignupStatus;
use App\Models\Person;
use App\Models\Shift;
use App\Notifications\ShiftCancelled;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The one way to delete shifts (ADR-002, D23): a single shift from Gestione
 * turni or the organizer's route, or a whole day of an area. Whoever was
 * assigned to a future shift is told; a past shift is history and goes
 * quietly. The signups go with the shift (cascade).
 */
final class CancelShifts
{
    /**
     * @param  iterable<Shift>  $shifts
     *
     * @throws AuthorizationException when $actor doesn't run one of the areas (a 404)
     */
    public function __invoke(Person $actor, iterable $shifts): void
    {
        // Entry check (D23): the actor runs the area of every shift
        // (ShiftPolicy). In a request the Policy asks the request's Access,
        // so the actor's areas are read once for the whole day.
        $gate = Gate::forUser($actor);

        foreach ($shifts as $shift) {
            $gate->authorize('delete', $shift);
        }

        $notices = DB::transaction(function () use ($actor, $shifts) {
            $notices = [];

            foreach ($shifts as $shift) {
                if ($shift->starts_at->isFuture()) {
                    $assigned = $shift->signups()
                        ->where('status', SignupStatus::Assigned)
                        ->where('person_id', '!=', $actor->id)
                        ->with('person')
                        ->get();

                    foreach ($assigned as $signup) {
                        if ($signup->person !== null) {
                            $notices[] = [$signup->person, ShiftCancelled::of($shift)];
                        }
                    }
                }

                $shift->delete();
            }

            return $notices;
        });

        foreach ($notices as [$person, $notice]) {
            $person->notify($notice);
        }
    }
}
