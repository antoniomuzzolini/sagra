<?php

namespace App\Models;

use App\Enums\AreaFamily;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An association's department, stable across the editions (ADR-007, D28):
 * the Cucina, while each edition has its own Cucina area. Membership,
 * notifications and replication will match on it (steps 5.2-5.4); roles and
 * rosters stay per edition.
 */
class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'name',
        'family',
    ];

    protected function casts(): array
    {
        return [
            'family' => AreaFamily::class,
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function areas(): HasMany
    {
        return $this->hasMany(Area::class);
    }
}
