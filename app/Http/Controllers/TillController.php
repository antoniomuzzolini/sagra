<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Till;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Points of sale (Ordini/Cassa). A till belongs to an area, and that area
 * decides who configures it: its responsabile, or the organizer. A till with
 * no area is the organizer's, like an event-level supply. A till with orders
 * stays: they record where they were rung up.
 */
class TillController extends Controller
{
    public function store(Request $request, Access $access): RedirectResponse
    {
        $current = $access->currentEvent();
        abort_if($current === null, 404);

        $data = $this->validated($request, $current->id);
        Gate::authorize('create', [Till::class, $data['area_id'] ?? null]);

        Till::create([
            'tenant_id' => $request->user()->tenant_id,
            'event_id' => $current->id,
            ...$data,
        ]);

        return back();
    }

    public function update(Request $request, Till $till): RedirectResponse
    {
        Gate::authorize('update', $till);

        $data = $this->validated($request, $till->event_id);
        // Moving a till to another area means handing it over: you must run
        // the destination too.
        Gate::authorize('create', [Till::class, $data['area_id'] ?? null]);

        $till->update($data);

        return back();
    }

    public function destroy(Till $till): RedirectResponse
    {
        Gate::authorize('delete', $till);

        // An order keeps the till it was rung up at (D29). The foreign key
        // refuses too: this check is there for the message.
        if ($till->orders()->exists()) {
            throw ValidationException::withMessages([
                'till' => "La cassa «{$till->name}» ha già degli ordini, quindi non si può eliminare: ogni ordine resta legato alla cassa che l'ha battuto.",
            ]);
        }

        $till->delete();

        return back();
    }

    /**
     * Compose this till's menu. An empty selection means "sells everything".
     */
    public function updateMenu(Request $request, Till $till): RedirectResponse
    {
        Gate::authorize('update', $till);

        $data = $request->validate([
            'products' => ['present', 'array'],
            'products.*' => [Rule::exists('products', 'id')->where('event_id', $till->event_id)],
        ]);

        $till->products()->sync($data['products']);

        return back();
    }

    /**
     * Which till the operator is working at, kept in session like the current
     * event (D20).
     */
    public function select(Request $request, Access $access): RedirectResponse
    {
        $current = $access->currentEvent();

        $data = $request->validate([
            'till_id' => ['nullable', Rule::exists('tills', 'id')->where('event_id', $current?->id)],
        ]);
        // Who no longer sells at the edition doesn't work at its tills (D27).
        if ($current !== null) {
            Gate::authorize('create', [Order::class, $current]);
        }

        $request->session()->put('current_till_id', $data['till_id'] ?? null);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, int $eventId): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'area_id' => ['nullable', Rule::exists('areas', 'id')->where('event_id', $eventId)],
        ], [
            'name.required' => 'Il nome della cassa è obbligatorio.',
        ]);
    }
}
