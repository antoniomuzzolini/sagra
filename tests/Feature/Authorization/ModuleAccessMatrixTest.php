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
        $page = fn (int|array $ex) => ['organizer' => 200, 'cucina' => 200, 'bar' => 200, 'ex' => $ex, 'volunteer' => 403, 'stranger' => 200];
        // A write on a record of the area: its manager and the organizer.
        $areaWrite = fn (array $ex = [404, null]) => [
            'organizer' => [302, 302],
            'cucina' => [302, 404],
            'bar' => [404, 404],
            'ex' => [$ex[0], $ex[1] ?? self::bug(302, 403, '9.4')],
            'volunteer' => [403, 403],
            'stranger' => [404, 404],
        ];
        // A new record of the current event, tied to the area by the body.
        $areaCreate = fn (string $field, int|string $other = 404) => [
            'organizer' => [302, "invalid:{$field}"],
            'cucina' => [302, "invalid:{$field}"],
            'bar' => [$other, "invalid:{$field}"],
            'ex' => ["invalid:{$field}", self::bug(302, 403, '9.4')],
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
                'organizer' => 302, 'cucina' => 302, 'bar' => 302, 'ex' => self::bug(302, 403, '9.4'), 'volunteer' => 403, 'stranger' => 302,
            ]],
            'PUT suppliers/{supplier}' => ['put', 'suppliers/{supplier}', $supplier, [
                'organizer' => 302,
                'cucina' => self::bug(302, 403, '1.1'),
                'bar' => self::bug(302, 403, '1.1'),
                'ex' => self::bug(302, 403, '1.1'),
                'volunteer' => 403,
                'stranger' => 404,
            ]],
            'DELETE suppliers/{supplier}' => ['delete', 'suppliers/{supplier}', $none, [
                'organizer' => 302,
                'cucina' => self::bug(302, 403, '1.1'),
                'bar' => self::bug(302, 403, '1.1'),
                'ex' => self::bug(302, 403, '1.1'),
                'volunteer' => 403,
                'stranger' => 404,
            ]],

            // Cassa: selling is open to any staff of the current event.
            'GET cassa' => ['get', 'cassa', $none, $page(self::bug(200, 403, '9.4'))],
            'POST orders' => ['post', 'orders', fn (array $r) => ['items' => [['product_id' => $r['product']->id, 'quantity' => 1]], 'paid' => true],
                $areaCreate('items.0.product_id', 302)],
            'PUT orders/{order}' => ['put', 'orders/{order}', fn (array $r) => ['paid' => false], [
                'organizer' => [302, 302],
                'cucina' => [302, self::bug(302, 403, '1.1')],
                'bar' => [self::bug(302, 403, '1.1'), self::bug(302, 403, '1.1')],
                'ex' => [self::bug(302, 403, '1.1'), self::bug(302, 403, '9.4')],
                'volunteer' => [403, 403],
                'stranger' => [404, 404],
            ]],
            'POST current-till' => ['post', 'current-till', fn (array $r) => ['till_id' => $r['till']->id], [
                'organizer' => [302, 'invalid:till_id'],
                'cucina' => [302, 'invalid:till_id'],
                'bar' => [302, 'invalid:till_id'],
                'ex' => ['invalid:till_id', self::bug(302, 403, '9.4')],
                'volunteer' => [403, 403],
                'stranger' => ['invalid:till_id', 'invalid:till_id'],
            ]],
            'POST tills' => ['post', 'tills', $till, $areaCreate('area_id')],
            'PUT tills/{till}' => ['put', 'tills/{till}', $till, $areaWrite()],
            'DELETE tills/{till}' => ['delete', 'tills/{till}', $none, $areaWrite()],
            'PUT tills/{till}/menu' => ['put', 'tills/{till}/menu', fn (array $r) => ['products' => [$r['product']->id]], $areaWrite()],

            // Comande.
            'GET comande' => ['get', 'comande', $none, $page(self::bug(200, 403, '9.4'))],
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

    // Frozen bugs: one test per row of the table of step 9.4 (past role),
    // plus the two of step 1.1. Each asserts the effect, not only the status.

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_opens_cassa()
    {
        $this->actingAs($this->actors['ex'])->get('/cassa')->assertOk();
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_opens_comande()
    {
        $this->actingAs($this->actors['ex'])->get('/comande')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('items.0.id', $this->sets['past']['item']->id));
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_creates_orders()
    {
        $this->send($this->actors['ex'], 'post', 'orders', [], [
            'items' => [['product_id' => $this->sets['past']['product']->id, 'quantity' => 1]],
        ])->assertRedirect();

        $this->assertSame(2, Order::where('event_id', $this->sets['past']['event']->id)->count());
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_toggles_paid_on_its_past_orders()
    {
        $this->send($this->actors['ex'], 'put', 'orders/{order}', $this->sets['past'], ['paid' => false])->assertRedirect();

        $this->assertFalse($this->sets['past']['order']->fresh()->paid);
    }

    /**
     * A row of the table of step 9.4 that step 1.1 already inverts.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_bug_adr005_past_role_toggles_paid_on_current_orders()
    {
        $this->send($this->actors['ex'], 'put', 'orders/{order}', $this->sets['cucina'], ['paid' => false])->assertRedirect();

        $this->assertFalse($this->sets['cucina']['order']->fresh()->paid);
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_creates_tills()
    {
        $this->send($this->actors['ex'], 'post', 'tills', [], ['name' => 'Cassa nuova', 'area_id' => $this->sets['past']['area']->id])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Till::where('name', 'Cassa nuova')->where('event_id', $this->sets['past']['event']->id)->exists());
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_edits_its_past_tills()
    {
        $this->send($this->actors['ex'], 'put', 'tills/{till}', $this->sets['past'], ['name' => 'Cassa rinominata', 'area_id' => $this->sets['past']['area']->id])
            ->assertSessionHasNoErrors();

        $this->assertSame('Cassa rinominata', $this->sets['past']['till']->fresh()->name);
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_creates_supplies()
    {
        $this->send($this->actors['ex'], 'post', 'supplies', [], ['type' => 'purchase', 'description' => 'Gas nuovo', 'area_id' => $this->sets['past']['area']->id])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Supply::where('description', 'Gas nuovo')->where('event_id', $this->sets['past']['event']->id)->exists());
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_edits_its_past_supplies()
    {
        $this->send($this->actors['ex'], 'put', 'supplies/{supply}', $this->sets['past'], ['type' => 'purchase', 'description' => 'Gas corretto', 'area_id' => $this->sets['past']['area']->id])
            ->assertSessionHasNoErrors();

        $this->assertSame('Gas corretto', $this->sets['past']['supply']->fresh()->description);
    }

    /**
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_bug_adr005_past_role_creates_suppliers()
    {
        $this->send($this->actors['ex'], 'post', 'suppliers', [], ['name' => 'Fornitore nuovo'])->assertSessionHasNoErrors();

        $this->assertTrue(Supplier::where('name', 'Fornitore nuovo')->exists());
    }

    /**
     * A row of the table of step 9.4 that step 1.1 already inverts: editing
     * a supplier becomes the organizer's.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_bug_adr005_past_role_edits_suppliers()
    {
        $this->send($this->actors['ex'], 'put', 'suppliers/{supplier}', ['supplier' => $this->supplier], ['name' => 'Rinominato'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Rinominato', $this->supplier->fresh()->name);
    }

    /**
     * Any staff, here the Bar's manager, marks an order of the Cucina's till
     * as unpaid, and one of the past edition.
     *
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_bug_adr005_any_staff_can_toggle_paid_on_any_order()
    {
        foreach (['cucina', 'past'] as $set) {
            $this->send($this->actors['bar'], 'put', 'orders/{order}', $this->sets[$set], ['paid' => false])->assertRedirect();

            $this->assertFalse($this->sets[$set]['order']->fresh()->paid, $set);
        }
    }

    /**
     * @see docs/review/03-roadmap.md step 1.1
     */
    public function test_bug_adr005_any_staff_can_edit_and_delete_suppliers()
    {
        $records = ['supplier' => $this->supplier];

        $this->send($this->actors['bar'], 'put', 'suppliers/{supplier}', $records, ['name' => 'Rinominato dal bar'])->assertSessionHasNoErrors();
        $this->assertSame('Rinominato dal bar', $this->supplier->fresh()->name);

        $this->send($this->actors['bar'], 'delete', 'suppliers/{supplier}', $records)->assertRedirect();
        $this->assertModelMissing($this->supplier);
    }

    public function test_the_kitchen_line_moves_on_for_its_area_manager()
    {
        $this->send($this->actors['cucina'], 'put', 'order-items/{item}', $this->sets['cucina'], ['status' => 'ready'])->assertRedirect();

        $this->assertSame(OrderItemStatus::Ready, OrderItem::find($this->sets['cucina']['item']->id)->status);
    }
}
