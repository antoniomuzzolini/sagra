<?php

namespace App\Http\Controllers;

use App\Actions\RegisterOrder;
use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\Product;
use App\Models\Till;
use App\Support\CurrentEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cassa/POS (Ordini/Cassa slice A): ring up an order from the event's listino,
 * cash + "segna pagato". Scoped to the current event; any staff can sell, at
 * any till. Changing the payment belongs to whoever runs the order's till.
 * The kitchen screens (comande) come in slice B.
 */
class OrderController extends Controller
{
    public function index(Request $request): Response
    {
        $person = $request->user();
        $current = CurrentEvent::resolve($person, $request->session()->get('current_event_id'));

        // With no tills configured the page sells the whole listino, as before.
        $tills = $current ? $this->tills($current) : collect();
        $till = $this->currentTill($request, $tills);

        $products = match (true) {
            $current === null => collect(),
            $till !== null => $till->sellableProducts()->with(['area', 'subArea'])->orderBy('name')->get(),
            default => Product::query()->where('event_id', $current->id)->where('active', true)
                ->with(['area', 'subArea'])->orderBy('name')->get(),
        };

        $orders = $current
            ? Order::query()->where('event_id', $current->id)
                ->when($till, fn ($q) => $q->where('till_id', $till->id))
                ->with(['items', 'till'])
                ->latest('id')->limit(30)->get()
            : collect();

        // The orders on the page share their till, or have none: one check per
        // till, not per order.
        $paymentByTill = [];
        $canChangePayment = function (Order $order) use ($person, &$paymentByTill): bool {
            return $paymentByTill[$order->till_id ?? 0] ??= $this->canChangePayment($person, $order);
        };

        return Inertia::render('Manage/Cassa', [
            'event' => $current ? ['id' => $current->id, 'name' => $current->name] : null,
            'canManageListino' => $person->isOrganizer(),
            'tills' => $tills->map(fn (Till $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'areaId' => $t->area_id,
                // Only the area's responsabile (or the organizer) configures it.
                'canManage' => $t->area_id === null ? $person->isOrganizer() : $person->managesArea($t->area_id),
                'productIds' => $t->products()->pluck('products.id'),
            ]),
            'currentTillId' => $till?->id,
            // The whole listino, to compose a till's menu from.
            'listino' => $current
                ? Product::query()->where('event_id', $current->id)->orderBy('name')->get()
                    ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'price' => $p->price])
                : [],
            'areas' => $current
                ? $current->areas()->with('subAreas')->orderBy('name')->get()
                    ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'subAreas' => $a->subAreas->map(fn ($sa) => ['id' => $sa->id, 'name' => $sa->name])->values()])
                : [],
            'products' => $products->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'price' => $p->price,
                'areaId' => $p->area_id,
                'area' => $p->area?->name,
                'subAreaId' => $p->sub_area_id,
            ]),
            'orders' => $orders->map(fn (Order $o) => [
                'id' => $o->id,
                'number' => $o->number,
                'total' => $o->total,
                'paid' => $o->paid,
                'canChangePayment' => $canChangePayment($o),
                'createdAt' => $o->created_at->toIso8601String(),
                'items' => $o->items->map(fn ($i) => ['name' => $i->name, 'quantity' => $i->quantity])->values(),
            ]),
        ]);
    }

    /**
     * A sale from the point of sale, at the till the page shows (D29).
     * RegisterOrder makes it idempotent on the cart's client_uuid.
     */
    public function store(Request $request, RegisterOrder $registerOrder): RedirectResponse
    {
        $current = CurrentEvent::resolve($request->user(), $request->session()->get('current_event_id'));
        abort_if($current === null, 404);

        $registerOrder(
            $request->user(),
            $current,
            $this->currentTill($request, $this->tills($current)),
            $request->only(['items', 'paid', 'notes', 'client_uuid']),
        );

        return back();
    }

    public function update(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeTenant($request, $order);
        abort_unless($this->canChangePayment($request->user(), $order), 403);

        $order->update($request->validate(['paid' => ['required', 'boolean']]));

        return back();
    }

    /**
     * The event's tills, in the order the page lists them.
     *
     * @return Collection<int, Till>
     */
    private function tills(Event $event): Collection
    {
        return Till::query()->where('event_id', $event->id)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * The till we're working at: the one chosen in the session (like the
     * current event), else the event's first. The page and the sale both
     * read it here, so an order records the till the page showed (D29).
     *
     * @param  Collection<int, Till>  $tills
     */
    private function currentTill(Request $request, Collection $tills): ?Till
    {
        return $tills->firstWhere('id', $request->session()->get('current_till_id')) ?? $tills->first();
    }

    /**
     * Who marks an order paid or unpaid: the organizer; at a till of an
     * area, that area's responsabile; at a till with no area, the organizer
     * only; with no till (an event without tills, or older orders), anyone
     * with a role in the order's event.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    private function canChangePayment(Person $person, Order $order): bool
    {
        if ($person->isOrganizer()) {
            return true;
        }

        $till = $order->till;

        return match (true) {
            $till === null => $person->roles()->where('event_id', $order->event_id)->exists(),
            $till->area_id === null => false,
            default => $person->managesArea($till->area_id),
        };
    }
}
