<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Till;
use App\Support\CurrentEvent;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the till took (D29, step 4.4): per serata and per till, the orders,
 * what was paid and what wasn't, the paid takings per method, and how many
 * payments were changed after the sale. The organizer's, for the current
 * event. Not a fiscal document (D32), and no fiscal closing: that waits for
 * the accountant (§9).
 */
class OrderSummaryController extends Controller
{
    /**
     * A serata ends in the small hours: an order at half past midnight is
     * the evening before's.
     */
    public const SERATA_ENDS_AT_HOUR = 5;

    public function __invoke(Request $request): Response
    {
        $event = CurrentEvent::resolve($request->user(), $request->session()->get('current_event_id'));

        $orders = $event
            ? Order::query()->where('event_id', $event->id)->withCount('paymentChanges')
                ->get(['id', 'till_id', 'total', 'paid', 'payment_method', 'created_at'])
            : collect();
        $tills = $event
            ? Till::query()->where('event_id', $event->id)->pluck('name', 'id')
            : collect();

        $serate = $orders
            ->groupBy(fn (Order $o) => self::serata($o->created_at))
            ->sortKeys()
            ->map(fn (Collection $evening, string $date) => [
                'date' => $date,
                'tills' => $evening->groupBy(fn (Order $o) => $o->till_id ?? 0)
                    ->map(fn (Collection $orders, int $tillId) => [
                        'tillId' => $tillId ?: null,
                        'till' => $tills[$tillId] ?? null,
                        ...$this->figures($orders),
                    ])
                    // In the till list's order; orders without a till last.
                    ->sortBy(fn (array $row) => [$row['till'] === null, $row['till']])
                    ->values(),
                'total' => $this->figures($evening),
            ])
            ->values();

        return Inertia::render('Manage/CassaSummary', [
            'event' => $event ? ['id' => $event->id, 'name' => $event->name] : null,
            'methods' => PaymentMethod::options(),
            'serate' => $serate,
            'total' => $this->figures($orders),
        ]);
    }

    /**
     * The serata an order belongs to, as a date.
     */
    public static function serata(CarbonInterface $at): string
    {
        return $at->copy()->subHours(self::SERATA_ENDS_AT_HOUR)->toDateString();
    }

    /**
     * Counts and sums over some orders. Money in cents, so it adds up to
     * the cent; out as strings with two decimals, like an order's total.
     *
     * @param  Collection<int, Order>  $orders
     * @return array{orders: int, paid: string, unpaid: string, byMethod: array<string, string>, changes: int}
     */
    private function figures(Collection $orders): array
    {
        $cents = fn (Order $o) => (int) round((float) $o->total * 100);
        $money = fn (int $cents) => number_format($cents / 100, 2, '.', '');
        [$paid, $unpaid] = $orders->partition(fn (Order $o) => $o->paid);

        $byMethod = [];
        foreach (PaymentMethod::cases() as $method) {
            $byMethod[$method->value] = $money($paid->where('payment_method', $method->value)->sum($cents));
        }

        return [
            'orders' => $orders->count(),
            'paid' => $money($paid->sum($cents)),
            'unpaid' => $money($unpaid->sum($cents)),
            'byMethod' => $byMethod,
            'changes' => (int) $orders->sum('payment_changes_count'),
        ];
    }
}
