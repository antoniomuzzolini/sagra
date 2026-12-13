<?php

namespace App\Http\Controllers;

use App\Actions\CancelShifts;
use App\Http\Requests\StoreShiftRequest;
use App\Models\Area;
use App\Models\Shift;
use App\Support\NewShiftsNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ShiftController extends Controller
{
    public function store(StoreShiftRequest $request, Area $area): RedirectResponse
    {
        $this->authorizeTenant($request, $area);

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
        $this->authorizeTenant($request, $shift);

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
        $this->authorizeTenant($request, $shift);

        $cancel($request->user(), [$shift]);

        return back();
    }
}
