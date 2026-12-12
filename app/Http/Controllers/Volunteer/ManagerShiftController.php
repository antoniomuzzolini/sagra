<?php

namespace App\Http\Controllers\Volunteer;

use App\Actions\CancelShifts;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreShiftRequest;
use App\Models\Area;
use App\Models\Shift;
use App\Support\Access;
use App\Support\NewShiftsNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Area managers run their own area from the volunteer interface
 * (D18): same magic link access, no password account needed.
 */
class ManagerShiftController extends Controller
{
    public function store(StoreShiftRequest $request, Area $area): RedirectResponse
    {
        $this->authorizeAreaManager($request, $area->tenant_id, $area->id);

        [$startsAt, $endsAt] = $request->times();

        $area->shifts()->create([
            'tenant_id' => $area->tenant_id,
            'sub_area_id' => $request->validated('sub_area_id'),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'needed_people' => $request->validated('needed_people'),
            'notes' => $request->validated('notes'),
        ]);

        // "È uscito il tabellone" — only for shifts still to come.
        if ($startsAt->isFuture()) {
            NewShiftsNotifier::maybeNotify($area, $request->user());
        }

        return back();
    }

    public function update(StoreShiftRequest $request, Shift $shift): RedirectResponse
    {
        $this->authorizeAreaManager($request, $shift->tenant_id, $shift->area_id);

        [$startsAt, $endsAt] = $request->times();

        $shift->update([
            'sub_area_id' => $request->validated('sub_area_id'),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'needed_people' => $request->validated('needed_people'),
            'notes' => $request->validated('notes'),
        ]);

        return back();
    }

    public function destroy(Request $request, Shift $shift, CancelShifts $cancel): RedirectResponse
    {
        $this->authorizeAreaManager($request, $shift->tenant_id, $shift->area_id);

        $cancel($request->user(), [$shift]);

        return back();
    }

    private function authorizeAreaManager(Request $request, int $tenantId, int $areaId): void
    {
        $person = $request->user();

        abort_unless(
            $tenantId === $person->tenant_id && Access::of($request)->managesArea($areaId),
            404,
        );
    }
}
