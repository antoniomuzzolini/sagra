<?php

namespace App\Actions;

use App\Enums\OrderItemStatus;
use App\Enums\PaymentMethod;
use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\Product;
use App\Models\Till;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The one way to ring up a sale (ADR-008, D23, D29): from the point of sale
 * today, from a paired device with block 11. Idempotent on the cart's id
 * (`client_uuid`, made by the till): a sale sent again, because the answer
 * got lost on the way, gets the order the first one made, and never a
 * second one. A sale without an id is always a new order (clients from
 * before step 4.1).
 *
 * @see docs/review/03-roadmap.md step 4.1
 */
final class RegisterOrder
{
    /**
     * @param  array<string, mixed>  $input  as the till sends it: items (product_id, quantity), paid, payment_method, receipt_number, notes, client_uuid
     * @return Order the new order, or the one already registered with the same client_uuid
     *
     * @throws AuthorizationException when $actor doesn't sell at $event
     * @throws ValidationException
     */
    public function __invoke(Person $actor, Event $event, ?Till $till, array $input): Order
    {
        // Entry check (D23): the association's organizer, or someone with a
        // role in this event, as the point of sale lets in.
        $sells = $actor->tenant_id === $event->tenant_id
            && ($actor->isOrganizer() || $actor->roles()->where('event_id', $event->id)->exists());
        if (! $sells) {
            throw new AuthorizationException;
        }

        $uuid = Validator::make($input, ['client_uuid' => ['nullable', 'string', 'uuid']], [
            'client_uuid.uuid' => 'Ricarica la pagina e riprova.',
        ])->validate()['client_uuid'] ?? null;
        // PostgreSQL compares uuids whatever the case, SQLite doesn't.
        $uuid = $uuid === null ? null : Str::lower($uuid);

        // Before the rest is validated: the first sale went through, so a
        // product switched off since then must not refuse the retry.
        if ($uuid !== null) {
            $existing = Order::query()->where('tenant_id', $event->tenant_id)->where('client_uuid', $uuid)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        $data = Validator::make($input, [
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'required',
                Rule::exists('products', 'id')->where('event_id', $event->id)->where('active', true),
                // A till only sells what's on its menu.
                ...($till ? [Rule::in($till->sellableProducts()->pluck('id')->all())] : []),
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'paid' => ['boolean'],
            'payment_method' => ['nullable', Rule::enum(PaymentMethod::class)],
            // The receipt printed by the association's own register (D32).
            'receipt_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'items.required' => 'Aggiungi almeno un prodotto.',
            // Switched off, or taken off this till's menu, while it sold.
            'items.*.product_id.exists' => 'Un prodotto del carrello non è più in vendita a questa cassa: toglilo e riprova.',
            'items.*.product_id.in' => 'Un prodotto del carrello non è più in vendita a questa cassa: toglilo e riprova.',
            'payment_method' => 'Scegli contanti, carta o misto.',
            'receipt_number.max' => 'Il numero dello scontrino è al massimo di 50 caratteri.',
        ])->validate();

        return DB::transaction(function () use ($actor, $event, $till, $data, $uuid) {
            $products = Product::query()->whereIn('id', collect($data['items'])->pluck('product_id'))->get()->keyBy('id');

            $paid = $data['paid'] ?? true;
            $values = [
                'event_id' => $event->id,
                'till_id' => $till?->id,
                'number' => (int) Order::where('event_id', $event->id)->max('number') + 1,
                'paid' => $paid,
                'payment_method' => $data['payment_method'] ?? PaymentMethod::Cash->value,
                // Paid at the till: the cashier took the money, now (step 4.4).
                'paid_at' => $paid ? now() : null,
                'paid_by' => $paid ? $actor->id : null,
                'receipt_number' => $data['receipt_number'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
                'total' => 0,
            ];

            // The same cart sent twice at once: the second insert hits the
            // unique index, and createOrFirst hands back the first one's
            // order, with its lines, from a savepoint (D41).
            $order = $uuid === null
                ? Order::create(['tenant_id' => $event->tenant_id, ...$values])
                : Order::query()->createOrFirst(['tenant_id' => $event->tenant_id, 'client_uuid' => $uuid], $values);

            if (! $order->wasRecentlyCreated) {
                return $order;
            }

            $total = 0;
            foreach ($data['items'] as $line) {
                $product = $products[$line['product_id']];
                $total += (float) $product->price * $line['quantity'];

                $order->items()->create([
                    'tenant_id' => $order->tenant_id,
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'unit_price' => $product->price,
                    'quantity' => $line['quantity'],
                    'area_id' => $product->area_id,
                    'sub_area_id' => $product->sub_area_id,
                    // Nothing to prepare without an area (e.g. handed over at
                    // the till): those lines skip the kitchen queue.
                    'status' => $product->area_id === null ? OrderItemStatus::Served : OrderItemStatus::Pending,
                ]);
            }

            $order->update(['total' => $total]);

            return $order;
        });
    }
}
