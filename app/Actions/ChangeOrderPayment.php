<?php

namespace App\Actions;

use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Person;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Changing an order's payment after the sale (ADR-008, D23, D29): marking
 * it paid or unpaid, or correcting its method. Every change leaves a row
 * with its author, and who took the money is kept on the order.
 *
 * @see docs/review/03-roadmap.md steps 1.1 and 4.4
 */
final class ChangeOrderPayment
{
    /**
     * Who changes the payment (step 1.1): the organizer; at a till of an
     * area, that area's responsabile; at a till with no area, the
     * organizer only; with no till (an event without tills, or older
     * orders), anyone with a role in the order's event.
     */
    public function allows(Person $actor, Order $order): bool
    {
        if ($actor->tenant_id !== $order->tenant_id) {
            return false;
        }

        if ($actor->isOrganizer()) {
            return true;
        }

        $till = $order->till;

        return match (true) {
            $till === null => $actor->roles()->where('event_id', $order->event_id)->exists(),
            $till->area_id === null => false,
            default => $actor->managesArea($till->area_id),
        };
    }

    /**
     * @param  array<string, mixed>  $input  paid, payment_method, or both
     * @return Order the order as it is now
     *
     * @throws AuthorizationException when $actor may not change the payment
     * @throws ValidationException
     */
    public function __invoke(Person $actor, Order $order, array $input): Order
    {
        if (! $this->allows($actor, $order)) {
            throw new AuthorizationException;
        }

        $data = Validator::make($input, [
            'paid' => ['required_without:payment_method', 'boolean'],
            'payment_method' => ['required_without:paid', Rule::enum(PaymentMethod::class)],
        ], [
            'paid' => 'Indica se l\'ordine è pagato.',
            'payment_method' => 'Scegli contanti, carta o misto.',
        ])->validate();

        return DB::transaction(function () use ($actor, $order, $data) {
            // Two taps at once: the second one sees the first one's change.
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);

            $paid = array_key_exists('paid', $data) ? (bool) $data['paid'] : $order->paid;
            $method = $data['payment_method'] ?? $order->payment_method;
            if ($paid === $order->paid && $method === $order->payment_method) {
                return $order;
            }

            $order->fill(['paid' => $paid, 'payment_method' => $method]);
            // Paid now: this person took the money. Unpaid: nobody has. A
            // corrected method leaves who took it as it was.
            if ($order->isDirty('paid')) {
                $order->fill(['paid_at' => $paid ? now() : null, 'paid_by' => $paid ? $actor->id : null]);
            }
            $order->save();

            $order->paymentChanges()->create([
                'tenant_id' => $order->tenant_id,
                'paid' => $paid,
                'payment_method' => $method,
                'person_id' => $actor->id,
            ]);

            return $order;
        });
    }
}
