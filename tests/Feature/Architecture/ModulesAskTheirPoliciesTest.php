<?php

namespace Tests\Feature\Architecture;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Till;
use App\Policies\OrderItemPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ProductPolicy;
use App\Policies\SupplierPolicy;
use App\Policies\SupplyAttachmentPolicy;
use App\Policies\SupplyPolicy;
use App\Policies\TillPolicy;
use Illuminate\Support\Facades\Gate;
use PhpToken;
use ReflectionClass;
use Tests\TestCase;

/**
 * Who may act on a module's records is its Policies' (ADR-005, step 9.2):
 * each module registers them for its records, and its controllers and
 * Actions ask the Gate rather than check the association, the area or the
 * roles themselves.
 *
 * The scan reads PHP tokens, so comments and strings don't count.
 *
 * @see docs/review/03-roadmap.md step 9.2
 */
class ModulesAskTheirPoliciesTest extends TestCase
{
    /**
     * The checks a Policy makes: the association (Controller), the area
     * and the roles (Access, Person).
     */
    private const OWN_CHECKS = ['authorizeTenant', 'managesArea', 'managedAreaIds', 'hasRoleIn', 'roles'];

    public function test_each_record_of_a_module_has_its_policy()
    {
        $this->assertSame([
            Order::class => OrderPolicy::class,
            OrderItem::class => OrderItemPolicy::class,
            Product::class => ProductPolicy::class,
            Supplier::class => SupplierPolicy::class,
            Supply::class => SupplyPolicy::class,
            SupplyAttachment::class => SupplyAttachmentPolicy::class,
            Till::class => TillPolicy::class,
        ], collect(Gate::policies())->sortKeys()->all());
    }

    public function test_a_policy_is_of_the_module_of_its_record_and_every_policy_is_registered()
    {
        foreach (Gate::policies() as $model => $policy) {
            $this->assertNotNull($this->moduleOf($model), "{$model} is in no module.");
            $this->assertSame($this->moduleOf($model), $this->moduleOf($policy), "{$policy} is not in the module of {$model}.");
        }

        $policies = collect(glob(app_path('Policies/*.php')))
            ->map(fn (string $file) => 'App\\Policies\\'.basename($file, '.php'))
            ->reject(fn (string $class) => (new ReflectionClass($class))->isAbstract())
            ->sort()->values()->all();

        $this->assertSame($policies, collect(Gate::policies())->values()->sort()->values()->all());
    }

    public function test_module_controllers_and_actions_leave_the_checks_to_the_policies()
    {
        $files = collect(Modules::VERTICAL)->flatten()
            ->filter(fn (string $class) => str_starts_with($class, 'App\\Http\\Controllers\\') || str_starts_with($class, 'App\\Actions\\'))
            ->map(fn (string $class) => (new ReflectionClass($class))->getFileName())
            ->values();

        $this->assertGreaterThan(5, $files->count());
        $this->assertSame([], $files->flatMap(fn (string $file) => $this->violations($file))->all());
    }

    public function test_the_scan_finds_each_check_of_its_own()
    {
        $file = tempnam(sys_get_temp_dir(), 'policy-scan-');
        file_put_contents($file, <<<'PHP'
            <?php
            // $this->authorizeTenant($till) in a comment is fine.
            $this->authorizeTenant($till);
            abort_unless($access->managesArea($areaId), 404);
            $ids = $person->managedAreaIds();
            $sells = Access::forActor($person)->hasRoleIn($eventId);
            $roles = $person->roles()->get();
            Gate::authorize('update', $till);
            $label = 'managesArea';
            function authorizeArea(?int $areaId): void {}
            PHP);

        try {
            $this->assertSame([
                '3 ->authorizeTenant()',
                '4 ->managesArea()',
                '5 ->managedAreaIds()',
                '6 ->hasRoleIn()',
                '7 ->roles()',
                '10 function authorizeArea()',
            ], array_map(fn (string $v) => substr($v, strlen($file) + 1), $this->violations($file)));
        } finally {
            unlink($file);
        }
    }

    /**
     * @return list<string> "file:line what" for each check of its own
     */
    private function violations(string $file): array
    {
        $name = str_replace(base_path().'/', '', $file);
        $tokens = array_values(array_filter(
            PhpToken::tokenize(file_get_contents($file)),
            fn (PhpToken $token) => ! $token->isIgnorable(),
        ));

        $found = [];
        foreach ($tokens as $i => $token) {
            $next = $tokens[$i + 1] ?? null;
            $call = $tokens[$i + 2] ?? null;

            if ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) && $next?->is(T_STRING)
                && in_array($next->text, self::OWN_CHECKS, true) && $call?->text === '(') {
                $found[] = "{$name}:{$token->line} ->{$next->text}()";
            }

            if ($token->is(T_FUNCTION) && $next?->is(T_STRING) && str_starts_with($next->text, 'authorize')) {
                $found[] = "{$name}:{$token->line} function {$next->text}()";
            }
        }

        return $found;
    }

    private function moduleOf(string $class): ?string
    {
        foreach (Modules::VERTICAL as $module => $classes) {
            if (in_array($class, $classes, true)) {
                return $module;
            }
        }

        return null;
    }
}
