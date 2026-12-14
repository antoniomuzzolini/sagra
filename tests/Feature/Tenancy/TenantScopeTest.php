<?php

namespace Tests\Feature\Tenancy;

use App\Exceptions\TenantContextException;
use App\Models\Area;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Department;
use App\Models\Event;
use App\Models\MagicLink;
use App\Models\ManualNotice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPaymentChange;
use App\Models\PasswordToken;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Phase;
use App\Models\PosTelemetryReport;
use App\Models\Product;
use App\Models\RegistrationInvite;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\SubArea;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Tenant;
use App\Models\Till;
use App\Support\TenantContext;
use App\Support\TenantRule;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The tenant scope (ADR-003 B), on the module models since step 10.2 and on
 * the core ones since step 10.3: a query sees the association of the
 * context, every association inside bypass(), and with neither it fails
 * closed. A new record takes the context's association. The identities and
 * the credentials are not scoped: they are found before there is a context.
 *
 * @see docs/review/03-roadmap.md steps 10.2, 10.3 and 12
 */
class TenantScopeTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    /** The models scoped to the association: the core's, then the modules'. */
    private const SCOPED = [
        Event::class, Phase::class, Area::class, SubArea::class, Shift::class, ShiftSignup::class, PersonRole::class, Department::class, ManualNotice::class,
        Supplier::class, Supply::class, SupplyAttachment::class, Till::class, Product::class, Order::class, OrderItem::class, OrderPaymentChange::class, PosTelemetryReport::class,
    ];

    /**
     * With a tenant_id and no scope, each with its reason: identities and
     * credentials, found before there is a context (a guard, a link, a
     * token); the invite that founds an association, before it exists.
     */
    private const NOT_SCOPED = [Person::class, MagicLink::class, PasswordToken::class, RegistrationInvite::class];

    protected function setUp(): void
    {
        parent::setUp();

        // TwoTenants' areas have no department: one for each association.
        foreach ([$this->a, $this->b] as $tenant) {
            Department::factory()->create(['tenant_id' => $tenant['tenant']->id, 'name' => "Reparto {$tenant['marker']}"]);
        }
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function models(): array
    {
        return collect(self::SCOPED)->mapWithKeys(fn (string $model) => [class_basename($model) => [$model]])->all();
    }

    /**
     * Every model with a tenant_id is scoped, but the few that can't be: a
     * new model of a module is, or this fails.
     */
    public function test_every_record_of_an_association_is_scoped_but_the_identities()
    {
        $withTenant = collect(glob(app_path('Models/*.php')))
            ->map(fn (string $file) => 'App\\Models\\'.basename($file, '.php'))
            ->filter(fn (string $class) => is_subclass_of($class, Model::class) && Schema::hasColumn((new $class)->getTable(), 'tenant_id'))
            ->sort()->values();
        $scoped = $withTenant->filter(fn (string $class) => in_array(BelongsToTenant::class, class_uses_recursive($class), true));

        $this->assertSame(collect(self::SCOPED)->sort()->values()->all(), $scoped->values()->all());
        $this->assertSame(collect(self::NOT_SCOPED)->sort()->values()->all(), $withTenant->diff($scoped)->values()->all());
    }

    public function test_identities_and_credentials_are_read_without_a_context()
    {
        $this->a['volunteer']->createMagicLink();
        $this->b['volunteer']->createMagicLink();
        $this->a['organizer']->createPasswordToken();
        $this->b['organizer']->createPasswordToken();
        RegistrationInvite::issue('nuova@example.com', now()->addDay());
        $counts = fn () => [Person::query()->count(), MagicLink::query()->count(), PasswordToken::query()->count(), RegistrationInvite::query()->count(), Tenant::query()->count()];

        $this->assertSame([DB::table('people')->count(), 2, 2, 1, 2], $this->withContext(null, false, $counts));
        $this->assertSame($this->withContext(null, false, $counts), $this->withContext($this->a['tenant']->id, false, $counts));
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('models')]
    public function test_without_a_context_a_query_fails_closed(string $model)
    {
        foreach ([
            fn () => $model::query()->get(),
            fn () => $model::query()->count(),
            fn () => $model::query()->find(1),
            fn () => $model::query()->exists(),
        ] as $query) {
            $this->assertFailsClosed(fn () => $this->withContext(null, false, $query));
        }
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('models')]
    public function test_a_query_sees_the_association_of_the_context(string $model)
    {
        $table = (new $model)->getTable();
        $rows = fn (?int $tenantId) => DB::table($table)->when($tenantId, fn ($query) => $query->where('tenant_id', $tenantId))->orderBy('id')->pluck('id')->all();
        $ids = fn () => $model::query()->orderBy('id')->pluck('id')->all();

        $this->assertNotEmpty($rows($this->a['tenant']->id));
        $this->assertNotEmpty($rows($this->b['tenant']->id));
        $this->assertSame($rows($this->a['tenant']->id), $this->withContext($this->a['tenant']->id, false, $ids));
        $this->assertSame($rows($this->b['tenant']->id), $this->withContext($this->b['tenant']->id, false, $ids));
        $this->assertSame($rows(null), $this->withContext(null, true, $ids));
        // Bypass wins over the association.
        $this->assertSame($rows(null), $this->withContext($this->a['tenant']->id, true, $ids));
    }

    /**
     * Through a relation of a core model, a whereHas() and a join: the
     * condition names its table.
     */
    public function test_relations_subqueries_and_joins_see_the_association_too()
    {
        $a = $this->a['tenant']->id;

        $this->withContext($a, false, function () {
            $this->assertEquals([$this->a['supplier']->id], $this->b['tenant']->suppliers()->pluck('id')->merge($this->a['tenant']->suppliers()->pluck('id'))->all());
            $this->assertEquals([$this->a['tenant']->id], Tenant::query()->whereHas('suppliers')->pluck('id')->all());
            $this->assertEquals([$this->a['supply']->id], Supply::query()->whereHas('attachments')->pluck('id')->all());
            $this->assertEquals([$this->a['order']->id], Order::query()->join('tills', 'tills.id', '=', 'orders.till_id')->pluck('orders.id')->all());
            $this->assertEquals([$this->a['product']->id], $this->b['till']->products()->pluck('products.id')->merge($this->a['till']->products()->pluck('products.id'))->all());
        });

        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => Tenant::query()->whereHas('suppliers')->get()));
        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => $this->a['tenant']->suppliers()->get()));
    }

    /**
     * The core's: through a tenant's and a person's relations (a person is
     * not scoped, their roles are), a whereHas(), a join, an eager load.
     */
    public function test_the_cores_relations_subqueries_and_joins_see_the_association_too()
    {
        $a = $this->a['tenant']->id;

        $this->withContext($a, false, function () {
            $this->assertEquals([$this->a['event']->id, $this->a['spareEvent']->id], $this->b['tenant']->events()->orderBy('id')->pluck('id')->merge($this->a['tenant']->events()->orderBy('id')->pluck('id'))->all());
            $this->assertEquals([$this->a['managerRole']->id], $this->b['manager']->roles()->pluck('id')->merge($this->a['manager']->roles()->pluck('id'))->all());
            $this->assertEquals([$this->a['event']->id], Event::query()->whereHas('areas')->pluck('id')->all());
            $this->assertEquals([$this->a['shift']->id], Shift::query()->join('areas', 'areas.id', '=', 'shifts.area_id')->pluck('shifts.id')->all());
            $this->assertEquals([$this->a['volunteer']->id], Person::query()->whereIn('id', [$this->a['volunteer']->id, $this->b['volunteer']->id])->whereHas('signups')->pluck('id')->all());
            $this->assertEquals([[$this->a['shift']->id]], Area::query()->with('shifts')->get()->map(fn (Area $area) => $area->shifts->pluck('id')->all())->all());
        });

        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => $this->a['event']->areas()->get()));
        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => Person::query()->whereHas('roles')->get()));
    }

    public function test_a_mass_update_changes_only_the_association_of_the_context()
    {
        $this->withContext($this->a['tenant']->id, false, fn () => Supply::query()->update(['notes' => 'cambiate']));

        $this->assertSame('cambiate', $this->a['supply']->fresh()->notes);
        $this->assertSame('Note mrkb', $this->b['supply']->fresh()->notes);

        $this->withContext($this->a['tenant']->id, false, fn () => Shift::query()->update(['notes' => 'cambiate']));

        $this->assertSame('cambiate', $this->a['shift']->fresh()->notes);
        $this->assertSame('Note mrkb', $this->b['shift']->fresh()->notes);
    }

    public function test_a_new_record_takes_the_association_of_the_context()
    {
        $made = $this->withContext($this->a['tenant']->id, false, fn () => Supplier::create(['name' => 'Nuovo']));
        $this->assertSame($this->a['tenant']->id, $made->fresh()->tenant_id);

        // Saying its own association is fine too.
        $made = $this->withContext($this->a['tenant']->id, false, fn () => Supplier::create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Nuovo 2']));
        $this->assertSame($this->a['tenant']->id, $made->fresh()->tenant_id);

        // Inside bypass it keeps the association it was given.
        $made = $this->withContext(null, true, fn () => Supplier::create(['tenant_id' => $this->b['tenant']->id, 'name' => 'Nuovo 3']));
        $this->assertSame($this->b['tenant']->id, $made->fresh()->tenant_id);

        // The core's too: an edition, and an area that says its own.
        $event = $this->withContext($this->a['tenant']->id, false, fn () => Event::create(['name' => 'Nuova edizione']));
        $this->assertSame($this->a['tenant']->id, $event->fresh()->tenant_id);
        $area = $this->withContext($this->a['tenant']->id, false, fn () => Area::create(['tenant_id' => $event->tenant_id, 'event_id' => $event->id, 'name' => 'Bar', 'family' => 'food_service']));
        $this->assertSame($this->a['tenant']->id, $area->fresh()->tenant_id);
    }

    public function test_a_new_record_of_another_association_or_of_none_fails()
    {
        $before = DB::table('suppliers')->count();

        $this->assertFailsClosed(
            fn () => $this->withContext($this->a['tenant']->id, false, fn () => Supplier::create(['tenant_id' => $this->b['tenant']->id, 'name' => 'Altrui'])),
            'association',
        );
        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => Supplier::create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Senza'])));

        $this->assertSame($before, DB::table('suppliers')->count());

        // An area of B's edition, written in A's context.
        $areas = DB::table('areas')->count();
        $this->assertFailsClosed(
            fn () => $this->withContext($this->a['tenant']->id, false, fn () => Area::create(['tenant_id' => $this->b['tenant']->id, 'event_id' => $this->b['event']->id, 'name' => 'Altrui', 'family' => 'food_service'])),
            'association',
        );
        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => Event::create(['tenant_id' => $this->a['tenant']->id, 'name' => 'Senza'])));
        $this->assertSame($areas, DB::table('areas')->count());
    }

    public function test_an_exists_rule_on_an_associations_table_says_the_association()
    {
        $passes = fn (int $id) => Validator::make(['id' => $id], ['id' => TenantRule::exists('suppliers')])->passes();
        [$ofA, $ofB] = [$this->a['supplier']->id, $this->b['supplier']->id];

        $this->assertSame([true, false], $this->withContext($this->a['tenant']->id, false, fn () => [$passes($ofA), $passes($ofB)]));
        $this->assertSame([false, true], $this->withContext($this->b['tenant']->id, false, fn () => [$passes($ofA), $passes($ofB)]));
        $this->assertSame([true, true], $this->withContext(null, true, fn () => [$passes($ofA), $passes($ofB)]));
        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => TenantRule::exists('suppliers')));

        // The core's: an edition.
        $passes = fn (int $id) => Validator::make(['id' => $id], ['id' => TenantRule::exists('events')])->passes();
        [$ofA, $ofB] = [$this->a['event']->id, $this->b['event']->id];
        $this->assertSame([true, false], $this->withContext($this->a['tenant']->id, false, fn () => [$passes($ofA), $passes($ofB)]));
        $this->assertSame([false, true], $this->withContext($this->b['tenant']->id, false, fn () => [$passes($ofA), $passes($ofB)]));
    }

    /**
     * Runs $callback with the given context in place of the test's.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withContext(?int $tenantId, bool $bypass, Closure $callback): mixed
    {
        $test = app(TenantContext::class);
        $context = new TenantContext;
        $context->fromPayload(['id' => $tenantId, 'bypass' => $bypass]);
        app()->instance(TenantContext::class, $context);

        try {
            return $callback();
        } finally {
            app()->instance(TenantContext::class, $test);
        }
    }

    private function assertFailsClosed(Closure $callback, string $message = 'No association'): void
    {
        try {
            $callback();
        } catch (TenantContextException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }

        $this->fail('It ran without failing.');
    }
}
