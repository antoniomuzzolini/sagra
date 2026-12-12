<?php

namespace Tests\Feature\Tenancy;

use App\Models\Person;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * No person of association B can read or change a record of association A,
 * whatever the route (ADR-003). Route model binding is not bound to the
 * tenant: each controller checks it by hand, so every route with an id is
 * listed here, and a new route without an entry is a failure.
 *
 * Each route also runs as A's own person, with the same body: the request
 * goes through. So B's refusal comes from the tenant check, never from a
 * wrong URL, an invalid body or a module switched off.
 *
 * @see docs/review/03-roadmap.md step 0.2
 */
class CrossTenantMatrixTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    protected function setUp(): void
    {
        parent::setUp(); // builds the two tenants (setUpTwoTenants)

        Notification::fake();
    }

    /**
     * Every route with an id in its path, as METHOD uri. In the uri, {key}
     * stands for the fixture record `key` of the tenant the route is called
     * on. The body is built from the same fixture. The last field is who
     * runs the route in their own tenant.
     *
     * @return array<string, array{string, string, Closure, string}>
     */
    public static function routes(): array
    {
        $none = fn (array $t) => [];
        $shift = fn (array $t) => ['date' => $t['day'], 'start_time' => '10:00', 'end_time' => '12:00', 'needed_people' => 2];

        return [
            // Events and areas (organizer).
            'GET events/{event}' => ['get', 'events/{event}', $none, 'organizer'],
            'PUT events/{event}' => ['put', 'events/{event}', fn (array $t) => [
                'name' => 'Sagra rinominata',
                'phases' => [['type' => 'service', 'starts_on' => $t['day'], 'ends_on' => $t['day']]],
            ], 'organizer'],
            'DELETE events/{event}' => ['delete', 'events/{spareEvent}', $none, 'organizer'],
            'POST events/{event}/areas' => ['post', 'events/{event}/areas', fn (array $t) => ['name' => 'Bar', 'family' => 'food_service'], 'organizer'],
            'PUT events/{event}/modules' => ['put', 'events/{event}/modules', fn (array $t) => ['modules' => ['shifts']], 'organizer'],
            'POST events/{event}/replicate' => ['post', 'events/{event}/replicate', fn (array $t) => ['name' => 'Sagra replicata', 'starts_on' => '2030-07-01'], 'organizer'],
            'PUT areas/{area}' => ['put', 'areas/{area}', fn (array $t) => ['name' => 'Cucina nuova', 'family' => 'food_service'], 'organizer'],
            'DELETE areas/{area}' => ['delete', 'areas/{area}', $none, 'organizer'],
            'POST areas/{area}/managers' => ['post', 'areas/{area}/managers', fn (array $t) => ['person_id' => $t['candidate']->id], 'organizer'],
            'POST areas/{area}/shifts' => ['post', 'areas/{area}/shifts', $shift, 'organizer'],
            'DELETE areas/{area}/shifts/day/{day}' => ['delete', 'areas/{area}/shifts/day/{day}', $none, 'organizer'],
            'POST areas/{area}/shifts/replicate-day' => ['post', 'areas/{area}/shifts/replicate-day', fn (array $t) => [
                'source_date' => $t['day'],
                'target_date' => today()->addWeeks(2)->toDateString(),
            ], 'organizer'],
            'POST areas/{area}/sub-areas' => ['post', 'areas/{area}/sub-areas', fn (array $t) => ['name' => 'Friggitoria'], 'organizer'],
            'PUT sub-areas/{subArea}' => ['put', 'sub-areas/{subArea}', fn (array $t) => ['name' => 'Griglia e forno'], 'organizer'],
            'DELETE sub-areas/{subArea}' => ['delete', 'sub-areas/{subArea}', $none, 'organizer'],

            // Shifts and signups, organizer side.
            'PUT shifts/{shift}' => ['put', 'shifts/{shift}', $shift, 'organizer'],
            'DELETE shifts/{shift}' => ['delete', 'shifts/{shift}', $none, 'organizer'],
            'PUT signups/{pending}' => ['put', 'signups/{pending}', fn (array $t) => ['status' => 'assigned'], 'organizer'],
            'DELETE signups/{signup}' => ['delete', 'signups/{signup}', $none, 'organizer'],

            // People and roles (organizer).
            'PUT people/{candidate}' => ['put', 'people/{candidate}', fn (array $t) => [
                'name' => 'Nome nuovo',
                'phone' => '',
                'email' => $t['candidate']->email,
            ], 'organizer'],
            'DELETE people/{candidate}' => ['delete', 'people/{candidate}', $none, 'organizer'],
            'POST people/{candidate}/account-invite' => ['post', 'people/{candidate}/account-invite', $none, 'organizer'],
            'POST people/{volunteer}/magic-link' => ['post', 'people/{volunteer}/magic-link', $none, 'organizer'],
            'DELETE person-roles/{managerRole}' => ['delete', 'person-roles/{managerRole}', $none, 'organizer'],

            // "Mostra" in the area manager's roster (step 7).
            'GET manage/people/{person}/contact' => ['get', 'manage/people/{volunteer}/contact', $none, 'manager'],

            // Area manager and volunteer pages (/me).
            'POST me/areas/{area}/shifts' => ['post', 'me/areas/{area}/shifts', $shift, 'manager'],
            'PUT me/shifts/{shift}' => ['put', 'me/shifts/{shift}', $shift, 'manager'],
            'DELETE me/shifts/{shift}' => ['delete', 'me/shifts/{shift}', $none, 'manager'],
            'POST me/shifts/{shift}/assign' => ['post', 'me/shifts/{shift}/assign', fn (array $t) => ['person_id' => $t['candidate']->id], 'manager'],
            'PUT me/signups/{pending}' => ['put', 'me/signups/{pending}', fn (array $t) => ['status' => 'assigned'], 'manager'],
            'DELETE me/signups/{pending}' => ['delete', 'me/signups/{pending}', $none, 'manager'],
            'POST me/shifts/{shift}/signup' => ['post', 'me/shifts/{shift}/signup', $none, 'organizer'],
            'DELETE me/shifts/{shift}/signup' => ['delete', 'me/shifts/{shift}/signup', $none, 'volunteer'],
            'POST me/shifts/{shift}/substitution' => ['post', 'me/shifts/{shift}/substitution', $none, 'volunteer'],
            'DELETE me/shifts/{shift}/substitution' => ['delete', 'me/shifts/{shift}/substitution', $none, 'volunteer'],

            // Ordini/Cassa.
            'PUT orders/{order}' => ['put', 'orders/{order}', fn (array $t) => ['paid' => false], 'organizer'],
            'PUT order-items/{item}' => ['put', 'order-items/{item}', fn (array $t) => ['status' => 'ready'], 'organizer'],
            'PUT products/{product}' => ['put', 'products/{product}', fn (array $t) => [
                'name' => 'Panino nuovo',
                'price' => 5,
                'area_id' => $t['area']->id,
                'active' => true,
            ], 'organizer'],
            'DELETE products/{product}' => ['delete', 'products/{product}', $none, 'organizer'],
            'PUT tills/{till}' => ['put', 'tills/{till}', fn (array $t) => ['name' => 'Cassa nuova', 'area_id' => $t['area']->id], 'organizer'],
            'DELETE tills/{till}' => ['delete', 'tills/{spareTill}', $none, 'organizer'],
            'PUT tills/{till}/menu' => ['put', 'tills/{till}/menu', fn (array $t) => ['products' => [$t['product']->id]], 'organizer'],

            // Forniture.
            'PUT suppliers/{supplier}' => ['put', 'suppliers/{supplier}', fn (array $t) => ['name' => 'Fornitore nuovo'], 'organizer'],
            'DELETE suppliers/{supplier}' => ['delete', 'suppliers/{supplier}', $none, 'organizer'],
            'PUT supplies/{supply}' => ['put', 'supplies/{supply}', fn (array $t) => [
                'type' => 'purchase',
                'description' => 'Gas nuovo',
                'supplier_id' => $t['supplier']->id,
            ], 'organizer'],
            'DELETE supplies/{supply}' => ['delete', 'supplies/{supply}', $none, 'organizer'],
            'POST supplies/{supply}/attachments' => ['post', 'supplies/{supply}/attachments', fn (array $t) => [
                'file' => UploadedFile::fake()->create('fattura.pdf', 10, 'application/pdf'),
            ], 'organizer'],
            'GET supply-attachments/{attachment}' => ['get', 'supply-attachments/{attachment}', $none, 'organizer'],
            'DELETE supply-attachments/{attachment}' => ['delete', 'supply-attachments/{attachment}', $none, 'organizer'],
        ];
    }

    public function test_every_route_with_an_id_is_in_the_matrix()
    {
        $covered = array_keys(self::routes());

        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), '{'))
            // Addressed by a token or a path, not by a record id.
            ->reject(fn ($route) => in_array($route->getName(), [
                'join.show', 'join.store', 'privacy.join', 'magic-link.consume', 'magic-link.switch', 'password.reset',
                'verification.verify', 'storage.local', 'storage.local.upload',
            ], true))
            ->flatMap(fn ($route) => collect($route->methods())
                ->reject(fn (string $method) => in_array($method, ['HEAD', 'PATCH'], true))
                ->map(fn (string $method) => $method.' '.$route->uri()));

        $normalize = fn (string $key) => preg_replace('/\{[^}]+\}/', '{}', $key);

        $this->assertEqualsCanonicalizing(
            $routes->map($normalize)->values()->all(),
            array_map($normalize, $covered),
        );
        $this->assertCount(49, $covered);
    }

    public function test_the_snapshot_holds_every_kind_of_record_and_sees_a_change()
    {
        $before = $this->snapshot($this->a);

        foreach (['people', 'events', 'areas', 'sub_areas', 'shifts', 'shift_signups', 'person_roles', 'magic_links', 'products',
            'tills', 'orders', 'order_items', 'order_payment_changes', 'event_order_counters', 'pos_telemetry_reports', 'suppliers', 'supplies', 'supply_attachments', 'tenants', 'product_till', 'files'] as $kind) {
            $this->assertNotEmpty($before[$kind], $kind);
        }
        $this->assertEmpty(array_filter($before, fn ($rows) => collect($rows)->contains(fn ($row) => str_contains(json_encode($row), 'mrkb'))));

        $this->a['order']->update(['paid' => false]);

        $this->assertNotEquals($before, $this->snapshot($this->a));
    }

    #[DataProvider('routes')]
    public function test_an_organizer_of_another_association_gets_not_found(string $method, string $uri, Closure $body, string $owner)
    {
        $before = $this->snapshot($this->a);

        $this->callAs($this->b['organizer'], $method, $uri, $body)->assertNotFound();

        $this->assertEquals($before, $this->snapshot($this->a));
    }

    #[DataProvider('routes')]
    public function test_an_area_manager_of_another_association_is_refused(string $method, string $uri, Closure $body, string $owner)
    {
        $before = $this->snapshot($this->a);

        $status = $this->callAs($this->b['manager'], $method, $uri, $body)->getStatusCode();

        $this->assertContains($status, [403, 404]);
        $this->assertEquals($before, $this->snapshot($this->a));
    }

    #[DataProvider('routes')]
    public function test_a_volunteer_of_another_association_is_refused(string $method, string $uri, Closure $body, string $owner)
    {
        $before = $this->snapshot($this->a);

        $status = $this->callAs($this->b['volunteer'], $method, $uri, $body)->getStatusCode();

        $this->assertContains($status, [403, 404]);
        $this->assertEquals($before, $this->snapshot($this->a));
    }

    #[DataProvider('routes')]
    public function test_the_same_request_goes_through_in_its_own_association(string $method, string $uri, Closure $body, string $owner)
    {
        $response = $this->callAs($this->a[$owner], $method, $uri, $body);

        $this->assertNotContains($response->getStatusCode(), [403, 404, 405], "{$method} {$uri} as A's {$owner}");
        $this->assertLessThan(500, $response->getStatusCode());
        $response->assertSessionHasNoErrors();
    }

    /**
     * Endpoints that take a record id in the body, called on B's own records
     * with an id of A. The body closure gets the caller's own fixture and the
     * one the id comes from; the last field is the expected refusal, a
     * status or the field with the validation error.
     *
     * @return array<string, array{string, string, Closure, string, int|string}>
     */
    public static function bodyIds(): array
    {
        $shift = fn (array $own, array $other) => [
            'date' => $own['day'], 'start_time' => '10:00', 'end_time' => '12:00', 'needed_people' => 2,
            'sub_area_id' => $other['subArea']->id,
        ];

        return [
            'POST areas/{area}/managers, person_id' => ['post', 'areas/{area}/managers', fn (array $own, array $other) => ['person_id' => $other['candidate']->id], 'organizer', 404],
            'POST me/shifts/{shift}/assign, person_id' => ['post', 'me/shifts/{shift}/assign', fn (array $own, array $other) => ['person_id' => $other['candidate']->id], 'manager', 404],
            'POST areas/{area}/shifts, sub_area_id' => ['post', 'areas/{area}/shifts', $shift, 'organizer', 'sub_area_id'],
            'PUT shifts/{shift}, sub_area_id' => ['put', 'shifts/{shift}', $shift, 'organizer', 'sub_area_id'],
            'POST me/areas/{area}/shifts, sub_area_id' => ['post', 'me/areas/{area}/shifts', $shift, 'manager', 'sub_area_id'],
            'PUT me/shifts/{shift}, sub_area_id' => ['put', 'me/shifts/{shift}', $shift, 'manager', 'sub_area_id'],
            'POST products, area_id' => ['post', 'products', fn (array $own, array $other) => ['name' => 'Birra', 'price' => 3, 'area_id' => $other['area']->id], 'organizer', 'area_id'],
            'POST products, sub_area_id' => ['post', 'products', fn (array $own, array $other) => [
                'name' => 'Birra', 'price' => 3, 'area_id' => $own['area']->id, 'sub_area_id' => $other['subArea']->id,
            ], 'organizer', 'sub_area_id'],
            'PUT products/{product}, area_id' => ['put', 'products/{product}', fn (array $own, array $other) => ['name' => 'Birra', 'price' => 3, 'area_id' => $other['area']->id], 'organizer', 'area_id'],
            'POST supplies, supplier_id' => ['post', 'supplies', fn (array $own, array $other) => ['type' => 'purchase', 'description' => 'Gas', 'supplier_id' => $other['supplier']->id], 'organizer', 'supplier_id'],
            'POST supplies, area_id' => ['post', 'supplies', fn (array $own, array $other) => ['type' => 'purchase', 'description' => 'Gas', 'area_id' => $other['area']->id], 'organizer', 'area_id'],
            'POST supplies, sub_area_id' => ['post', 'supplies', fn (array $own, array $other) => [
                'type' => 'purchase', 'description' => 'Gas', 'area_id' => $own['area']->id, 'sub_area_id' => $other['subArea']->id,
            ], 'organizer', 'sub_area_id'],
            'PUT supplies/{supply}, supplier_id' => ['put', 'supplies/{supply}', fn (array $own, array $other) => ['type' => 'purchase', 'description' => 'Gas', 'supplier_id' => $other['supplier']->id], 'organizer', 'supplier_id'],
            'POST tills, area_id' => ['post', 'tills', fn (array $own, array $other) => ['name' => 'Cassa bar', 'area_id' => $other['area']->id], 'organizer', 'area_id'],
            'PUT tills/{till}, area_id' => ['put', 'tills/{till}', fn (array $own, array $other) => ['name' => 'Cassa bar', 'area_id' => $other['area']->id], 'organizer', 'area_id'],
            'PUT tills/{till}/menu, products' => ['put', 'tills/{till}/menu', fn (array $own, array $other) => ['products' => [$other['product']->id]], 'organizer', 'products.0'],
            'POST current-till, till_id' => ['post', 'current-till', fn (array $own, array $other) => ['till_id' => $other['till']->id], 'organizer', 'till_id'],
            'POST orders, product_id' => ['post', 'orders', fn (array $own, array $other) => [
                'items' => [['product_id' => $other['product']->id, 'quantity' => 1]], 'paid' => true,
            ], 'organizer', 'items.0.product_id'],
        ];
    }

    #[DataProvider('bodyIds')]
    public function test_an_id_of_another_association_in_the_body_is_refused(string $method, string $uri, Closure $body, string $actor, int|string $refusal)
    {
        $before = $this->snapshot($this->a);

        $response = $this->send($this->b[$actor], $method, $uri, $this->b, $body($this->b, $this->a));

        is_int($refusal) ? $response->assertStatus($refusal) : $response->assertSessionHasErrors($refusal);
        $this->assertEquals($before, $this->snapshot($this->a));
    }

    #[DataProvider('bodyIds')]
    public function test_the_same_body_with_an_own_id_goes_through(string $method, string $uri, Closure $body, string $actor, int|string $refusal)
    {
        $response = $this->send($this->b[$actor], $method, $uri, $this->b, $body($this->b, $this->b));

        $this->assertNotContains($response->getStatusCode(), [403, 404, 405], "{$method} {$uri} as B's {$actor}");
        $this->assertLessThan(500, $response->getStatusCode());
        $response->assertSessionHasNoErrors();
    }

    public function test_the_current_event_cannot_be_switched_to_another_associations()
    {
        $this->actingAs($this->b['organizer'])
            ->post('/current-event', ['event_id' => $this->a['event']->id])
            ->assertForbidden();

        $this->assertNull(session('current_event_id'));

        $this->post('/current-event', ['event_id' => $this->b['event']->id])->assertRedirect();
        $this->assertSame($this->b['event']->id, session('current_event_id'));
    }

    /**
     * Call a route of tenant A (the uri's {key} are A's records) as $person,
     * with the body built from A's fixture.
     */
    private function callAs(Person $person, string $method, string $uri, Closure $body): TestResponse
    {
        return $this->send($person, $method, $uri, $this->a, $body($this->a));
    }

    /**
     * @param  array<string, mixed>  $tenant  whose records the uri's {key} name
     * @param  array<string, mixed>  $data
     */
    private function send(Person $person, string $method, string $uri, array $tenant, array $data): TestResponse
    {
        $url = '/'.preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($tenant) {
            $value = $tenant[$match[1]];

            return is_string($value) ? $value : $value->getKey();
        }, $uri);

        $files = array_filter($data, fn ($value) => $value instanceof UploadedFile);

        return $this->actingAs($person)->call(strtoupper($method), $url, array_diff_key($data, $files), [], $files);
    }
}
