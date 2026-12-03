<?php

namespace Tests\Feature;

use App\Models\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * D36: shift times are the event's wall-clock time, written without an
 * offset. On PostgreSQL they live in timestampTz columns, read through a
 * connection pinned to UTC, so they come back as written whatever the
 * server's own timezone. These tests hold on both engines.
 *
 * Compare them in SQL with PHP's now(), which is bound as wall-clock time,
 * never with the database's now() or CURRENT_TIMESTAMP.
 */
class TimezoneConventionTest extends TestCase
{
    use RefreshDatabase;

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
     * Frozen as it is today. On PostgreSQL the value comes back labelled UTC,
     * so PHP compares 19:00 UTC (21:00 in Rome) with now in Rome: at 20:00 the
     * shift is not over yet. On SQLite it is read in the app's timezone.
     *
     * @see docs/review/03-roadmap.md step 1.8
     */
    public function test_bug_d36_is_past_is_shifted_on_pgsql()
    {
        $shift = $this->shiftAt('2027-06-12 19:00');

        $this->travelTo(Carbon::parse('2027-06-12 20:00'));

        $this->assertSame(DB::getDriverName() !== 'pgsql', $shift->fresh()->starts_at->isPast());
    }

    private function shiftAt(string $time): Shift
    {
        $startsAt = Carbon::parse($time);

        return Shift::factory()->create(['starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHours(4)]);
    }
}
