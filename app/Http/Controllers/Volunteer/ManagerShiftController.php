<?php

namespace App\Http\Controllers\Volunteer;

use App\Actions\CancelShifts;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreShiftRequest;
use App\Models\Area;
use App\Models\Shift;
use App\Support\NewShiftsNotifier;
use App\Support\ShiftSchedule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The shifts of an area, from Gestione turni (D20): whoever runs the area,
 * the organizer included. Who may is AreaPolicy's and ShiftPolicy's.
 *
 * @see docs/review/03-roadmap.md step 9.3
 */
class ManagerShiftController extends Controller
{
    public function store(StoreShiftRequest $request, Area $area): RedirectResponse
    {
        Gate::authorize('manageShifts', $area);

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
        Gate::authorize('update', $shift);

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
        Gate::authorize('delete', $shift);

        $cancel($request->user(), [$shift]);

        return back();
    }

    /**
     * Copy every shift of one day onto another day of the same area:
     * times, headcount and notes travel, signups don't — the new day
     * starts empty.
     */
    public function replicateDay(Request $request, Area $area): RedirectResponse
    {
        Gate::authorize('manageShifts', $area);

        $data = $request->validate([
            'source_date' => ['required', 'date_format:Y-m-d'],
            'target_date' => ['required', 'date_format:Y-m-d', 'different:source_date'],
        ], [
            'target_date.required' => 'Indica il giorno su cui copiare i turni.',
            'target_date.different' => 'Scegli un giorno diverso da quello di partenza.',
        ]);

        $offset = (int) Carbon::parse($data['source_date'])->startOfDay()
            ->diffInDays(Carbon::parse($data['target_date'])->startOfDay(), false);

        // All the day's shifts or none: one that can't be copied (the clocks
        // go forward) leaves no half day behind.
        $copies = DB::transaction(fn () => $area->shifts()
            ->whereDate('starts_at', $data['source_date'])
            ->get()
            ->map(fn (Shift $shift) => $area->shifts()->create([
                'tenant_id' => $area->tenant_id,
                'sub_area_id' => $shift->sub_area_id,
                ...ShiftSchedule::moveByDays($shift, $offset),
                'needed_people' => $shift->needed_people,
                'notes' => $shift->notes,
            ])));

        // A replicated day is new shifts too (one nudge, thanks to the throttle).
        if ($copies->contains(fn (Shift $shift) => $shift->starts_at->isFuture())) {
            NewShiftsNotifier::maybeNotify($area, $request->user());
        }

        return back();
    }

    /**
     * Delete every shift of one day in an area (and their signups, via the
     * cascade), e.g. to undo a day added by mistake or a bad replicate.
     * Whoever was assigned to one of them is told.
     */
    public function destroyDay(Request $request, Area $area, string $date, CancelShifts $cancel): RedirectResponse
    {
        Gate::authorize('manageShifts', $area);

        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, 404);

        $cancel($request->user(), $area->shifts()->whereDate('starts_at', $date)->get());

        return back();
    }
}
