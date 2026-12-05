<?php

namespace App\Casts;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;

/**
 * For timestampTz columns: a time on the event's clock (D36). It is written
 * without an offset, as the app's timezone reads it. PostgreSQL, whose
 * connection is pinned to UTC, hands it back labelled UTC: the read keeps
 * the clock time and puts the app's timezone on it, so 19:00 stays 19:00 and
 * PHP compares it with now() correctly. On SQLite the value has no offset
 * and reads the same.
 *
 * @implements CastsAttributes<CarbonInterface, DateTimeInterface|string>
 */
final class LocalDateTime implements CastsAttributes
{
    /**
     * Like the datetime cast: every read is a new instance, so changing the
     * one read doesn't change the model.
     */
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonInterface
    {
        if ($value === null) {
            return null;
        }

        return Date::parse($value)->shiftTimezone(config('app.timezone'));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $time = $value instanceof DateTimeInterface ? Date::instance($value) : Date::parse($value);

        return $time->setTimezone(config('app.timezone'))->format($model->getDateFormat());
    }
}
