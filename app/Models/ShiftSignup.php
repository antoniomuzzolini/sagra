<?php

namespace App\Models;

use App\Casts\LocalDateTime;
use App\Enums\SignupStatus;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\ShiftSignupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftSignup extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShiftSignupFactory> */
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'shift_id',
        'person_id',
        'status',
        'assigned_at',
        'assigned_by',
        'substitution_requested_at',
        'reminded_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SignupStatus::class,
            'assigned_at' => LocalDateTime::class,
            'substitution_requested_at' => LocalDateTime::class,
            'reminded_at' => LocalDateTime::class,
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'assigned_by');
    }
}
