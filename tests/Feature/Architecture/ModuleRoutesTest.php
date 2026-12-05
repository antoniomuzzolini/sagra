<?php

namespace Tests\Feature\Architecture;

use App\Enums\Module;
use App\Http\Controllers\Controller;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * Every route of a module answers 404 when the module is off on the current
 * event: it sits behind `module:<key>` (ADR-006). Checked both ways, on the
 * real route table.
 *
 * @see docs/review/03-roadmap.md step 0.6
 */
class ModuleRoutesTest extends TestCase
{
    public function test_every_module_is_in_the_map()
    {
        $mapped = array_unique([...array_keys(Modules::VERTICAL), ...array_values(Modules::BASE_MODULE_PAGES)]);
        sort($mapped);

        $modules = array_column(Module::cases(), 'value');
        sort($modules);

        $this->assertSame($modules, $mapped, 'A new module needs its classes in Tests\Feature\Architecture\Modules.');
    }

    public function test_every_route_of_a_module_sits_behind_its_flag()
    {
        $wrong = [];
        $seen = [];

        foreach ($this->routes() as [$label, $controller, $gates]) {
            $module = $this->controllers()[$controller] ?? null;

            if ($module === null) {
                continue;
            }

            $seen[$module] = true;

            if ($gates !== [$module]) {
                $wrong[] = "{$label}: ".($gates === [] ? 'no module gate' : 'module:'.implode(', module:', $gates))." instead of module:{$module}";
            }
        }

        $modules = array_values(array_unique($this->controllers()));
        $routed = array_keys($seen);
        sort($modules);
        sort($routed);

        $this->assertSame([], $wrong);
        $this->assertSame($modules, $routed, 'Every module has routes.');
    }

    public function test_only_module_routes_sit_behind_a_module_flag()
    {
        $wrong = [];

        foreach ($this->routes() as [$label, $controller, $gates]) {
            foreach ($gates as $gate) {
                if (($this->controllers()[$controller] ?? null) !== $gate) {
                    $wrong[] = "{$label}: module:{$gate} on ".($controller ?? 'a closure');
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    /**
     * Module controllers, by class: those of the vertical modules plus the
     * pages of the base module.
     *
     * @return array<class-string, string>
     */
    private function controllers(): array
    {
        $controllers = Modules::BASE_MODULE_PAGES;

        foreach (Modules::VERTICAL as $module => $classes) {
            foreach ($classes as $class) {
                if (is_subclass_of($class, Controller::class)) {
                    $controllers[$class] = $module;
                }
            }
        }

        return $controllers;
    }

    /**
     * Every route: a label, its controller class (null for closures) and the
     * modules it is gated on.
     *
     * @return list<array{string, ?string, list<string>}>
     */
    private function routes(): array
    {
        return collect(Router::getRoutes()->getRoutes())
            ->map(fn (Route $route) => [
                implode('|', $route->methods()).' '.$route->uri(),
                $route->getControllerClass(),
                collect($route->gatherMiddleware())
                    ->filter(fn ($middleware) => is_string($middleware) && str_starts_with($middleware, 'module:'))
                    ->map(fn (string $middleware) => substr($middleware, strlen('module:')))
                    ->values()
                    ->all(),
            ])
            ->all();
    }
}
