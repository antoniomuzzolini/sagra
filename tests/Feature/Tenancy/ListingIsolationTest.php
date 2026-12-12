<?php

namespace Tests\Feature\Tenancy;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * No page shows data of another association (ADR-003). Every free-text field
 * of association A carries the marker "mrka": each page that a person of B
 * can open, for each of the three roles, must not contain it, nor any of A's
 * phone numbers. The pages are every authenticated GET route without an id,
 * so a new page is covered from the start.
 *
 * @see docs/review/03-roadmap.md step 0.2
 */
class ListingIsolationTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    /**
     * The pages each role opens (status 200), at the least: a role that
     * suddenly sees fewer pages would test nothing.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function roles(): array
    {
        return [
            'organizer' => ['organizer', ['dashboard', 'calendar', 'events', 'people', 'manage/areas', 'manage/shifts', 'organization', 'forniture', 'cassa', 'cassa/riepilogo', 'cassa/connessione.csv', 'comande', 'rendiconto', 'rendiconto/csv', 'rendiconto/pdf', 'me']],
            'area manager' => ['manager', ['manage/overview', 'manage/calendar', 'manage/people', 'manage/shifts', 'forniture', 'cassa', 'comande', 'me']],
            'volunteer' => ['volunteer', ['me', 'settings/profile']],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('roles')]
    public function test_no_page_shows_another_associations_data(string $role, array $expected)
    {
        $opened = [];

        foreach ($this->pages() as $uri) {
            $response = $this->actingAs($this->b[$role])->get("/{$uri}");
            $this->assertLessThan(500, $response->getStatusCode(), "/{$uri} as B's {$role}");

            if ($response->getStatusCode() !== 200) {
                continue;
            }

            $opened[] = $uri;
            foreach ($this->traces($this->a) as $trace) {
                $this->assertStringNotContainsStringIgnoringCase($trace, $response->getContent(), "/{$uri} as B's {$role} shows A's {$trace}");
            }
        }

        $this->assertEmpty(array_diff($expected, $opened), "B's {$role} opened only: ".implode(', ', $opened));
    }

    public function test_the_marker_shows_up_where_the_data_is_its_own()
    {
        $this->actingAs($this->a['organizer'])->get('/people')->assertOk()->assertSee('Volontario mrka');
        $this->actingAs($this->b['manager'])->get('/manage/people')->assertOk()->assertSee('Volontario mrkb');
        $this->actingAs($this->b['volunteer'])->get('/me')->assertOk()->assertSee('Cucina mrkb');
    }

    /**
     * @return list<string>
     */
    private function pages(): array
    {
        return collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route) => in_array('GET', $route->methods(), true)
                && ! str_contains($route->uri(), '{')
                && in_array('auth', $route->gatherMiddleware(), true))
            ->map(fn (Route $route) => $route->uri())
            ->values()
            ->all();
    }

    /**
     * What gives A's data away: its marker and its phone numbers.
     *
     * @param  array<string, mixed>  $tenant
     * @return list<string>
     */
    private function traces(array $tenant): array
    {
        $phones = collect([$tenant['organizer'], $tenant['manager'], $tenant['volunteer'], $tenant['candidate'], $tenant['supplier']])
            ->pluck('phone')
            ->filter()
            ->all();

        return [$tenant['marker'], ...$phones];
    }
}
