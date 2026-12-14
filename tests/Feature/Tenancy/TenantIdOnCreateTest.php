<?php

namespace Tests\Feature\Tenancy;

use App\Models\Person;
use App\Models\RegistrationInvite;
use App\Models\Tenant;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every row a write adds or changes, in every table with a tenant_id,
 * belongs to the association of who writes (ADR-003), with association B
 * there to be mistaken for it. Today each controller and Action sets
 * tenant_id itself; a tenant scope that fills it on creation (step 10)
 * must give the same rows. The guests' writes take the association from
 * the invite, the person or the new association.
 *
 * @see docs/review/03-roadmap.md step 10
 */
class TenantIdOnCreateTest extends TestCase
{
    use RefreshDatabase;
    use TwoTenants;

    /**
     * The writes with no id in their path that add rows of an association:
     * method, uri, body, who writes (null: a guest) and the tables that get
     * a new row. In the uri, {key} stands for a fixture record.
     *
     * @return array<string, array{string, string, Closure, string|null, list<string>}>
     */
    public static function creations(): array
    {
        return [
            'POST events' => ['post', 'events', fn (array $t) => [
                'name' => 'Sagra nuova',
                'phases' => [['type' => 'service', 'starts_on' => $t['day'], 'ends_on' => $t['day']]],
            ], 'organizer', ['events', 'phases']],
            'POST people' => ['post', 'people', fn (array $t) => ['name' => 'Persona nuova', 'phone' => '333 000 1111'], 'organizer', ['people']],
            'POST me/people' => ['post', 'me/people', fn (array $t) => ['name' => 'Persona nuova', 'phone' => '333 000 2222'], 'manager', ['people']],
            'POST products' => ['post', 'products', fn (array $t) => ['name' => 'Birra', 'price' => 3, 'area_id' => $t['area']->id], 'organizer', ['products']],
            'POST suppliers' => ['post', 'suppliers', fn (array $t) => ['name' => 'Fornitore nuovo'], 'organizer', ['suppliers']],
            'POST supplies' => ['post', 'supplies', fn (array $t) => ['type' => 'purchase', 'description' => 'Gas', 'area_id' => $t['area']->id], 'organizer', ['supplies']],
            'POST tills' => ['post', 'tills', fn (array $t) => ['name' => 'Cassa bar', 'area_id' => $t['area']->id], 'organizer', ['tills']],
            'POST orders' => ['post', 'orders', fn (array $t) => [
                'items' => [['product_id' => $t['product']->id, 'quantity' => 1]], 'paid' => true,
            ], 'organizer', ['orders', 'order_items']],
            'POST telemetry/pos' => ['post', 'telemetry/pos', fn (array $t) => [
                'event_id' => $t['event']->id, 'page' => 'cassa', 'till_id' => $t['till']->id, 'device' => '0a1b2c3d',
                'requests' => 1, 'network_errors' => 0, 'slow_requests' => 0, 'expired_sessions' => 0, 'server_errors' => 0,
                'first_seconds_ago' => 60, 'last_seconds_ago' => 60,
            ], 'organizer', ['pos_telemetry_reports']],
            // Guests: no one is signed in.
            'POST join/{token}' => ['post', 'join/{inviteToken}', fn (array $t) => ['name' => 'Nuova volontaria', 'phone' => '333 000 3333'], null, ['people']],
            'POST recover' => ['post', 'recover', fn (array $t) => ['contact' => $t['volunteer']->email], null, ['magic_links']],
            'POST forgot-password' => ['post', 'forgot-password', fn (array $t) => ['email' => $t['organizer']->email], null, ['password_tokens']],
        ];
    }

    /**
     * The other writes with no id in their path: none adds a row of an
     * association. Why, for each.
     */
    private const ADDING_NONE = [
        'POST confirm-password' => 'checks the password',
        'POST current-event' => 'the session only',
        'POST current-till' => 'the session only',
        'POST email/verification-notification' => 'sends a mail',
        'POST invite/regenerate' => "the association's own row",
        'POST login' => 'the session and the person',
        'POST logout' => 'the session and the person',
        'PUT me/contact' => 'the person',
        'PUT me/notifications' => 'the person',
        'DELETE me/erase' => 'empties the person',
        'POST me/push-subscriptions' => 'push_subscriptions, which has no tenant_id',
        'DELETE me/push-subscriptions' => 'push_subscriptions, which has no tenant_id',
        'PUT organization' => "the association's own row",
        'POST organization/test-notification' => 'sends a notification',
        'POST register' => 'a new association: see test_a_new_association_owns_what_its_registration_writes',
        'POST reset-password' => 'the person',
        'POST settings' => 'a redirect',
        'PUT settings' => 'a redirect',
        'DELETE settings' => 'a redirect',
        'OPTIONS settings' => 'a redirect',
        'PUT settings/password' => 'the person',
        'PATCH settings/profile' => 'the person',
        'DELETE settings/profile' => 'the person',
        'POST termini/accetta' => "the association's own row",
    ];

    protected function setUp(): void
    {
        parent::setUp(); // builds the two tenants (setUpTwoTenants)

        Notification::fake();
    }

    public function test_every_write_without_an_id_is_a_case_or_adds_no_row_of_an_association()
    {
        $writes = collect(app('router')->getRoutes()->getRoutes())
            ->reject(fn ($route) => str_contains($route->uri(), '{'))
            ->flatMap(fn ($route) => collect($route->methods())
                ->reject(fn (string $method) => in_array($method, ['GET', 'HEAD'], true)
                    || ($method === 'PATCH' && $route->uri() === 'settings'))
                ->map(fn (string $method) => $method.' '.$route->uri()))
            ->sort()->values()->all();

        $cases = collect(array_keys(self::creations()))->reject(fn (string $key) => str_contains($key, '{'));

        $this->assertSame($writes, $cases->merge(array_keys(self::ADDING_NONE))->sort()->values()->all());
    }

    /**
     * @param  list<string>  $tables
     */
    #[DataProvider('creations')]
    public function test_a_creation_adds_rows_of_the_association_that_makes_it(string $method, string $uri, Closure $body, ?string $who, array $tables)
    {
        $before = $this->tenantRows();

        $this->write($who, $method, $uri, $body)->assertSessionHasNoErrors();

        $written = $this->assertWrittenFor($this->a, $before);
        foreach ($tables as $table) {
            $this->assertArrayHasKey($table, $written, "{$method} {$uri} adds no row to {$table}");
        }
    }

    /**
     * The routes with an id, as the cross-tenant matrix lists them, run by
     * their own association's person: what they add and change stays theirs.
     */
    #[DataProvider('writesWithAnId')]
    public function test_a_write_on_a_record_keeps_the_rows_in_its_association(string $method, string $uri, Closure $body, string $who)
    {
        $before = $this->tenantRows();

        $this->write($who, $method, $uri, $body)->assertSessionHasNoErrors();

        $this->assertWrittenFor($this->a, $before);
    }

    /**
     * @return array<string, array{string, string, Closure, string}>
     */
    public static function writesWithAnId(): array
    {
        return array_filter(CrossTenantMatrixTest::routes(), fn (array $route) => $route[0] !== 'get');
    }

    public function test_a_new_association_owns_what_its_registration_writes()
    {
        $token = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));
        $before = $this->tenantRows();

        $this->post('/register', [
            'invite' => $token,
            'name' => 'Anna',
            'association' => 'Pro Loco Nuova',
            'email' => 'anna@proloco.it',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $tenant = Tenant::where('name', 'Pro Loco Nuova')->sole();
        $written = $this->assertWrittenFor(['tenant' => $tenant], $before);
        $this->assertArrayHasKey('people', $written);
        $this->assertArrayHasKey('registration_invites', $written);
    }

    /**
     * Run a write as A's $who (null: a guest), on A's records.
     */
    private function write(?string $who, string $method, string $uri, Closure $body): TestResponse
    {
        $tenant = $this->a + ['inviteToken' => $this->a['tenant']->inviteToken()];
        $url = '/'.preg_replace_callback('/\{(\w+)\}/', function (array $match) use ($tenant) {
            $value = $tenant[$match[1]];

            return is_string($value) ? $value : $value->getKey();
        }, $uri);

        $data = $body($tenant);
        $files = array_filter($data, fn ($value) => $value instanceof UploadedFile);

        if ($who !== null) {
            $this->actingAs($this->a[$who]);
        }
        $response = $this->call(strtoupper($method), $url, array_diff_key($data, $files), [], $files);

        $this->assertNotContains($response->getStatusCode(), [403, 404, 405], "{$method} {$uri}");
        $this->assertLessThan(500, $response->getStatusCode(), "{$method} {$uri}");

        return $response;
    }

    /**
     * Every row of every table with a tenant_id, as JSON, by table.
     *
     * @return array<string, list<string>>
     */
    private function tenantRows(): array
    {
        $rows = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (Schema::hasColumn($table, 'tenant_id')) {
                $rows[$table] = DB::table($table)->get()->map(fn ($row) => json_encode($row))->all();
            }
        }

        return $rows;
    }

    /**
     * The rows added or changed since $before all belong to $tenant.
     *
     * @param  array<string, mixed>  $tenant
     * @param  array<string, list<string>>  $before
     * @return array<string, int> how many rows each table got
     */
    private function assertWrittenFor(array $tenant, array $before): array
    {
        $written = [];
        foreach ($this->tenantRows() as $table => $rows) {
            foreach (array_diff($rows, $before[$table]) as $row) {
                $this->assertSame($tenant['tenant']->id, json_decode($row)->tenant_id, "{$table}: {$row}");
                $written[$table] = ($written[$table] ?? 0) + 1;
            }
        }

        return $written;
    }
}
