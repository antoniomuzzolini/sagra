<?php

namespace App\Http\Controllers\Manage;

use App\Enums\SignupStatus;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\ManualNotice;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Support\Access;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Gestione turni (D20): the supply side of the schedule — create/configure
 * shifts, see who's available and assign/moderate — scoped to the current
 * event and the areas the person runs (organizer: all). The demand side
 * ("ci sono", recap, substitutions) lives on the universal /me page.
 *
 * A role of an edition that closed reads its shifts (D27): without the
 * people of the association, the invite link, the contacts of who signed
 * up and the list "da avvisare", as there is no one to assign or call.
 *
 * The list "da avvisare" (ADR-009 B, step 12) holds whom a notification
 * that asks them to act could not reach, in the areas the person runs.
 */
class ShiftManagementController extends Controller
{
    public function __invoke(Request $request, Access $access): Response
    {
        $person = $request->user();
        $current = $access->currentEvent();

        $areaIds = $access->currentAreaIds();
        $areas = Area::query()->whereIn('id', $areaIds)->with('subAreas')->orderBy('name')->get();
        $managed = $areas->filter(fn (Area $area) => $person->can('manageShifts', $area))->pluck('id');
        $contacts = fn (Shift $shift) => $managed->contains($shift->area_id);

        $shifts = Shift::query()
            ->whereIn('area_id', $areaIds)
            ->with(['area', 'subArea', 'signups.person' => fn ($query) => $query->withTrashed()])
            ->withCount(['signups as assigned_count' => fn ($query) => $query->where('status', SignupStatus::Assigned)])
            ->orderBy('starts_at')
            ->get();

        // Overlap warnings (D18): a person on a managed shift may also be
        // committed elsewhere in the event — even in an area this person
        // doesn't run — so gather each involved person's commitments
        // tenant-wide, not just within these shifts.
        $personIds = $shifts->flatMap(fn (Shift $shift) => $shift->signups->pluck('person_id'))->unique();

        $commitments = [];
        if ($personIds->isNotEmpty()) {
            ShiftSignup::query()
                ->whereIn('person_id', $personIds)
                ->whereIn('status', [SignupStatus::Available, SignupStatus::Assigned])
                ->with('shift.area')
                ->get()
                ->each(function (ShiftSignup $signup) use (&$commitments) {
                    if ($signup->shift) {
                        $commitments[$signup->person_id][] = $signup->shift;
                    }
                });
        }

        $overlapFor = function (int $personId, Shift $shift) use ($commitments): ?string {
            foreach ($commitments[$personId] ?? [] as $other) {
                if ($other->id !== $shift->id && $other->starts_at < $shift->ends_at && $other->ends_at > $shift->starts_at) {
                    return $other->area->name.' · '.$other->starts_at->locale('it')->isoFormat('ddd D/M HH:mm').'–'.$other->ends_at->format('H:i');
                }
            }

            return null;
        };

        return Inertia::render('Manage/Shifts', [
            'areas' => $areas->map(fn (Area $area) => [
                'id' => $area->id,
                'name' => $area->name,
                'subAreas' => $area->subAreas->map(fn ($sa) => ['id' => $sa->id, 'name' => $sa->name])->values(),
            ]),
            ...($managed->isEmpty() ? [] : [
                'people' => Person::query()->where('tenant_id', $person->tenant_id)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->name]),
                'inviteUrl' => route('join.show', $person->tenant->inviteToken()),
                // Whom no notification reached, to tell by hand (ADR-009 B).
                'notices' => ManualNotice::query()
                    ->toTell($managed)
                    ->with(['person', 'area'])
                    ->orderBy('until')
                    ->orderBy('id')
                    ->get()
                    ->map(fn (ManualNotice $notice) => [
                        'id' => $notice->id,
                        'kind' => $notice->kind->value,
                        'area' => $notice->area->name,
                        'personName' => $notice->person->name,
                        'personPhone' => $notice->person->phone,
                        'message' => $notice->message,
                    ]),
            ]),
            'shifts' => $shifts->map(fn (Shift $shift) => [
                'id' => $shift->id,
                'areaId' => $shift->area_id,
                'area' => $shift->area->name,
                'subAreaId' => $shift->sub_area_id,
                'subArea' => $shift->subArea?->name,
                'starts_at' => $shift->starts_at->toIso8601String(),
                'ends_at' => $shift->ends_at->toIso8601String(),
                'needed_people' => $shift->needed_people,
                'assigned_count' => $shift->assigned_count,
                'notes' => $shift->notes,
                'signups' => $shift->signups->map(fn ($signup) => [
                    'id' => $signup->id,
                    'personId' => $signup->person_id,
                    'personName' => $signup->person->name,
                    'personPhone' => $contacts($shift) ? $signup->person->phone : null,
                    'personEmail' => $contacts($shift) ? $signup->person->email : null,
                    'status' => $signup->status->value,
                    'substitutionRequested' => $signup->substitution_requested_at !== null,
                    'overlapsWith' => $overlapFor($signup->person_id, $shift),
                ]),
            ]),
        ]);
    }
}
