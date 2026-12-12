<?php

namespace Tests\Feature\Manage;

use App\Enums\Module;
use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\PosTelemetryReport;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * How the till and the kitchen screen reach the server (ADR-008, D31): the
 * browser's counts are stored and logged, for the decision on an offline
 * till, and the organizer downloads them per event.
 *
 * @see docs/review/03-roadmap.md step 3.2
 */
class PosTelemetryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Person $cashier;

    private Event $event;

    private Area $bar;

    private Area $kitchen;

    private Till $till;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2027-06-12 21:30:00');

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->event = Event::factory()->for($this->tenant)->create(['name' => 'Sagra della Polenta']);
        $this->bar = Area::factory()->create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'name' => 'Bar']);
        $this->kitchen = Area::factory()->create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'name' => 'Cucina']);
        $this->till = Till::factory()->create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'area_id' => $this->bar->id, 'name' => 'Cassa bar']);

        // The till's own account (D30): a role on the Bar only.
        $this->cashier = Person::factory()->withPassword()->for($this->tenant)->create();
        PersonRole::factory()->create(['person_id' => $this->cashier->id, 'event_id' => $this->event->id, 'area_id' => $this->bar->id, 'role' => Role::AreaManager]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function payload(array $override = []): array
    {
        return [
            'event_id' => $this->event->id,
            'page' => 'cassa',
            'till_id' => $this->till->id,
            'area_id' => null,
            'device' => '3f9a12bc',
            'requests' => 120,
            'network_errors' => 4,
            'slow_requests' => 3,
            'expired_sessions' => 2,
            'server_errors' => 1,
            'first_seconds_ago' => 600,
            'last_seconds_ago' => 60,
            ...$override,
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function report(?Person $as = null, array $override = []): TestResponse
    {
        return $this->actingAs($as ?? $this->cashier)
            ->withSession(['current_event_id' => $this->event->id])
            ->postJson('/telemetry/pos', $this->payload($override));
    }

    private function export(?Person $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->organizer)
            ->withSession(['current_event_id' => $this->event->id])
            ->get('/cassa/connessione.csv');
    }

    // Sending the counts.

    public function test_a_report_of_the_till_is_stored_with_the_stretch_it_counted()
    {
        $this->report()->assertNoContent();

        $report = PosTelemetryReport::sole();
        $this->assertSame([
            'tenant_id' => $this->tenant->id,
            'event_id' => $this->event->id,
            'page' => 'cassa',
            'till_id' => $this->till->id,
            'area_id' => null,
            'device' => '3f9a12bc',
            'requests' => 120,
            'network_errors' => 4,
            'slow_requests' => 3,
            'expired_sessions' => 2,
            'server_errors' => 1,
        ], $report->only(['tenant_id', 'event_id', 'page', 'till_id', 'area_id', 'device', 'requests', 'network_errors', 'slow_requests', 'expired_sessions', 'server_errors']));
        // By the server's clock: the tablet says how long ago, not when.
        $this->assertSame('2027-06-12 21:20:00', $report->started_at->toDateTimeString());
        $this->assertSame('2027-06-12 21:29:00', $report->ended_at->toDateTimeString());
    }

    public function test_a_report_of_the_kitchen_names_its_area()
    {
        $this->report(override: ['page' => 'comande', 'till_id' => null, 'area_id' => $this->kitchen->id])->assertNoContent();

        $this->assertSame(['comande', null, $this->kitchen->id], array_values(PosTelemetryReport::sole()->only(['page', 'till_id', 'area_id'])));
    }

    public function test_a_report_with_no_till_or_area_is_stored()
    {
        $this->report(override: ['till_id' => null])->assertNoContent();

        $this->assertNull(PosTelemetryReport::sole()->till_id);
    }

    public function test_each_report_is_logged_without_who_sent_it()
    {
        Log::spy();

        $this->report()->assertNoContent();

        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context) => $message === 'POS telemetry' && $context === [
            'tenant' => $this->tenant->id,
            'event_id' => $this->event->id,
            'page' => 'cassa',
            'till_id' => $this->till->id,
            'area_id' => null,
            'device' => '3f9a12bc',
            'requests' => 120,
            'network_errors' => 4,
            'slow_requests' => 3,
            'expired_sessions' => 2,
            'server_errors' => 1,
            'started_at' => '2027-06-12 21:20:00',
            'ended_at' => '2027-06-12 21:29:00',
        ]);
    }

    public function test_it_needs_a_session()
    {
        $this->postJson('/telemetry/pos', $this->payload())->assertUnauthorized();

        $this->assertSame(0, PosTelemetryReport::count());
    }

    public function test_it_is_for_who_runs_the_till_or_the_kitchen()
    {
        $volunteer = Person::factory()->for($this->tenant)->create();

        $this->report($volunteer)->assertForbidden();
        $this->report($this->organizer)->assertNoContent();

        $this->assertSame(1, PosTelemetryReport::count());
    }

    public function test_it_is_throttled_per_account()
    {
        for ($i = 0; $i < 30; $i++) {
            $this->report()->assertNoContent();
        }

        $this->report()->assertTooManyRequests();
        $this->assertSame(30, PosTelemetryReport::count());

        // Another account has its own allowance.
        $this->report($this->organizer)->assertNoContent();
    }

    public function test_an_event_of_another_association_is_refused()
    {
        $other = Event::factory()->for(Tenant::factory())->create();

        $this->report(override: ['event_id' => $other->id, 'till_id' => null])->assertJsonValidationErrors('event_id');

        $this->assertSame(0, PosTelemetryReport::count());
    }

    public function test_a_till_or_an_area_of_another_event_is_refused()
    {
        $edition = Event::factory()->for($this->tenant)->create();
        $tillElsewhere = Till::factory()->create(['tenant_id' => $this->tenant->id, 'event_id' => $edition->id]);
        $areaElsewhere = Area::factory()->create(['tenant_id' => $this->tenant->id, 'event_id' => $edition->id]);

        $this->report(override: ['till_id' => $tillElsewhere->id])->assertJsonValidationErrors('till_id');
        $this->report(override: ['page' => 'comande', 'till_id' => null, 'area_id' => $areaElsewhere->id])->assertJsonValidationErrors('area_id');

        $this->assertSame(0, PosTelemetryReport::count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function nonsense(): array
    {
        return [
            'a page that is not counted' => [['page' => 'forniture'], 'page'],
            'a till on the kitchen screen' => [['page' => 'comande'], 'till_id'],
            'no request' => [['requests' => 0, 'network_errors' => 0, 'slow_requests' => 0, 'expired_sessions' => 0, 'server_errors' => 0], 'requests'],
            'more failures than requests' => [['requests' => 3], 'network_errors'],
            'a negative count' => [['server_errors' => -1], 'server_errors'],
            'an absurd count' => [['requests' => 100_001], 'requests'],
            'a stretch that ends before it starts' => [['first_seconds_ago' => 60, 'last_seconds_ago' => 600], 'last_seconds_ago'],
            'counts older than a month' => [['first_seconds_ago' => 30 * 24 * 3600 + 1], 'first_seconds_ago'],
            'a device id that is not one' => [['device' => '<script>'], 'device'],
            'no device' => [['device' => null], 'device'],
        ];
    }

    /**
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('nonsense')]
    public function test_nonsense_is_refused(array $override, string $field)
    {
        $this->report(override: $override)->assertJsonValidationErrors($field);

        $this->assertSame(0, PosTelemetryReport::count());
    }

    public function test_an_area_on_the_till_is_refused()
    {
        $this->report(override: ['area_id' => $this->bar->id])->assertJsonValidationErrors('area_id');
    }

    public function test_it_is_not_found_with_the_orders_module_off()
    {
        $this->event->update(['enabled_modules' => [Module::Shifts->value]]);

        $this->report()->assertNotFound();
        $this->export()->assertNotFound();
    }

    public function test_the_counts_stay_when_their_till_is_deleted_and_go_with_their_event()
    {
        $this->report()->assertNoContent();

        $this->till->delete();
        $this->assertNull(PosTelemetryReport::sole()->till_id);

        $this->event->delete();
        $this->assertSame(0, PosTelemetryReport::count());
    }

    // The export.

    public function test_the_export_has_a_row_per_report_with_the_expected_columns()
    {
        // Out of order, and across midnight: the small hours are the evening before.
        $this->report(override: ['page' => 'comande', 'till_id' => null, 'area_id' => $this->kitchen->id, 'device' => 'b7c1e0aa', 'requests' => 240, 'network_errors' => 0, 'slow_requests' => 0, 'expired_sessions' => 0, 'server_errors' => 0, 'first_seconds_ago' => 300, 'last_seconds_ago' => 0]);
        Carbon::setTestNow('2027-06-13 00:40:00');
        $this->report(override: ['first_seconds_ago' => 900, 'last_seconds_ago' => 300]);
        Carbon::setTestNow('2027-06-12 21:00:00');
        $this->report();
        // Another edition, another association: not in this export.
        $edition = Event::factory()->for($this->tenant)->create();
        $this->report($this->organizer, ['event_id' => $edition->id, 'till_id' => null]);
        $stranger = Person::factory()->organizer()->for(Tenant::factory())->create();
        $theirs = Event::factory()->for($stranger->tenant)->create();
        $this->actingAs($stranger)->withSession(['current_event_id' => $theirs->id])
            ->postJson('/telemetry/pos', $this->payload(['event_id' => $theirs->id, 'till_id' => null]))->assertNoContent();

        $response = $this->export()->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=connessione-sagra-della-polenta.csv', $response->headers->get('Content-Disposition'));
        $this->assertSame(implode("\r\n", [
            "\u{FEFF}\"Connessione di cassa e comande\";\"Sagra della Polenta\"",
            '"Una riga per ogni invio dei contatori di un dispositivo. Lente: oltre 10 secondi."',
            '',
            'Serata;Dal;Al;Pagina;"Cassa o area";Dispositivo;Richieste;"Errori di rete";Lente;"Sessione scaduta";"Errori del server"',
            '12/06/2027;"12/06/2027 20:50:00";"12/06/2027 20:59:00";Cassa;"Cassa bar";3f9a12bc;120;4;3;2;1',
            '12/06/2027;"12/06/2027 21:25:00";"12/06/2027 21:30:00";Comande;Cucina;b7c1e0aa;240;0;0;0;0',
            '12/06/2027;"13/06/2027 00:25:00";"13/06/2027 00:35:00";Cassa;"Cassa bar";3f9a12bc;120;4;3;2;1',
            '',
        ]), $response->getContent());
    }

    public function test_what_the_association_typed_stays_text_even_if_it_looks_like_a_formula()
    {
        $this->event->update(['name' => '@Sagra']);
        $this->till->update(['name' => '=HYPERLINK("http://x")']);
        $this->report()->assertNoContent();

        $csv = $this->export()->getContent();

        $this->assertStringContainsString(";'@Sagra\r\n", $csv);
        $this->assertStringContainsString(';Cassa;"\'=HYPERLINK(""http://x"")";', $csv);
    }

    public function test_the_export_of_an_event_with_no_reports_has_only_the_header()
    {
        $this->assertStringEndsWith("\"Errori del server\"\r\n", $this->export()->assertOk()->getContent());
    }

    public function test_the_export_is_the_organizers()
    {
        $this->get('/cassa/connessione.csv')->assertRedirect('/login');
        $this->export($this->cashier)->assertForbidden();
        $this->export(Person::factory()->for($this->tenant)->create())->assertForbidden();
    }

    public function test_without_an_event_the_export_is_not_found()
    {
        $organizer = Person::factory()->organizer()->for(Tenant::factory())->create();

        $this->actingAs($organizer)->get('/cassa/connessione.csv')->assertNotFound();
    }
}
