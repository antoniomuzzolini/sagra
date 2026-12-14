<?php

namespace Tests\Feature\Architecture;

use App\Models\Area;
use App\Models\ManualNotice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Till;
use App\Policies\AreaPolicy;
use App\Policies\ManualNoticePolicy;
use App\Policies\OrderItemPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ProductPolicy;
use App\Policies\ShiftPolicy;
use App\Policies\ShiftSignupPolicy;
use App\Policies\SupplierPolicy;
use App\Policies\SupplyAttachmentPolicy;
use App\Policies\SupplyPolicy;
use App\Policies\TillPolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Tests\TestCase;

/**
 * Who may act on a record is its Policy's (ADR-005): the core registers
 * the Policies of its records (step 9.3), each module those of its own
 * (step 9.2), and the controllers and Actions ask the Gate rather than
 * check the association, the area or the roles themselves.
 *
 * The scan reads PHP tokens, so comments and strings don't count.
 *
 * @see docs/review/03-roadmap.md steps 9.2, 9.3, 9.4 and 10.3
 */
class AccessIsDecidedByPoliciesTest extends TestCase
{
    /**
     * The checks a Policy makes: the association (Controller), the area
     * and the roles (Access, Person), also while the role's edition is
     * open (step 9.4).
     */
    private const OWN_CHECKS = ['authorizeTenant', 'managesArea', 'managedAreaIds', 'managesAnyArea', 'runsArea', 'runsAnyArea', 'worksIn', 'roles'];

    /**
     * The checks still made outside a Policy: how many of each, by file.
     * The list only shrinks: a Policy that takes one over removes it here.
     */
    private const KNOWN = [
        // Where to land after the login: no one is let in or kept out by it.
        'app/Http/Controllers/Auth/AuthenticatedSessionController.php' => ['->managesAnyArea()' => 1],
        // The organizer's pages of the people: their Policies are not in
        // steps 9.2–9.4, and a person is not scoped to the association
        // (step 10.3). The editions' are: one of another association is not
        // found.
        'app/Http/Controllers/Controller.php' => ['function authorizeTenant()' => 1],
        'app/Http/Controllers/PersonController.php' => ['->authorizeTenant()' => 4],
        // "Your areas" on /me lists the areas you run: no one is let in or
        // kept out by it.
        'app/Http/Controllers/Volunteer/HomeController.php' => ['->managedAreaIds()' => 1],
        // A manager adds a person to the association: the people's Policies
        // are not in steps 9.2–9.4.
        'app/Http/Controllers/Volunteer/ManagerPeopleController.php' => ['->managesAnyArea()' => 1, '->runsAnyArea()' => 1],
    ];

    public function test_each_record_has_its_policy()
    {
        $this->assertSame([
            Area::class => AreaPolicy::class,
            ManualNotice::class => ManualNoticePolicy::class,
            Order::class => OrderPolicy::class,
            OrderItem::class => OrderItemPolicy::class,
            Product::class => ProductPolicy::class,
            Shift::class => ShiftPolicy::class,
            ShiftSignup::class => ShiftSignupPolicy::class,
            Supplier::class => SupplierPolicy::class,
            Supply::class => SupplyPolicy::class,
            SupplyAttachment::class => SupplyAttachmentPolicy::class,
            Till::class => TillPolicy::class,
        ], collect(Gate::policies())->sortKeys()->all());
    }

    public function test_a_policy_is_of_the_module_of_its_record_and_every_policy_is_registered()
    {
        foreach (Gate::policies() as $model => $policy) {
            // null for both: a record of the core has its Policy in the core.
            $this->assertSame($this->moduleOf($model), $this->moduleOf($policy), "{$policy} is not in the module of {$model}.");
        }

        $policies = collect(glob(app_path('Policies/*.php')))
            ->map(fn (string $file) => 'App\\Policies\\'.basename($file, '.php'))
            ->reject(fn (string $class) => (new ReflectionClass($class))->isAbstract())
            ->sort()->values()->all();

        $this->assertSame($policies, collect(Gate::policies())->values()->sort()->values()->all());
    }

    public function test_controllers_and_actions_leave_the_checks_to_the_policies()
    {
        $files = $this->controllersAndActions();

        $modules = collect(Modules::VERTICAL)->flatten()
            ->filter(fn (string $class) => str_starts_with($class, 'App\\Http\\Controllers\\') || str_starts_with($class, 'App\\Actions\\'))
            ->map(fn (string $class) => (new ReflectionClass($class))->getFileName());
        $this->assertGreaterThan(5, $modules->count());
        $this->assertSame([], $modules->diff($files)->values()->all(), 'The scan misses a module class.');

        $found = $files
            ->mapWithKeys(fn (string $file) => [
                str_replace(base_path().'/', '', $file) => array_count_values(array_map(
                    fn (string $violation) => explode(' ', $violation, 2)[1],
                    $this->violations($file),
                )),
            ])
            ->filter()
            ->sortKeys()
            ->all();

        $this->assertSame(self::KNOWN, $found);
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
            $changes = $access->runsArea($areaId);
            $sells = Access::forActor($person)->worksIn($eventId);
            $roles = $person->roles()->get();
            $manages = $access->managesAnyArea();
            $runs = $access->runsAnyArea();
            Gate::authorize('update', $till);
            $label = 'managesArea';
            function authorizeArea(?int $areaId): void {}
            PHP);

        try {
            $this->assertSame([
                '3 ->authorizeTenant()',
                '4 ->managesArea()',
                '5 ->managedAreaIds()',
                '6 ->runsArea()',
                '7 ->worksIn()',
                '8 ->roles()',
                '9 ->managesAnyArea()',
                '10 ->runsAnyArea()',
                '13 function authorizeArea()',
            ], array_map(fn (string $v) => substr($v, strlen($file) + 1), $this->violations($file)));
        } finally {
            unlink($file);
        }
    }

    /**
     * @return Collection<int, string> the files of every controller and Action
     */
    private function controllersAndActions(): Collection
    {
        return collect([app_path('Http/Controllers'), app_path('Actions')])
            ->flatMap(fn (string $dir) => iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir))))
            ->map(fn ($file) => (string) $file)
            ->filter(fn (string $file) => str_ends_with($file, '.php'))
            ->sort()->values();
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
