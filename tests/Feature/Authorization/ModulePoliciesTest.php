<?php

namespace Tests\Feature\Authorization;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Person;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Till;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Policies of Forniture, Cassa and Comande (ADR-005, step 9.2), asked
 * directly: the HTTP outcomes are ModuleAccessMatrixTest's and
 * CrossTenantMatrixTest's, which the Policies leave as they were. Here are
 * the answers a route can't show (a product, behind `organizer`) and how
 * the Policies read who is asking.
 *
 * An outcome is `allow`, 403 (forbidden: also a record of the actor's
 * edition that closed, D27) or 404 (not found: a record of an area the
 * actor doesn't run). Another association's record never gets to a Policy
 * since step 10.2: the tenant scope doesn't find it (see
 * test_another_associations_records_are_not_found).
 *
 * @see docs/review/03-roadmap.md steps 9.2, 9.4 and 10.2
 */
class ModulePoliciesTest extends TestCase
{
    use AccessFixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAccessFixture();
    }

    /**
     * Each row: the actor, the ability, its arguments, the outcome. An
     * argument names a record of AccessFixture (`cucina.supply`, `supplier`),
     * an id (`cucina.area.id`), a class or null.
     *
     * @return array<string, array{string, string, list<string|null>, int|string}>
     */
    public static function decisions(): array
    {
        $rows = [
            // Forniture: the area's, the event's (no area) the organizer's.
            ['cucina', 'create', [Supply::class, 'cucina.area.id'], 'allow'],
            ['cucina', 'create', [Supply::class, 'bar.area.id'], 404],
            ['cucina', 'create', [Supply::class, null], 404],
            ['organizer', 'create', [Supply::class, null], 'allow'],
            ['cucina', 'update', ['cucina.supply'], 'allow'],
            ['bar', 'update', ['cucina.supply'], 404],
            ['volunteer', 'delete', ['cucina.supply'], 404],
            // A role of an edition that closed reads it, and changes nothing
            // (D27, step 9.4): what it doesn't see stays not found.
            ['ex', 'delete', ['past.supply'], 403],
            ['ex', 'create', [Supply::class, 'past.area.id'], 403],
            ['ex', 'create', [Supply::class, 'cucina.area.id'], 404],
            ['ex', 'create', [Supply::class, null], 404],
            ['ex', 'create', [SupplyAttachment::class, 'past.supply'], 403],
            ['ex', 'view', ['past.attachment'], 'allow'],
            ['ex', 'delete', ['past.attachment'], 403],
            ['organizer', 'delete', ['past.supply'], 'allow'],
            ['stranger', 'update', ['cucina.supply'], 404],
            ['stranger', 'create', [Supply::class, 'cucina.area.id'], 404],
            ['cucina', 'create', [SupplyAttachment::class, 'cucina.supply'], 'allow'],
            ['bar', 'create', [SupplyAttachment::class, 'cucina.supply'], 404],
            ['cucina', 'view', ['cucina.attachment'], 'allow'],
            ['bar', 'view', ['cucina.attachment'], 404],
            ['organizer', 'delete', ['bar.attachment'], 'allow'],
            ['stranger', 'delete', ['cucina.attachment'], 404],
            ['organizer', 'update', ['supplier'], 'allow'],
            ['cucina', 'update', ['supplier'], 403],
            ['cucina', 'delete', ['supplier'], 403],
            // Adding one: the organizer, or who runs an area now (D27).
            ['organizer', 'create', [Supplier::class], 'allow'],
            ['bar', 'create', [Supplier::class], 'allow'],
            ['stranger', 'create', [Supplier::class], 'allow'],
            ['ex', 'create', [Supplier::class], 403],
            ['volunteer', 'create', [Supplier::class], 403],
            // Casse: the area's, a till of no area the organizer's.
            ['cucina', 'create', [Till::class, 'cucina.area.id'], 'allow'],
            ['cucina', 'create', [Till::class, null], 404],
            ['organizer', 'create', [Till::class, null], 'allow'],
            ['cucina', 'update', ['cucina.till'], 'allow'],
            ['cucina', 'update', ['cucina.eventTill'], 404],
            ['organizer', 'update', ['cucina.eventTill'], 'allow'],
            ['bar', 'delete', ['cucina.spareTill'], 404],
            ['stranger', 'delete', ['cucina.spareTill'], 404],
            ['ex', 'create', [Till::class, 'past.area.id'], 403],
            ['ex', 'update', ['past.till'], 403],
            ['ex', 'update', ['past.eventTill'], 404],
            ['organizer', 'update', ['past.till'], 'allow'],
            // A new record goes in the actor's own current event: theirs.
            ['stranger', 'create', [Till::class, null], 'allow'],
            // The listino: the routes are the organizer's, the record too.
            ['organizer', 'update', ['cucina.product'], 'allow'],
            ['cucina', 'update', ['cucina.product'], 403],
            ['cucina', 'delete', ['cucina.product'], 403],
            // Comande: whoever runs the line's area.
            ['cucina', 'update', ['cucina.item'], 'allow'],
            ['bar', 'update', ['cucina.item'], 404],
            ['organizer', 'update', ['bar.item'], 'allow'],
            ['stranger', 'update', ['cucina.item'], 404],
            ['ex', 'update', ['past.item'], 403],
            // The kitchen screen of an edition: who works in it (D27).
            ['cucina', 'viewAny', [OrderItem::class, 'cucina.event'], 'allow'],
            ['organizer', 'viewAny', [OrderItem::class, 'past.event'], 'allow'],
            ['ex', 'viewAny', [OrderItem::class, 'past.event'], 403],
            ['bar', 'viewAny', [OrderItem::class, 'past.event'], 403],
            ['stranger', 'viewAny', [OrderItem::class, 'cucina.event'], 403],
            // Selling: the organizer and anyone with a role in the event,
            // while it is open (D27).
            ['organizer', 'create', [Order::class, 'cucina.event'], 'allow'],
            ['organizer', 'create', [Order::class, 'past.event'], 'allow'],
            ['bar', 'create', [Order::class, 'cucina.event'], 'allow'],
            ['ex', 'create', [Order::class, 'cucina.event'], 403],
            ['ex', 'create', [Order::class, 'past.event'], 403],
            ['volunteer', 'create', [Order::class, 'cucina.event'], 403],
            ['stranger', 'create', [Order::class, 'cucina.event'], 403],
            // The payment: the till's rule; with no till, the event's.
            ['cucina', 'changePayment', ['cucina.order'], 'allow'],
            ['bar', 'changePayment', ['cucina.order'], 403],
            ['cucina', 'changePayment', ['cucina.eventOrder'], 403],
            ['organizer', 'changePayment', ['cucina.eventOrder'], 'allow'],
            ['bar', 'changePayment', ['cucina.looseOrder'], 'allow'],
            ['ex', 'changePayment', ['cucina.looseOrder'], 403],
            ['ex', 'changePayment', ['past.order'], 403],
            ['ex', 'changePayment', ['past.looseOrder'], 403],
            ['organizer', 'changePayment', ['past.looseOrder'], 'allow'],
            ['volunteer', 'changePayment', ['cucina.looseOrder'], 403],
        ];

        $named = [];
        foreach ($rows as $row) {
            $arguments = implode(', ', array_map(fn (?string $a) => $a === null ? 'null' : class_basename($a), $row[2]));
            $named["{$row[0]} {$row[1]} {$arguments}"] = $row;
        }

        return $named;
    }

    /**
     * Asked in the organizer's request: the other actors' answers are their
     * own all the same (Access::forActor).
     *
     * @param  list<string|null>  $arguments
     */
    #[DataProvider('decisions')]
    public function test_the_policies_decide(string $actor, string $ability, array $arguments, int|string $outcome)
    {
        $this->inRequestOf($this->actors['organizer']);

        $response = Gate::forUser($this->actors[$actor])->inspect($ability, array_map($this->argument(...), $arguments));

        $this->assertSame($outcome, $this->outcome($response));
    }

    /**
     * Another association's records, in the stranger's request: not found,
     * so no Policy is asked. Until step 10.2 the Policies said 404 for
     * them; now the tenant scope does, before them.
     */
    public function test_another_associations_records_are_not_found()
    {
        $records = ['supplier', 'cucina.supply', 'cucina.attachment', 'cucina.till', 'cucina.eventTill', 'cucina.spareTill', 'cucina.product', 'cucina.item', 'cucina.order', 'cucina.looseOrder'];

        foreach ($records as $name) {
            $record = $this->argument($name);
            $find = fn () => $record::query()->find($record->getKey());

            $this->assertNull($this->inContextOf($this->actors['stranger'], $find), $name);
            $this->assertTrue($record->is($this->inContextOf($this->actors['organizer'], $find)), $name);
        }
    }

    public function test_a_line_of_no_area_is_nobodys_not_even_the_organizers()
    {
        $item = OrderItem::create([
            ...Arr::only($this->sets['cucina']['item']->getAttributes(), ['tenant_id', 'order_id', 'product_id', 'name', 'unit_price', 'quantity', 'status']),
            'area_id' => null,
        ]);

        $this->assertSame(404, $this->outcome(Gate::forUser($this->actors['organizer'])->inspect('update', $item)));
    }

    /**
     * The Policies ask the request's Access when the actor is the one
     * asking: what it read for the page, it doesn't read again.
     */
    public function test_in_a_request_the_policies_read_nothing_more()
    {
        // The past role on its edition: whether it is open is read with the
        // editions, once (D27).
        foreach (['cucina' => 'cucina', 'organizer' => 'cucina', 'ex' => 'past'] as $actor => $edition) {
            $person = $this->actors[$actor];
            $this->inRequestOf($person);
            $set = $this->sets[$edition];
            $set['attachment']->load('supply');
            $set['order']->load('till');
            $set['looseOrder']->load('till');

            $ask = fn () => [
                $person->can('create', [Supply::class, $set['area']->id]),
                $person->can('update', $set['supply']),
                $person->can('view', $set['attachment']),
                $person->can('update', $this->supplier),
                $person->can('create', Supplier::class),
                $person->can('update', $set['till']),
                $person->can('update', $set['product']),
                $person->can('update', $set['item']),
                $person->can('viewAny', [OrderItem::class, $set['event']]),
                $person->can('create', [Order::class, $set['event']]),
                $person->can('changePayment', $set['order']),
                $person->can('changePayment', $set['looseOrder']),
            ];
            $first = $ask();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertSame($first, $ask());
            DB::disableQueryLog();

            $this->assertSame([], DB::getQueryLog(), "{$actor}: a Policy read again.");
        }
    }

    /**
     * A request of $person, logged in: binding it gives it the guard's user
     * (AuthServiceProvider), as in the app.
     */
    private function inRequestOf(Person $person): void
    {
        $this->actingAs($person);
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session']->driver());
        $this->app->instance('request', $request);
        $this->assertSame($person, $request->user());
    }

    private function argument(?string $name): mixed
    {
        return match (true) {
            $name === null, class_exists($name) => $name,
            $name === 'supplier' => $this->supplier,
            default => data_get($this->sets, $name),
        };
    }

    private function outcome(Response $response): int|string
    {
        return $response->allowed() ? 'allow' : ($response->status() ?? 403);
    }
}
