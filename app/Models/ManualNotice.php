<?php

namespace App\Models;

use App\Casts\LocalDateTime;
use App\Enums\ManualNoticeKind;
use App\Enums\SignupStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * One person to tell by hand, on the list "da avvisare" (ADR-009 B): a
 * notification that asks them to act (a reminder, a confirmation, a
 * cancelled shift) found no channel to reach them. Gestione turni lists the
 * open ones to whoever runs the area, with the WhatsApp message ready;
 * "Fatto" closes one.
 *
 * It keeps the sentence the mail would have said, as it was then. There is
 * one per signup and kind: telling it again reopens it.
 *
 * @see docs/review/03-roadmap.md step 12
 */
class ManualNotice extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'area_id',
        'person_id',
        'shift_signup_id',
        'kind',
        'message',
        'until',
        'done_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => ManualNoticeKind::class,
            'until' => LocalDateTime::class,
            'done_at' => 'datetime',
        ];
    }

    /**
     * The entry about $person's shift, tied to their signup there: it goes
     * if the signup goes.
     */
    public static function about(ManualNoticeKind $kind, Person $person, Shift $shift, string $message): self
    {
        return new self([
            'tenant_id' => $shift->tenant_id,
            'area_id' => $shift->area_id,
            'person_id' => $person->id,
            'shift_signup_id' => $shift->signups()->where('person_id', $person->id)->value('id'),
            'kind' => $kind,
            'message' => $message,
            'until' => $shift->starts_at,
        ]);
    }

    /**
     * Saves it. The one of the same signup and kind, if any, is reopened
     * with the new message instead.
     */
    public function keep(): void
    {
        if ($this->shift_signup_id === null) {
            $this->save();

            return;
        }

        static::query()->updateOrCreate(
            ['shift_signup_id' => $this->shift_signup_id, 'kind' => $this->kind],
            [...$this->only(['tenant_id', 'area_id', 'person_id', 'message', 'until']), 'done_at' => null],
        );
    }

    /**
     * The entries still to tell in these areas: not done, before their
     * shift starts, to a person not erased, and for a reminder or a
     * confirmation, while the person is still assigned.
     *
     * @param  Collection<int, int>  $areaIds
     */
    public function scopeToTell(Builder $query, Collection $areaIds): void
    {
        $query->whereIn('area_id', $areaIds)
            ->whereNull('done_at')
            ->whereHas('person')
            ->where('until', '>', now())
            ->where(fn (Builder $query) => $query
                ->whereNull('shift_signup_id')
                ->orWhereHas('signup', fn (Builder $query) => $query->where('status', SignupStatus::Assigned)));
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function signup(): BelongsTo
    {
        return $this->belongsTo(ShiftSignup::class, 'shift_signup_id');
    }
}
