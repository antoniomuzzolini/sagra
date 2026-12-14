<?php

namespace Tests\Feature;

use App\Casts\LocalDateTime;
use App\Models\MagicLink;
use App\Models\ManualNotice;
use App\Models\OrderItem;
use App\Models\Person;
use App\Models\Shift;
use App\Models\ShiftSignup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * D36: shift times are the event's wall-clock time, written without an
 * offset. On PostgreSQL they live in timestampTz columns, read through a
 * connection pinned to UTC, so they come back as written whatever the
 * server's own timezone. Since step 1.8 the LocalDateTime cast reads them
 * in the app's timezone, so PHP compares them with now() as it does on
 * SQLite. These tests hold on both engines.
 *
 * Compare them in SQL with PHP's now(), which is bound as wall-clock time,
 * never with the database's now() or CURRENT_TIMESTAMP.
 *
 * @see docs/review/03-roadmap.md step 1.8
 */
class TimezoneConventionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every timestampTz column, by model. The test below checks the list
     * against PostgreSQL's catalogue: a new column must join it.
     */
    private const LOCAL_TIMES = [
        Shift::class => ['starts_at', 'ends_at'],
        ShiftSignup::class => ['assigned_at', 'substitution_requested_at', 'reminded_at'],
        MagicLink::class => ['expires_at', 'last_used_at'],
        Person::class => ['link_requested_at'],
        OrderItem::class => ['ready_at'],
        ManualNotice::class => ['until'],
    ];

    public function test_the_postgresql_connection_is_pinned_to_utc()
    {
        $this->assertSame('UTC', config('database.connections.pgsql.timezone'));

        if (DB::getDriverName() === 'pgsql') {
            $this->assertSame('UTC', DB::selectOne('show timezone')->TimeZone);
        }
    }

    public function test_a_shift_at_19_is_stored_and_read_back_at_19()
    {
        $shift = $this->shiftAt('2027-06-12 19:00');

        $stored = DB::table('shifts')->where('id', $shift->id)->value('starts_at');
        $this->assertSame(DB::getDriverName() === 'pgsql' ? '2027-06-12 19:00:00+00' : '2027-06-12 19:00:00', $stored);

        $this->assertSame('2027-06-12 19:00', $shift->fresh()->starts_at->format('Y-m-d H:i'));
    }

    public function test_sql_comparisons_with_now_follow_the_wall_clock()
    {
        $this->shiftAt('2027-06-12 19:00');

        $this->travelTo(Carbon::parse('2027-06-12 18:59'));
        $this->assertFalse(Shift::query()->where('starts_at', '<=', now())->exists());

        $this->travelTo(Carbon::parse('2027-06-12 19:00'));
        $this->assertTrue(Shift::query()->where('starts_at', '<=', now())->exists());
    }

    /**
     * Was test_bug_d36_is_past_is_shifted_on_pgsql: on PostgreSQL the value
     * came back labelled UTC, so PHP compared 19:00 UTC (21:00 in Rome) with
     * now in Rome, and at 20:00 the shift had not started yet.
     *
     * @see docs/review/03-roadmap.md step 1.8
     */
    public function test_is_past_follows_the_wall_clock()
    {
        $shift = $this->shiftAt('2027-06-12 19:00');

        $this->travelTo(Carbon::parse('2027-06-12 18:59'));
        $this->assertFalse($shift->fresh()->starts_at->isPast());

        $this->travelTo(Carbon::parse('2027-06-12 20:00'));
        $this->assertTrue($shift->fresh()->starts_at->isPast());
    }

    public function test_a_shift_reads_back_in_the_apps_timezone()
    {
        $read = $this->shiftAt('2027-06-12 19:00')->fresh()->starts_at;

        $this->assertSame('Europe/Rome', $read->tzName);
        $this->assertSame('2027-06-12T19:00:00+02:00', $read->toIso8601String());
    }

    /**
     * An instant given in another timezone is written as the event's clock
     * reads it: 17:00 UTC is 19:00 in Rome in June.
     */
    public function test_an_instant_elsewhere_is_stored_as_local_time()
    {
        $shift = $this->shiftAt('2027-06-12 17:00', 'UTC');

        $stored = DB::table('shifts')->where('id', $shift->id)->value('starts_at');
        $this->assertSame(DB::getDriverName() === 'pgsql' ? '2027-06-12 19:00:00+00' : '2027-06-12 19:00:00', $stored);
        $this->assertSame('2027-06-12 19:00', $shift->fresh()->starts_at->format('Y-m-d H:i'));
    }

    /**
     * As with the datetime cast, the time read is a copy: moving it doesn't
     * move the shift.
     */
    public function test_changing_a_time_read_leaves_the_shift_alone()
    {
        $shift = $this->shiftAt('2027-06-12 19:00')->fresh();

        $shift->starts_at->addHour();
        $shift->save();

        $this->assertSame('2027-06-12 19:00', $shift->fresh()->starts_at->format('Y-m-d H:i'));
    }

    public function test_an_empty_time_stays_empty()
    {
        $signup = ShiftSignup::factory()->create(['assigned_at' => null]);

        $this->assertNull($signup->fresh()->assigned_at);
    }

    /**
     * Every timestampTz column goes through the LocalDateTime cast. On
     * PostgreSQL the list is checked against the catalogue, so a new column
     * with the plain datetime cast fails here.
     */
    public function test_every_timestamptz_column_is_read_as_local_time()
    {
        $listed = [];

        foreach (self::LOCAL_TIMES as $model => $columns) {
            foreach ($columns as $column) {
                $this->assertSame(LocalDateTime::class, (new $model)->getCasts()[$column] ?? null, "{$model}::{$column}");
                $listed[] = (new $model)->getTable().'.'.$column;
            }
        }

        if (DB::getDriverName() === 'pgsql') {
            $catalogue = collect(DB::select(
                "select table_name || '.' || column_name as name from information_schema.columns
                 where table_schema = current_schema() and data_type = 'timestamp with time zone'"
            ))->pluck('name')->sort()->values()->all();

            $this->assertSame($catalogue, collect($listed)->sort()->values()->all());
        }
    }

    private function shiftAt(string $time, ?string $timezone = null): Shift
    {
        $startsAt = Carbon::parse($time, $timezone);

        return Shift::factory()->create(['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHours(4)]);
    }
}
