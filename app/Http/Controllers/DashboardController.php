<?php

namespace App\Http\Controllers;

use App\Enums\Module;
use App\Models\Shift;
use App\Support\CurrentEvent;
use App\Support\ManagerScope;
use App\Support\NotificationReach;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The organizer landing page: the next setup step when the event is not
 * ready yet, the per-area coverage overview (same as the area manager's)
 * once it is running, and how many active volunteers the notifications
 * reach.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        // Panoramica is scoped to the current event (D20).
        $currentEvent = CurrentEvent::resolve($request->user(), $request->session()->get('current_event_id'));
        $eventAreaIds = $currentEvent ? $currentEvent->areas()->pluck('id') : collect();

        // "Do shifts exist for this edition" — not date-bound, or a past
        // edition (e.g. a duplicate placed in the past) would look empty and
        // fall back to the "create shifts" prompt.
        $hasShifts = $eventAreaIds->isNotEmpty() && Shift::query()
            ->whereIn('area_id', $eventAreaIds)
            ->exists();

        $nextStep = match (true) {
            $currentEvent === null => 'event',
            $eventAreaIds->isEmpty() => 'areas',
            ! $hasShifts => 'shifts',
            default => null,
        };

        return Inertia::render('Dashboard', [
            'nextStep' => $nextStep,
            'event' => $currentEvent ? ['id' => $currentEvent->id, 'name' => $currentEvent->name] : null,
            // The same per-area coverage the area manager sees, across every
            // area of the current event.
            'areas' => ManagerScope::overview(ManagerScope::areas($eventAreaIds)),
            // ADR-009: who the reminders and notices reach. Without the
            // shifts module no shift notification goes out (step 1.6).
            'reach' => $currentEvent?->hasModule(Module::Shifts) ? NotificationReach::forEvent($currentEvent) : null,
        ]);
    }
}
