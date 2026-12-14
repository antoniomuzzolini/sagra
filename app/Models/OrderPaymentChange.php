<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of an order's payment after the sale (D29, step 4.4): marked
 * paid or unpaid, or its method corrected, and by whom. Written once,
 * never edited.
 */
class OrderPaymentChange extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'order_id',
        'paid',
        'payment_method',
        'person_id',
    ];

    protected function casts(): array
    {
        return [
            'paid' => 'boolean',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function person(): BelongsTo
    {
        // Like an order's creator: the trace outlives the person (D34).
        return $this->belongsTo(Person::class)->withTrashed();
    }
}
