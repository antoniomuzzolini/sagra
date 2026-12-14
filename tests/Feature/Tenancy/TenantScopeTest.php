<?php

namespace Tests\Feature\Tenancy;

use App\Exceptions\TenantContextException;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPaymentChange;
use App\Models\PosTelemetryReport;
use App\Models\Product;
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
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The tenant scope of the module models (ADR-003 B): a query sees the
 * association of the context, every association inside bypass(), and with
 * neither it fails closed. A new record takes the context's association.
 *
 * @see docs/review/03-roadmap.md step 10.2
 */
class TenantScopeTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function models(): array
    {
        $models = [Supplier::class, Supply::class, SupplyAttachment::class, Till::class, Product::class, Order::class, OrderItem::class, OrderPaymentChange::class, PosTelemetryReport::class];

        return collect($models)->mapWithKeys(fn (string $model) => [class_basename($model) => [$model]])->all();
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

    public function test_a_mass_update_changes_only_the_association_of_the_context()
    {
        $this->withContext($this->a['tenant']->id, false, fn () => Supply::query()->update(['notes' => 'cambiate']));

        $this->assertSame('cambiate', $this->a['supply']->fresh()->notes);
        $this->assertSame('Note mrkb', $this->b['supply']->fresh()->notes);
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
    }

    public function test_an_exists_rule_on_an_associations_table_says_the_association()
    {
        $passes = fn (int $id) => Validator::make(['id' => $id], ['id' => TenantRule::exists('suppliers')])->passes();
        [$ofA, $ofB] = [$this->a['supplier']->id, $this->b['supplier']->id];

        $this->assertSame([true, false], $this->withContext($this->a['tenant']->id, false, fn () => [$passes($ofA), $passes($ofB)]));
        $this->assertSame([false, true], $this->withContext($this->b['tenant']->id, false, fn () => [$passes($ofA), $passes($ofB)]));
        $this->assertSame([true, true], $this->withContext(null, true, fn () => [$passes($ofA), $passes($ofB)]));
        $this->assertFailsClosed(fn () => $this->withContext(null, false, fn () => TenantRule::exists('suppliers')));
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
