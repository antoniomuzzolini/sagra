<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A set-password link (account invite or password reset), bound to one
 * person. Like magic links, only the SHA-256 hash of the token is stored.
 */
class PasswordToken extends Model
{
    protected $fillable = [
        'tenant_id',
        'person_id',
        'token_hash',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
        ];
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * The token if it exists, hasn't expired and its person is still active.
     */
    public static function findValid(string $token): ?self
    {
        return static::query()
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->whereHas('person')
            ->first();
    }
}
