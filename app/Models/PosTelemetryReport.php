<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one device of the till or of the kitchen counted over a stretch of
 * time (ADR-008, D31, step 3.2): requests, and how many failed on the
 * network, were slow, met an expired session or a server error. Written
 * once, never edited.
 */
class PosTelemetryReport extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const PAGES = ['cassa', 'comande'];

    /** A request still open after this many seconds counts as slow. */
    public const SLOW_AFTER_SECONDS = 10;

    protected $fillable = [
        'tenant_id',
        'event_id',
        'page',
        'till_id',
        'area_id',
        'device',
        'requests',
        'network_errors',
        'slow_requests',
        'expired_sessions',
        'server_errors',
        'started_at',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function till(): BelongsTo
    {
        return $this->belongsTo(Till::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }
}
