<?php

namespace App\Models;

use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order rung up at the till (Ordini/Cassa slice A).
 */
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'event_id',
        'till_id',
        'number',
        'total',
        'paid',
        'payment_method',
        'notes',
        'created_by',
        'client_uuid',
        'paid_at',
        'paid_by',
        'receipt_number',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'paid' => 'boolean',
            'paid_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function till(): BelongsTo
    {
        return $this->belongsTo(Till::class);
    }

    /**
     * Who took the money: the cashier for an order paid at the till, or
     * whoever marked it paid later (step 4.4).
     */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'paid_by')->withTrashed();
    }

    /**
     * Every change of the payment after the sale, with its author.
     */
    public function paymentChanges(): HasMany
    {
        return $this->hasMany(OrderPaymentChange::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'created_by')->withTrashed();
    }
}
