<?php

namespace App\Models;

use App\Enums\Module;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Event extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<EventFactory> */
    use HasFactory;

    /**
     * How long a role still works in its edition after the last day: the
     * invoices come after the sagra (D27).
     */
    public const ROLE_DAYS_AFTER_END = 30;

    protected $fillable = [
        'tenant_id',
        'name',
        'enabled_modules',
    ];

    protected function casts(): array
    {
        return [
            'enabled_modules' => 'array',
        ];
    }

    /**
     * The vertical modules switched on for this edition (D21). Null means the
     * event predates any configuration, so it falls back to the defaults.
     *
     * @return array<int, string>
     */
    public function enabledModules(): array
    {
        return $this->enabled_modules ?? Module::defaults();
    }

    public function hasModule(Module $module): bool
    {
        return in_array($module->value, $this->enabledModules(), true);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function phases(): HasMany
    {
        return $this->hasMany(Phase::class);
    }

    public function areas(): HasMany
    {
        return $this->hasMany(Area::class);
    }

    /**
     * Event dates are derived from its phases: single source of truth.
     */
    public function startsOn(): ?Carbon
    {
        return $this->phases->min('starts_on');
    }

    public function endsOn(): ?Carbon
    {
        return $this->phases->max('ends_on');
    }

    /**
     * Its roles only read it (D27): from the 31st day after its last day,
     * at midnight. An edition with no dates hasn't ended.
     */
    public function isClosedToRoles(): bool
    {
        $endsOn = $this->endsOn();

        return $endsOn !== null && today()->gt($endsOn->copy()->addDays(self::ROLE_DAYS_AFTER_END));
    }

    /**
     * The edition year, derived from the event dates like everything else.
     */
    public function year(): ?int
    {
        return $this->startsOn()?->year;
    }

    /**
     * The association's editions just before this one, the nearest last: by
     * start date, then by id, and an edition with no dates yet comes after
     * every dated one, as in the event picker.
     *
     * @return Collection<int, Event>
     */
    public function editionsBefore(int $count): Collection
    {
        $editions = static::query()
            ->where('tenant_id', $this->tenant_id)
            ->with('phases')
            ->get()
            ->sortBy([
                fn (Event $a, Event $b) => ($a->startsOn()?->toDateString() ?? '9999-12-31') <=> ($b->startsOn()?->toDateString() ?? '9999-12-31'),
                fn (Event $a, Event $b) => $a->id <=> $b->id,
            ])
            ->values();

        $position = $editions->search(fn (Event $edition) => $edition->is($this));

        return $position === false
            ? new Collection
            : $editions->slice(max(0, $position - $count), min($count, $position))->values();
    }

    /**
     * The phase containing the given date, if any.
     */
    public function phaseOn(Carbon $date): ?Phase
    {
        $day = $date->toDateString();

        return $this->phases->first(
            fn (Phase $phase) => $day >= $phase->starts_on->toDateString()
                && $day <= $phase->ends_on->toDateString()
        );
    }
}
