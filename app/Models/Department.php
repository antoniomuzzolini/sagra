<?php

namespace App\Models;

use App\Enums\AreaFamily;
use App\Models\Concerns\BelongsToTenant;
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
    use BelongsToTenant;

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

    /**
     * The name as people meant it: no space at the ends, one space between
     * words. With /u, \s also takes the non-breaking spaces phone keyboards
     * type.
     */
    public static function tidy(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * What two names must share to be the same department: tidied and in
     * lower case. "Cucina", " cucina " and "CUCINA" are one.
     */
    public static function normalize(string $name): string
    {
        return mb_strtolower(self::tidy($name));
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
