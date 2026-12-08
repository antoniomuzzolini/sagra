<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A single-use invite for a new association to sign up while registration
 * is closed (D22), bound to the email of its first organizer. Only the
 * SHA-256 hash of the token is stored.
 */
class RegistrationInvite extends Model
{
    protected $fillable = [
        'email',
        'token_hash',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Create an invite for $email. An email has one pending invite, so a new
     * one revokes the previous; expired ones go too, as they hold the email
     * of someone who didn't join. Returns the plain token, never persisted.
     */
    public static function issue(string $email, DateTimeInterface $expiresAt): string
    {
        $token = Str::random(48);

        static::query()->whereNull('used_at')
            ->where(fn (Builder $query) => $query->where('email', $email)->orWhere('expires_at', '<=', now()))
            ->delete();
        static::create([
            'email' => $email,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt,
        ]);

        return $token;
    }

    /**
     * The invite if it exists, hasn't expired and hasn't been used.
     */
    public static function findValid(mixed $token): ?self
    {
        if (! is_string($token)) {
            return null;
        }

        return static::query()->where('token_hash', hash('sha256', $token))->pending()->first();
    }

    /**
     * Mark the invite used, unless it no longer is pending: then another
     * request used it first, or it expired since it was found. The update is
     * conditional, so of two requests racing on one invite only one wins.
     * A used invite forgets its email: the organizer's record holds it, and
     * erasing them must leave no copy behind (GDPR).
     */
    public function claim(): bool
    {
        return static::query()->whereKey($this->getKey())->pending()->update([
            'used_at' => now(),
            'email' => null,
            'updated_at' => now(),
        ]) === 1;
    }

    /**
     * @param  Builder<self>  $query
     */
    protected function scopePending(Builder $query): void
    {
        $query->whereNull('used_at')->where('expires_at', '>', now());
    }
}
