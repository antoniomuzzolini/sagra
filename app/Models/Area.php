<?php

namespace App\Models;

use App\Enums\AreaFamily;
use App\Enums\Role;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\AreaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Area extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AreaFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'event_id',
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

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * The association's department this area is the edition's instance of
     * (ADR-007). Every area gets one from step 5.2; null only for an area
     * made before the backfill, or by an older release.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * This area across the editions (D28): the areas of its department, or
     * itself alone while it has none. Soft membership (D18) reads the
     * history of these.
     *
     * @return Builder<Area>
     */
    public function acrossEditions(): Builder
    {
        return static::query()->when(
            $this->department_id,
            fn (Builder $query) => $query->where('department_id', $this->department_id),
            fn (Builder $query) => $query->whereKey($this->getKey()),
        );
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(Shift::class);
    }

    public function subAreas(): HasMany
    {
        return $this->hasMany(SubArea::class)->orderBy('name');
    }

    public function managerRoles(): HasMany
    {
        return $this->hasMany(PersonRole::class)->where('role', Role::AreaManager);
    }

    /**
     * The people running this area, notification targets for what
     * happens in it.
     *
     * @return Collection<int, Person>
     */
    public function managers(): Collection
    {
        return $this->managerRoles()->with('person')->get()->toBase()->pluck('person')->filter();
    }
}
