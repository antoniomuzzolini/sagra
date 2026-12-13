<?php

namespace Tests\Feature\Authorization;

use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The current event is worked out once per request (ADR-005, step 9.1):
 * the shared props, the module gate and the controller read it from the
 * request's Access instead of asking the database again. Before, a page
 * read `events` three to six times for the same answer.
 *
 * What's left on each page is one read for the context, none for a person
 * with no selector (a plain volunteer), plus the page's own data, listed
 * below with where it comes from. A page refused for the role reads
 * nothing; one refused for the edition (D27) reads it, for the context.
 *
 * @see docs/review/03-roadmap.md steps 9.1 and 9.4
 */
class EventsReadOncePerRequestTest extends TestCase
{
    use AccessFixture, RefreshDatabase;

    /**
     * The page's own reads of `events`, beyond the context.
     */
    private const PAGE_READS = [
        // The coverage of the areas, eager-loading their event's phases.
        '/dashboard' => 1,
        // The areas with shifts, eager-loading their event's phases.
        '/calendar' => 1,
        // The list of editions.
        '/events' => 1,
        '/people' => 0,
        '/manage/areas' => 0,
        // ManagerScope::areas, eager-loading the event's phases.
        '/manage/overview' => 1,
        '/manage/calendar' => 1,
        // The same, plus the earlier editions the veterans come from.
        '/manage/people' => 2,
        '/manage/shifts' => 0,
        '/cassa' => 0,
        '/comande' => 0,
        '/forniture' => 0,
        '/cassa/riepilogo' => 0,
        '/rendiconto' => 0,
        // The shifts, each with its area's event for the name.
        '/me' => 1,
        '/organization' => 0,
        '/settings/profile' => 0,
    ];

    /**
     * Refused for the edition that closed (D27): its own Policy asks the
     * current event.
     */
    private const REFUSED_FOR_THE_EDITION = ['/cassa', '/comande'];

    /**
     * @return array<string, array{string, int, int, array<string, int>}>
     */
    public static function actors(): array
    {
        // [actor, reads for the context, pages they open, own reads that differ]
        return [
            'the organizer' => ['organizer', 1, 17, []],
            'a manager' => ['cucina', 1, 9, []],
            // Their edition is over: /me has no shift to name the event of,
            // and Cassa and Comande refuse them (D27).
            'a manager of a past edition' => ['ex', 1, 7, ['/me' => 0]],
            'a volunteer, with no selector' => ['volunteer', 0, 2, []],
        ];
    }

    /**
     * @param  array<string, int>  $differ
     */
    #[DataProvider('actors')]
    public function test_every_page_reads_the_events_once_for_the_context(string $actor, int $context, int $pages, array $differ)
    {
        $this->setUpAccessFixture();
        $opened = 0;

        foreach ([...self::PAGE_READS, ...$differ] as $page => $own) {
            [$status, $reads] = $this->eventsReadBy($this->actors[$actor], $page);

            if ($status === 403) {
                $expected = in_array($page, self::REFUSED_FOR_THE_EDITION, true) ? $context : 0;
                $this->assertSame($expected, $reads, "{$page}: a refused page reads no more events");

                continue;
            }

            $this->assertSame(200, $status, $page);
            $this->assertSame($context + $own, $reads, $page);
            $opened++;
        }

        $this->assertSame($pages, $opened);
    }

    /**
     * @return array{int, int} the status and the reads of `events`
     */
    private function eventsReadBy(Person $person, string $page): array
    {
        // Loaded afresh, as a real request has it.
        $person = $person->fresh();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $status = $this->actingAs($person)->get($page)->getStatusCode();
        DB::disableQueryLog();

        $reads = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $sql) => preg_match('/from [`"]?events[`"]?\b/', $sql) === 1)
            ->count();

        return [$status, $reads];
    }
}
