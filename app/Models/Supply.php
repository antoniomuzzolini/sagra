<?php

namespace App\Models;

use App\Enums\SupplyType;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\SupplyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supply entry (Forniture): something bought/rented/borrowed for an edition,
 * optionally tied to an area/sub-area and a supplier.
 */
class Supply extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SupplyFactory> */
    use HasFactory;

    protected $table = 'supplies';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'area_id',
        'sub_area_id',
        'supplier_id',
        'type',
        'description',
        'cost',
        'acquired_on',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'type' => SupplyType::class,
            'cost' => 'decimal:2',
            'acquired_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // Remove attachment files via Eloquent before the DB cascade drops
        // the rows (a raw cascade would orphan the files on disk).
        static::deleting(function (Supply $supply) {
            $supply->attachments->each->delete();
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(SupplyAttachment::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function subArea(): BelongsTo
    {
        return $this->belongsTo(SubArea::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
