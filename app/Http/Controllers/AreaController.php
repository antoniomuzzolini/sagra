<?php

namespace App\Http\Controllers;

use App\Actions\AssignDepartment;
use App\Enums\AreaFamily;
use App\Models\Area;
use App\Models\Event;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AreaController extends Controller
{
    /**
     * A new area comes with its department (step 5.2): the association's
     * department of the same name, or a new one.
     */
    public function store(Request $request, Event $event, AssignDepartment $assignDepartment): RedirectResponse
    {
        $this->authorizeTenant($request, $event);
        $data = $this->validateArea($request);

        DB::transaction(fn () => $assignDepartment($event->areas()->create([
            ...$data,
            'tenant_id' => $event->tenant_id,
        ])));

        return back();
    }

    /**
     * Renaming keeps the department: the Cucina called "Cucina centrale"
     * this year is still the Cucina.
     */
    public function update(Request $request, Area $area): RedirectResponse
    {
        Gate::authorize('update', $area);

        $area->update($this->validateArea($request));

        return back();
    }

    public function destroy(Area $area): RedirectResponse
    {
        Gate::authorize('delete', $area);

        $area->delete();

        return back();
    }

    private function validateArea(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'family' => ['nullable', Rule::enum(AreaFamily::class)],
        ], [
            'name.required' => 'Il nome dell\'area è obbligatorio.',
        ]);
    }
}
