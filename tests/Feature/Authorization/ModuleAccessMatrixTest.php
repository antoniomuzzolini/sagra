<?php

namespace Tests\Feature\Authorization;

use App\Enums\OrderItemStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\Till;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may do what in Forniture, Cassa and Comande (ADR-005, D27): each
 * actor of AccessFixture on the records of the current Cucina and of the
 * past one. The format is in ChecksAccess.
 *
 * @see docs/review/03-roadmap.md step 0.3
 */
class ModuleAccessMatrixTest extends TestCase
{
    use AccessFixture;
    use ChecksAccess;
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string, Closure, array<string, mixed>}>
     */
    public static function routes(): array
    {
        $none = fn (array $r) => [];
        $supply = fn (array $r) => ['type' => 'purchase', 'description' => 'Gas', 'area_id' => $r['area']->id];
        $till = fn (array $r) => ['name' => 'Cassa nuova', 'area_id' => $r['area']->id];
        $supplier = fn (array $r) => ['name' => 'Fornitore rinominato'];
        $unpaid = fn (array $r) => ['paid' => false];
        // A record of the association, not of an area or an edition.
        $organizerOnly = ['organizer' => 302, 'cucina' => 403, 'bar' => 403, 'ex' => 403, 'volunteer' => 403, 'stranger' => 404];
        $page = fn (int|array $ex) => ['organizer' => 200, 'cucina' => 200, 'bar' => 200, 'ex' => $ex, 'volunteer' => 403, 'stranger' => 200];
        // A write on a record of the area: its manager and the organizer. A
        // role of an edition that closed reads its records (D27).
        $areaWrite = fn () => [
            'organizer' => [302, 302],
            'cucina' => [302, 404],
            'bar' => [404, 404],
            'ex' => [404, 403],
            'volunteer' => [403, 403],
            'stranger' => [404, 404],
        ];
        // A new record of the current event, tied to the area by the body.
        $areaCreate = fn (string $field, int|string $other = 404, ?int $exCurrent = null) => [
            'organizer' => [302, "invalid:{$field}"],
            'cucina' => [302, "invalid:{$field}"],
            'bar' => [$other, "invalid:{$field}"],
            'ex' => [$exCurrent ?? "invalid:{$field}", 403],
            'volunteer' => [403, 403],
            'stranger' => [404, 404],
        ];

        return [
            // Forniture.
            'GET forniture' => ['get', 'forniture', $none, $page(200)],
            'POST supplies' => ['post', 'supplies', $supply, $areaCreate('area_id')],
            'PUT supplies/{supply}' => ['put', 'supplies/{supply}', $supply, $areaWrite()],
            'DELETE supplies/{supply}' => ['delete', 'supplies/{supply}', $none, $areaWrite()],
            'POST supplies/{supply}/attachments' => ['post', 'supplies/{supply}/attachments', fn (array $r) => [
                'file' => UploadedFile::fake()->create('ricevuta.pdf', 10, 'application/pdf'),
            ], $areaWrite()],
            'GET supply-attachments/{attachment}' => ['get', 'supply-attachments/{attachment}', $none, [
                'organizer' => [200, 200],
                'cucina' => [200, 404],
                'bar' => [404, 404],
                'ex' => [404, 200],
                'volunteer' => [403, 403],
                'stranger' => [404, 404],
            ]],
            'DELETE supply-attachments/{attachment}' => ['delete', 'supply-attachments/{attachment}', $none, $areaWrite()],
            'POST suppliers' => ['post', 'suppliers', fn (array $r) => ['name' => 'Fornitore nuovo'], [
                'organizer' => 302, 'cucina' => 302, 'bar' => 302, 'ex' => 403, 'volunteer' => 403, 'stranger' => 302,
            ]],
            // Any staff adds a supplier; editing and removing are the
            // organizer's (step 1.1).
            'PUT suppliers/{supplier}' => ['put', 'suppliers/{supplier}', $supplier, $organizerOnly],
            'DELETE suppliers/{supplier}' => ['delete', 'suppliers/{supplier}', $none, $organizerOnly],

            // Cassa: selling is open to any staff of the current event, while
            // their edition is open (D27).
            'GET cassa' => ['get', 'cassa', $none, $page(403)],
            // What the till took (step 4.4): the organizer's.
            'GET cassa/riepilogo' => ['get', 'cassa/riepilogo', $none,
                ['organizer' => 200, 'cucina' => 403, 'bar' => 403, 'ex' => 403, 'volunteer' => 403, 'stranger' => 200]],
            // The connection data of the current event (step 3.2): the
            // organizer's; with no event, nothing to download.
            'GET cassa/connessione.csv' => ['get', 'cassa/connessione.csv', $none,
                ['organizer' => 200, 'cucina' => 403, 'bar' => 403, 'ex' => 403, 'volunteer' => 403, 'stranger' => 404]],
            // What a till or a kitchen screen counted (step 3.2): any staff,
            // for an event of its association.
            'POST telemetry/pos' => ['post', 'telemetry/pos', fn (array $r) => [
                'event_id' => $r['event']->id, 'page' => 'cassa', 'till_id' => $r['till']->id, 'device' => '0a1b2c3d',
                'requests' => 1, 'network_errors' => 0, 'slow_requests' => 0, 'expired_sessions' => 0, 'server_errors' => 0,
                'first_seconds_ago' => 60, 'last_seconds_ago' => 60,
            ], ['organizer' => 204, 'cucina' => 204, 'bar' => 204, 'ex' => 204, 'volunteer' => 403, 'stranger' => 'invalid:event_id']],
            // RegisterOrder asks the Policy first (D23): who no longer sells
            // is refused before the items are read.
            'POST orders' => ['post', 'orders', fn (array $r) => ['items' => [['product_id' => $r['product']->id, 'quantity' => 1]], 'paid' => true],
                $areaCreate('items.0.product_id', 302, 403)],
            // The payment of an order (step 1.1): at a till of an area, its
            // manager; at a till with no area, the organizer only; with no
            // till, anyone with a role in the order's event.
            'PUT orders/{order}' => ['put', 'orders/{order}', $unpaid, [
                'organizer' => [302, 302],
                'cucina' => [302, 403],
                'bar' => [403, 403],
                'ex' => [403, 403],
                'volunteer' => [403, 403],
                'stranger' => [404, 404],
            ]],
            'PUT orders/{eventOrder}' => ['put', 'orders/{eventOrder}', $unpaid, [
                'organizer' => [302, 302],
                'cucina' => [403, 403],
                'bar' => [403, 403],
                'ex' => [403, 403],
                'volunteer' => [403, 403],
                'stranger' => [404, 404],
            ]],
            'PUT orders/{looseOrder}' => ['put', 'orders/{looseOrder}', $unpaid, [
                'organizer' => [302, 302],
                'cucina' => [302, 403],
                'bar' => [302, 403],
                'ex' => [403, 403],
                'volunteer' => [403, 403],
                'stranger' => [404, 404],
            ]],
            'POST current-till' => ['post', 'current-till', fn (array $r) => ['till_id' => $r['till']->id], [
                'organizer' => [302, 'invalid:till_id'],
                'cucina' => [302, 'invalid:till_id'],
                'bar' => [302, 'invalid:till_id'],
                'ex' => ['invalid:till_id', 403],
                'volunteer' => [403, 403],
                'stranger' => ['invalid:till_id', 'invalid:till_id'],
            ]],
            'POST tills' => ['post', 'tills', $till, $areaCreate('area_id')],
            'PUT tills/{till}' => ['put', 'tills/{till}', $till, $areaWrite()],
            'DELETE tills/{spareTill}' => ['delete', 'tills/{spareTill}', $none, $areaWrite()],
            // A till with orders stays (step 1.1): who may delete it is told
            // why not, the others don't reach the check.
            'DELETE tills/{till}' => ['delete', 'tills/{till}', $none, [
                'organizer' => ['invalid:till', 'invalid:till'],
                'cucina' => ['invalid:till', 404],
                'bar' => [404, 404],
                'ex' => [404, 403],
                'volunteer' => [403, 403],
                'stranger' => [404, 404],
            ]],
            'PUT tills/{till}/menu' => ['put', 'tills/{till}/menu', fn (array $r) => ['products' => [$r['product']->id]], $areaWrite()],

            // Comande.
            'GET comande' => ['get', 'comande', $none, $page(403)],
            'PUT order-items/{item}' => ['put', 'order-items/{item}', fn (array $r) => ['status' => 'ready'], $areaWrite()],
        ];
    }

    /**
     * @return array<string, array{string, string, Closure, string, ?string, int|string, int|string, ?string}>
     */
    public static function matrix(): array
    {
        return self::cells(self::routes());
    }

    #[DataProvider('matrix')]
    public function test_each_actor_gets_the_frozen_outcome(string $method, string $uri, Closure $body, string $actor, ?string $set, int|string $now, int|string $target, ?string $step)
    {
        // Selling happens at the set's till, as after choosing it on the
        // page: with no choice the sale goes to the event's first till.
        $this->withSession(['current_till_id' => $this->sets[$set ?? 'cucina']['till']->id]);

        $this->assertCell($method, $uri, $body, $actor, $set, $now, $target, $step);
    }

    public function test_every_target_names_the_step_that_changes_it()
    {
        $this->assertTargetsNameAStep(self::matrix());
    }

    // The kitchen screen of an area manager.

    public function test_the_kitchen_shows_only_the_lines_of_the_managers_areas_in_the_current_event()
    {
        $this->actingAs($this->actors['cucina'])->get('/comande')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('areas', fn ($areas) => collect($areas)->pluck('name')->all() === ['Cucina'])
                ->where('areaId', $this->sets['cucina']['area']->id)
                ->where('items', fn ($items) => collect($items)->pluck('id')->all() === [$this->sets['cucina']['item']->id]));
    }

    public function test_the_kitchen_of_another_area_is_not_found_for_a_manager()
    {
        $this->actingAs($this->actors['cucina'])
            ->get('/comande?area='.$this->sets['bar']['area']->id)
            ->assertNotFound();
    }

    public function test_the_organizer_sees_the_kitchen_of_every_area_of_the_current_event()
    {
        $this->actingAs($this->actors['organizer'])->get('/comande?area='.$this->sets['bar']['area']->id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('areas', fn ($areas) => collect($areas)->pluck('name')->sort()->values()->all() === ['Bar', 'Cucina'])
                ->where('items', fn ($items) => collect($items)->pluck('id')->all() === [$this->sets['bar']['item']->id]));
    }

    // The rows of the table of step 9.4 (past role), one test each, on the
    // effect: step 1.1 inverted two of them, step 9.4 the others.

    /**
     * Was test_bug_adr005_past_role_opens_cassa.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_does_not_open_cassa()
    {
        $this->actingAs($this->actors['ex'])->get('/cassa')->assertForbidden();
    }

    /**
     * Was test_bug_adr005_past_role_opens_comande.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_does_not_open_comande()
    {
        $this->actingAs($this->actors['ex'])->get('/comande')->assertForbidden();
    }

    /**
     * Was test_bug_adr005_past_role_creates_orders.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_creates_no_orders()
    {
        $orders = Order::where('event_id', $this->sets['past']['event']->id);
        $before = $orders->count();

        $this->withSession(['current_till_id' => $this->sets['past']['till']->id]);
        $this->send($this->actors['ex'], 'post', 'orders', [], [
            'items' => [['product_id' => $this->sets['past']['product']->id, 'quantity' => 1]],
        ])->assertForbidden();

        $this->assertSame($before, $orders->count());
    }

    /**
     * Was test_bug_adr005_past_role_toggles_paid_on_its_past_orders.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_cannot_toggle_paid_on_its_past_orders()
    {
        foreach (['order', 'looseOrder'] as $order) {
            $this->send($this->actors['ex'], 'put', "orders/{{$order}}", $this->sets['past'], ['paid' => false])->assertForbidden();

            $this->assertTrue($this->sets['past'][$order]->fresh()->paid, $order);
        }
    }

    /**
     * A row of the table of step 9.4 that step 1.1 inverted. Was
     * test_bug_adr005_past_role_toggles_paid_on_current_orders.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_a_past_role_cannot_toggle_paid_on_current_orders()
    {
        $this->send($this->actors['ex'], 'put', 'orders/{order}', $this->sets['cucina'], ['paid' => false])->assertForbidden();

        $this->assertTrue($this->sets['cucina']['order']->fresh()->paid);
    }

    /**
     * Was test_bug_adr005_past_role_creates_tills.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_creates_no_tills()
    {
        $this->send($this->actors['ex'], 'post', 'tills', [], ['name' => 'Cassa nuova', 'area_id' => $this->sets['past']['area']->id])
            ->assertForbidden();

        $this->assertFalse(Till::where('name', 'Cassa nuova')->exists());
    }

    /**
     * Was test_bug_adr005_past_role_edits_its_past_tills.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_edits_none_of_its_past_tills()
    {
        $name = $this->sets['past']['till']->name;
        $this->send($this->actors['ex'], 'put', 'tills/{till}', $this->sets['past'], ['name' => 'Cassa rinominata', 'area_id' => $this->sets['past']['area']->id])
            ->assertForbidden();

        $this->assertSame($name, $this->sets['past']['till']->fresh()->name);
    }

    /**
     * Was test_bug_adr005_past_role_creates_supplies.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_creates_no_supplies()
    {
        $this->send($this->actors['ex'], 'post', 'supplies', [], ['type' => 'purchase', 'description' => 'Gas nuovo', 'area_id' => $this->sets['past']['area']->id])
            ->assertForbidden();

        $this->assertFalse(Supply::where('description', 'Gas nuovo')->exists());
    }

    /**
     * Was test_bug_adr005_past_role_edits_its_past_supplies.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_edits_none_of_its_past_supplies()
    {
        $description = $this->sets['past']['supply']->description;
        $this->send($this->actors['ex'], 'put', 'supplies/{supply}', $this->sets['past'], ['type' => 'purchase', 'description' => 'Gas corretto', 'area_id' => $this->sets['past']['area']->id])
            ->assertForbidden();

        $this->assertSame($description, $this->sets['past']['supply']->fresh()->description);
    }

    /**
     * Forniture of an edition that closed, in read only (D27): its
     * supplies and the suppliers, and the attachments to download.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_reads_forniture_of_its_past_edition()
    {
        $this->actingAs($this->actors['ex'])->get('/forniture')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('eventContext.current.readOnly', true)
                ->where('supplies', fn ($supplies) => collect($supplies)->pluck('id')->all() === [$this->sets['past']['supply']->id])
                ->where('suppliers.0.name', 'Fornitore'));
        $this->actingAs($this->actors['ex'])->get(route('supply-attachments.download', $this->sets['past']['attachment']))->assertOk();
    }

    /**
     * Was test_bug_adr005_past_role_creates_suppliers.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_creates_no_suppliers()
    {
        $this->send($this->actors['ex'], 'post', 'suppliers', [], ['name' => 'Fornitore nuovo'])->assertForbidden();

        $this->assertFalse(Supplier::where('name', 'Fornitore nuovo')->exists());
    }

    /**
     * A row of the table of step 9.4 that step 1.1 inverted: editing a
     * supplier is the organizer's. Was test_bug_adr005_past_role_edits_suppliers.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_a_past_role_cannot_edit_suppliers()
    {
        $this->send($this->actors['ex'], 'put', 'suppliers/{supplier}', ['supplier' => $this->supplier], ['name' => 'Rinominato'])
            ->assertForbidden();

        $this->assertSame('Fornitore', $this->supplier->fresh()->name);
    }

    /**
     * The Bar's manager doesn't touch the payment of an order of the
     * Cucina's till, nor of the past edition; the Cucina's manager does.
     * Was test_bug_adr005_any_staff_can_toggle_paid_on_any_order.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_only_the_manager_of_the_tills_area_toggles_paid()
    {
        foreach (['cucina', 'past'] as $set) {
            $this->send($this->actors['bar'], 'put', 'orders/{order}', $this->sets[$set], ['paid' => false])->assertForbidden();

            $this->assertTrue($this->sets[$set]['order']->fresh()->paid, $set);
        }

        $this->send($this->actors['cucina'], 'put', 'orders/{order}', $this->sets['cucina'], ['paid' => false])->assertRedirect();
        $this->assertFalse($this->sets['cucina']['order']->fresh()->paid);
    }

    /**
     * An order at a till with no area is the organizer's; one with no till
     * is open to a role in its event.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_the_payment_without_an_area_or_a_till()
    {
        $this->send($this->actors['cucina'], 'put', 'orders/{eventOrder}', $this->sets['cucina'], ['paid' => false])->assertForbidden();
        $this->assertTrue($this->sets['cucina']['eventOrder']->fresh()->paid);

        $this->send($this->actors['organizer'], 'put', 'orders/{eventOrder}', $this->sets['cucina'], ['paid' => false])->assertRedirect();
        $this->assertFalse($this->sets['cucina']['eventOrder']->fresh()->paid);

        $this->send($this->actors['bar'], 'put', 'orders/{looseOrder}', $this->sets['cucina'], ['paid' => false])->assertRedirect();
        $this->assertFalse($this->sets['cucina']['looseOrder']->fresh()->paid);
    }

    /**
     * Was test_bug_adr005_any_staff_can_edit_and_delete_suppliers.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_only_the_organizer_edits_and_deletes_suppliers()
    {
        $records = ['supplier' => $this->supplier];

        $this->send($this->actors['bar'], 'put', 'suppliers/{supplier}', $records, ['name' => 'Rinominato dal bar'])->assertForbidden();
        $this->send($this->actors['bar'], 'delete', 'suppliers/{supplier}', $records)->assertForbidden();
        $this->assertSame('Fornitore', $this->supplier->fresh()->name);

        // Adding stays open to any staff.
        $this->send($this->actors['bar'], 'post', 'suppliers', [], ['name' => 'Fornitore del bar'])->assertSessionHasNoErrors();
        $this->assertTrue(Supplier::where('name', 'Fornitore del bar')->exists());

        $this->send($this->actors['organizer'], 'put', 'suppliers/{supplier}', $records, ['name' => 'Rinominato'])->assertSessionHasNoErrors();
        $this->assertSame('Rinominato', $this->supplier->fresh()->name);
        $this->send($this->actors['organizer'], 'delete', 'suppliers/{supplier}', $records)->assertRedirect();
        $this->assertModelMissing($this->supplier);
    }

    /**
     * Who may delete a till is told why a till with orders stays; the
     * spare one goes.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_a_till_with_orders_stays()
    {
        $this->send($this->actors['cucina'], 'delete', 'tills/{till}', $this->sets['cucina'])
            ->assertSessionHasErrors(['till' => "La cassa «Cassa Cucina» ha già degli ordini, quindi non si può eliminare: ogni ordine resta legato alla cassa che l'ha battuto."]);
        $this->assertModelExists($this->sets['cucina']['till']);
        $this->assertSame($this->sets['cucina']['till']->id, $this->sets['cucina']['order']->fresh()->till_id);

        $this->send($this->actors['cucina'], 'delete', 'tills/{spareTill}', $this->sets['cucina'])->assertSessionHasNoErrors();
        $this->assertModelMissing($this->sets['cucina']['spareTill']);
    }

    public function test_the_kitchen_line_moves_on_for_its_area_manager()
    {
        $this->send($this->actors['cucina'], 'put', 'order-items/{item}', $this->sets['cucina'], ['status' => 'ready'])->assertRedirect();

        $this->assertSame(OrderItemStatus::Ready, OrderItem::find($this->sets['cucina']['item']->id)->status);
    }
}
