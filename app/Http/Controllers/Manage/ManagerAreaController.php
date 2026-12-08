<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Person;
use App\Support\CurrentEvent;
use App\Support\ManagerScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The area manager's scoped pages, rendered inside the same sidebar shell
 * the organizer uses (D19: one navigation, pages gated by role). Read views
 * for now; per-area editing and "i miei turni" still live on /me. Each page
 * is scoped to the current event (D20), and so is "mostra" in the roster.
 */
class ManagerAreaController extends Controller
{
    public function overview(Request $request): Response
    {
        $areas = ManagerScope::areas($this->scopedAreaIds($request));

        return Inertia::render('Manage/Overview', [
            'areas' => ManagerScope::overview($areas),
        ]);
    }

    public function calendar(Request $request): Response
    {
        $areas = ManagerScope::areas($this->scopedAreaIds($request));

        return Inertia::render('Manage/Calendar', [
            'schedule' => ManagerScope::schedule($areas),
        ]);
    }

    public function people(Request $request): Response
    {
        return Inertia::render('Manage/People', [
            'people' => ManagerScope::roster($request->user(), $this->scopedAreaIds($request)),
        ]);
    }

    /**
     * "Mostra" in the roster (ADR-010 point 4): the contacts of one person
     * of the roster, never cached, with a log line naming who looked and
     * whom. Anyone outside the roster is not found.
     */
    public function contact(Request $request, Person $person): JsonResponse
    {
        abort_unless(
            ManagerScope::rosterQuery($request->user(), $this->scopedAreaIds($request))->whereKey($person->id)->exists(),
            404,
        );

        Log::info('Roster contact shown', ['actor' => $request->user()->id, 'person' => $person->id]);

        return response()
            ->json(['phone' => $person->phone, 'email' => $person->email])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * The areas the person manages within the current event (D20).
     *
     * @return Collection<int, int>
     */
    private function scopedAreaIds(Request $request): Collection
    {
        $managed = $request->user()->managedAreaIds();
        $current = CurrentEvent::resolve($request->user(), $request->session()->get('current_event_id'));

        if ($current === null) {
            return $managed;
        }

        return Area::query()
            ->whereIn('id', $managed)
            ->where('event_id', $current->id)
            ->pluck('id');
    }
}
