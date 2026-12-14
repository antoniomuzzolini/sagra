<?php

namespace App\Models;

use App\Casts\LocalDateTime;
use App\Enums\SignupStatus;
use App\Exceptions\DomainRuleException;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shift extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShiftFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'area_id',
        'sub_area_id',
        'starts_at',
        'ends_at',
        'needed_people',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => LocalDateTime::class,
            'ends_at' => LocalDateTime::class,
            'needed_people' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Shift $shift) {
            if ($shift->ends_at->lte($shift->starts_at)) {
                throw new DomainRuleException('Un turno non può finire prima di iniziare.');
            }
        });
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function subArea(): BelongsTo
    {
        return $this->belongsTo(SubArea::class);
    }

    public function signups(): HasMany
    {
        return $this->hasMany(ShiftSignup::class);
    }

    /**
     * The phase this shift belongs to, derived from its start date
     * (architectural rule: never persisted, never declared by hand).
     */
    public function phase(): ?Phase
    {
        return $this->area->event->phaseOn($this->starts_at);
    }

    public function assignedCount(): int
    {
        return $this->signups->where('status', SignupStatus::Assigned)->count();
    }

    public function isFullyStaffed(): bool
    {
        return $this->assignedCount() >= $this->needed_people;
    }
}
