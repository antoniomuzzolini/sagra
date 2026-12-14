<?php

namespace App\Models;

use App\Casts\LocalDateTime;
use App\Enums\Role;
use App\Notifications\Base\FiesteNotification;
use App\Support\TenantContext;
use Closure;
use Database\Factories\PersonFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use NotificationChannels\WebPush\HasPushSubscriptions;

/**
 * A person of an association, and the identity that signs in. Not scoped
 * to the association (ADR-003, step 10.3): the guard, the links and the
 * recovery find a person before there is any context. Their roles and
 * signups are, so what a person reads of their own, they read within their
 * association: a link or a recovery may ask from a device signed in to
 * another one, or from none.
 *
 * A notification that asks the person to act and finds no channel to
 * reach them goes to the list "da avvisare" (ADR-009 B): see notify().
 *
 * @see docs/review/03-roadmap.md steps 10.3 and 12
 */
class Person extends Authenticatable
{
    /** @use HasFactory<PersonFactory> */
    use HasFactory;

    use HasPushSubscriptions;
    use Notifiable {
        notify as private deliver;
    }
    use SoftDeletes;

    /**
     * What the account checks say when an email already holds an account.
     */
    public const ACCOUNT_EMAIL_TAKEN = 'Questa email è già usata da un altro account.';

    protected $table = 'people';

    protected $fillable = [
        'tenant_id',
        'name',
        'phone',
        'email',
        'password',
        'is_organizer',
        'notification_preferences',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'is_organizer' => 'boolean',
            'link_requested_at' => LocalDateTime::class,
            'notification_preferences' => 'array',
        ];
    }

    /**
     * Per-person notification opt-out: a missing key means "on", so a
     * volunteer only ever stores the types they've deliberately muted.
     */
    public function wantsNotification(string $key): bool
    {
        return (bool) ($this->notification_preferences[$key] ?? true);
    }

    /**
     * Store emails normalised (lower-case, trimmed) so login and lookups are
     * case-insensitive — the same address must match however it was typed.
     */
    protected function setEmailAttribute(?string $value): void
    {
        $value = $value === null ? null : mb_strtolower(trim($value));
        $this->attributes['email'] = $value === '' ? null : $value;
    }

    /**
     * Organizer (D19): tenant-wide capability, distinct from the
     * area-scoped manager roles in `person_roles`. Orthogonal to identity —
     * an organizer is still a person who can sign up for shifts.
     */
    public function isOrganizer(): bool
    {
        return (bool) $this->is_organizer;
    }

    /**
     * Whether this person signs in with a magic link (D26). Only plain
     * volunteers do: a password, the organizer flag or an area-manager role
     * mean an account, entered with email and password.
     */
    public function getsMagicLinks(): bool
    {
        if (filled($this->password) || $this->isOrganizer()) {
            return false;
        }

        $roles = $this->relationLoaded('roles') ? $this->roles : $this->ownRows(fn () => $this->roles()->get());

        return $roles->doesntContain(fn (PersonRole $role) => $role->role === Role::AreaManager);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function signups(): HasMany
    {
        return $this->hasMany(ShiftSignup::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(PersonRole::class);
    }

    public function manualNotices(): HasMany
    {
        return $this->hasMany(ManualNotice::class);
    }

    /**
     * Sends a notification, as Laravel does. One that asks the person to
     * act (a reminder, a confirmation, a cancelled shift) and finds no
     * channel to reach them goes to the list "da avvisare" instead: whoever
     * runs the area tells them by hand (ADR-009 B).
     *
     * @param  mixed  $instance
     */
    public function notify($instance): void
    {
        $notice = $instance instanceof FiesteNotification && $instance->via($this) === []
            ? $instance->manualNotice($this)
            : null;

        $notice === null ? $this->deliver($instance) : $notice->keep();
    }

    public function magicLinks(): HasMany
    {
        return $this->hasMany(MagicLink::class);
    }

    /**
     * The tenant would be left without an admin if this organizer left: used
     * to block the last organizer from erasing themselves.
     */
    public function isLastOrganizer(): bool
    {
        return $this->is_organizer
            && static::query()
                ->where('tenant_id', $this->tenant_id)
                ->where('is_organizer', true)
                ->whereKeyNot($this->id)
                ->doesntExist();
    }

    /**
     * The columns erasure scrubs, with the value it leaves. A row of a
     * deleted person that still differs on one of them keeps personal data.
     */
    private const ERASED = [
        'name' => 'Utente rimosso',
        'phone' => null,
        'email' => null,
        'password' => null,
        'email_verified_at' => null,
        'link_requested_at' => null,
        'remember_token' => null,
        'notification_preferences' => null,
        'is_organizer' => false,
    ];

    /**
     * GDPR right to erasure: scrub the personal data but keep the row and the
     * past signups as anonymized history for the per-year aggregates (§6).
     * Future commitments are cancelled (the person is leaving), access is
     * revoked, nothing is left to tell them by hand, and the row is
     * soft-deleted so it drops out of active lists.
     * A row deleted already keeps its deletion date.
     *
     * People are erased through App\Actions\ErasePerson (D34), which also
     * keeps an organizer and announces the freed seats.
     */
    public function anonymize(): void
    {
        $this->ownRows(function () {
            $this->signups()
                ->whereHas('shift', fn ($query) => $query->where('starts_at', '>=', now()))
                ->delete();

            $this->magicLinks()->delete();
            $this->passwordTokens()->delete();
            $this->pushSubscriptions()->delete();
            $this->roles()->delete();
            $this->manualNotices()->delete();
        });

        $this->forceFill(self::ERASED)->save();

        if (! $this->trashed()) {
            $this->delete();
        }
    }

    /**
     * Reads or writes the person's own rows within their association,
     * whatever the context: see the class.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function ownRows(Closure $callback): mixed
    {
        return app(TenantContext::class)->within($this->tenant_id, $callback);
    }

    /**
     * Rows that still hold some personal data: on a deleted person, the
     * bare soft delete of /people before step 1.4.
     */
    public function scopeWithPersonalData(Builder $query): void
    {
        $query->where(function (Builder $query) {
            foreach (self::ERASED as $column => $value) {
                $value === null
                    ? $query->orWhereNotNull($column)
                    : $query->orWhere($column, '!=', $value);
            }
        });
    }

    /**
     * The areas a person may run. An organizer runs the whole event, so they
     * manage every area of their tenant (D19: "responsabile di tutti i
     * reparti"); everyone else manages the areas their roles are scoped to.
     */
    public function managesArea(int $areaId): bool
    {
        if ($this->isOrganizer()) {
            return Area::query()
                ->whereKey($areaId)
                ->where('tenant_id', $this->tenant_id)
                ->exists();
        }

        return $this->roles()
            ->where('role', Role::AreaManager)
            ->where('area_id', $areaId)
            ->exists();
    }

    /**
     * @return Collection<int, int>
     */
    public function managedAreaIds(): Collection
    {
        if ($this->isOrganizer()) {
            return Area::query()->where('tenant_id', $this->tenant_id)->pluck('id');
        }

        return $this->roles()
            ->where('role', Role::AreaManager)
            ->pluck('area_id');
    }

    /**
     * Create a personal access link token (D6: passwordless access).
     *
     * Links are single-use and short-lived (D17): once tapped, the long
     * remember session takes over. A person has one pending link, so a new
     * one revokes the previous. By default it also ends the remember
     * sessions on every device: the organizer's kill switch. Self-service
     * recovery passes $endSessions false, as anyone who knows an email can
     * ask for it (ADR-004). Returns the plain token, shown only once.
     */
    public function createMagicLink(?DateTimeInterface $expiresAt = null, bool $endSessions = true): string
    {
        $token = Str::random(48);

        $this->magicLinks()->delete();
        $this->magicLinks()->create([
            'tenant_id' => $this->tenant_id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt ?? now()->addDays(7),
        ]);

        if ($endSessions) {
            $this->setRememberToken(Str::random(60));
            $this->save();
        }

        return $token;
    }

    public function passwordTokens(): HasMany
    {
        return $this->hasMany(PasswordToken::class);
    }

    /**
     * Create a set-password link token (account invite or reset), bound to
     * this person rather than to their email: emails are unique only per
     * tenant, so an email-keyed token could reach another tenant's person.
     * A person has one pending token; issuing a new one revokes the old.
     * Returns the plain token, never persisted.
     */
    public function createPasswordToken(?DateTimeInterface $expiresAt = null): string
    {
        $token = Str::random(48);

        $this->passwordTokens()->delete();
        $this->passwordTokens()->create([
            'tenant_id' => $this->tenant_id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt ?? now()->addHour(),
        ]);

        return $token;
    }

    /**
     * The accounts (people with a password) holding $email. Login is by
     * email across all tenants, so an email may belong to at most one
     * account system-wide, whatever its capitals: the
     * `people_account_email_unique` partial index is on lower(email), and so
     * is this. Passwordless volunteers may still share an email across
     * tenants. Deleted people are left out, as by every query.
     *
     * @param  Builder<self>  $query
     */
    public function scopeHoldingAccountEmail(Builder $query, string $email): void
    {
        $query->whereNotNull('password')
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))]);
    }

    /**
     * Validation rule: the email holds no account but $ignore's.
     */
    public static function uniqueAccountEmailRule(?self $ignore = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignore): void {
            $taken = is_string($value) && static::query()
                ->holdingAccountEmail($value)
                ->when($ignore, fn (Builder $query) => $query->whereKeyNot($ignore->getKey()))
                ->exists();

            if ($taken) {
                $fail(self::ACCOUNT_EMAIL_TAKEN);
            }
        };
    }

    /**
     * Whether another active account already holds this email.
     */
    public function emailHeldByAnotherAccount(): bool
    {
        return $this->email !== null
            && static::query()
                ->holdingAccountEmail($this->email)
                ->whereKeyNot($this->id)
                ->exists();
    }
}
