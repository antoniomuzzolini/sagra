<?php

namespace Tests\Feature\Architecture;

use Illuminate\Support\Facades\Route;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Every `route('…')` in the frontend names a route that exists (ADR-001):
 * Ziggy throws at runtime on an unknown name, and `@routes` publishes every
 * named route, so "exists in Laravel" is "reaches the browser".
 *
 * A call whose name isn't a literal can't be checked, so it fails too.
 *
 * @see docs/review/03-roadmap.md step 0.6
 */
class FrontendRouteNamesTest extends TestCase
{
    public function test_every_route_name_used_in_the_frontend_exists()
    {
        $calls = $this->calls();
        $missing = array_values(array_filter($calls, fn (array $call) => $call['name'] !== null && ! Route::has($call['name'])));

        $this->assertSame([], array_map(fn (array $call) => "{$call['at']}: {$call['name']}", $missing));
        // Guards against a scan that silently finds nothing.
        $this->assertGreaterThan(50, count($calls));
    }

    public function test_every_route_call_names_its_route_with_a_literal()
    {
        $dynamic = array_values(array_filter($this->calls(), fn (array $call) => $call['name'] === null));

        $this->assertSame([], array_map(fn (array $call) => "{$call['at']}: {$call['code']}", $dynamic));
    }

    /**
     * Every `route(` call in resources/js, tests and type declarations aside.
     *
     * @return list<array{at: string, name: ?string, code: string}>
     */
    private function calls(): array
    {
        $calls = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));

            if (! preg_match('/\.(ts|vue|js)$/', $path) || preg_match('/\.(test|spec)\.ts$|\.d\.ts$|^resources\/js\/types\//', $path)) {
                continue;
            }

            // On the whole file: Prettier may break the line right after
            // `route(`.
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/(?<![\w$])route\(\s*(?:([\'"`])([^\'"`$]+)\1|(?!\)))([^)]{0,40})?/', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($matches as $match) {
                $calls[] = [
                    'at' => $path.':'.(substr_count($source, "\n", 0, $match[0][1]) + 1),
                    'name' => ($match[2][0] ?? '') !== '' ? $match[2][0] : null,
                    'code' => preg_replace('/\s+/', ' ', trim($match[0][0])),
                ];
            }
        }

        return $calls;
    }
}
