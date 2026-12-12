<?php

namespace Tests\Feature\Manage;

use App\Enums\SupplyType;
use App\Events\StatementRequested;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\Tenant;
use App\Support\Statement\EventStatement;
use App\Support\Statement\Kind;
use App\Support\Statement\StatementLine;
use App\Support\Statement\StatementPdf;
use App\Support\Statement\StatementSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The statement of an event (D32): the takings of the till and the
 * expenses of the supplies, from the modules enabled on the event, as a
 * page, a CSV and a PDF. The organizer's.
 *
 * @see docs/review/03-roadmap.md step 4.6
 */
class StatementTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();
        $this->event = Event::factory()->for($this->tenant)->create([
            'name' => 'Sagra della Polenta',
            'enabled_modules' => ['shifts', 'supplies', 'orders'],
        ]);
    }

    private function order(string $at, string $total, string $method = 'cash', bool $paid = true, ?Event $event = null): Order
    {
        $event ??= $this->event;

        return Order::factory()->for($event)->create([
            'number' => Order::count() + 1,
            'tenant_id' => $event->tenant_id, 'created_at' => $at,
            'total' => $total, 'paid' => $paid, 'payment_method' => $method,
        ]);
    }

    private function supply(string $description, ?string $cost, ?string $on, SupplyType $type = SupplyType::Purchase, ?Supplier $supplier = null, ?Event $event = null): Supply
    {
        $event ??= $this->event;

        return Supply::factory()->for($event)->create([
            'tenant_id' => $event->tenant_id, 'description' => $description, 'cost' => $cost,
            'acquired_on' => $on, 'type' => $type, 'supplier_id' => $supplier?->id,
        ]);
    }

    /**
     * A Friday and a Saturday at the till, and the supplies bought for them.
     */
    private function weekend(): void
    {
        // Saturday first, so the serate are put in order.
        $this->order('2027-06-05 19:00:00', '10.00', 'mixed');
        $this->order('2027-06-05 20:00:00', '0.10');
        $this->order('2027-06-05 20:05:00', '0.20');
        // Friday: the small hours, until 04:59, are still Friday's serata.
        $this->order('2027-06-04 19:30:00', '12.10');
        $this->order('2027-06-05 00:30:00', '2.50', 'card');
        // 1.15 € is 114.99… cents as a float: rounded, not cut.
        $this->order('2027-06-04 20:00:00', '1.15');
        $this->order('2027-06-04 20:10:00', '2.25');
        // Still to pay: no income yet.
        $this->order('2027-06-05 21:00:00', '7.00', paid: false);
        $this->order('2027-06-04 21:00:00', '1.25', 'card', paid: false);

        $ferramenta = Supplier::factory()->for($this->tenant)->create(['name' => 'Ferramenta Bianchi']);
        $forno = Supplier::factory()->for($this->tenant)->create(['name' => 'Forno Rossi']);
        $this->supply('Pane', '35.01', null, supplier: $forno);
        $this->supply('Gazebo', '120.50', '2027-06-02', SupplyType::Rental);
        $this->supply('Prolunghe', '19.99', '2027-05-30', supplier: $ferramenta);
        // Spent nothing: not an expense.
        $this->supply('Tavoli della parrocchia', null, '2027-06-01', SupplyType::Loan);
        $this->supply('Tovaglie regalate', '0.00', '2027-06-01');
    }

    private function page(): array
    {
        return $this->actingAs($this->organizer)->withSession(['current_event_id' => $this->event->id])->get('/rendiconto')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Statement'))
            ->viewData('page')['props'];
    }

    private function download(string $format): TestResponse
    {
        return $this->actingAs($this->organizer)->withSession(['current_event_id' => $this->event->id])->get("/rendiconto/{$format}");
    }

    private function csv(): string
    {
        return $this->download('csv')->assertOk()->getContent();
    }

    public function test_it_adds_up_the_takings_the_expenses_and_the_balance()
    {
        $this->weekend();

        $this->assertSame(['id' => $this->event->id, 'name' => 'Sagra della Polenta'], $this->page()['event']);
        $this->assertSame([
            'sections' => [
                [
                    'kind' => 'income',
                    'title' => 'Entrate della cassa',
                    'lines' => [
                        ['date' => '2027-06-04', 'item' => 'Incassi della cassa', 'detail' => 'Contanti', 'amount' => '15.50'],
                        ['date' => '2027-06-04', 'item' => 'Incassi della cassa', 'detail' => 'Carta', 'amount' => '2.50'],
                        ['date' => '2027-06-05', 'item' => 'Incassi della cassa', 'detail' => 'Contanti', 'amount' => '0.30'],
                        ['date' => '2027-06-05', 'item' => 'Incassi della cassa', 'detail' => 'Misto', 'amount' => '10.00'],
                    ],
                    'total' => '28.30',
                    'notes' => ['2 ordini sono ancora da pagare, per 8,25 €: non sono tra le entrate.'],
                ],
                [
                    'kind' => 'expense',
                    'title' => 'Uscite: forniture',
                    'lines' => [
                        ['date' => '2027-05-30', 'item' => 'Prolunghe', 'detail' => 'Acquisto · Ferramenta Bianchi', 'amount' => '19.99'],
                        ['date' => '2027-06-02', 'item' => 'Gazebo', 'detail' => 'Noleggio', 'amount' => '120.50'],
                        ['date' => null, 'item' => 'Pane', 'detail' => 'Acquisto · Forno Rossi', 'amount' => '35.01'],
                    ],
                    'total' => '175.50',
                    'notes' => ['2 forniture non hanno un costo (prestiti o regali): non sono tra le uscite.'],
                ],
            ],
            'income' => '28.30',
            'expenses' => '175.50',
            'balance' => '-147.20',
        ], $this->page()['statement']);
    }

    public function test_one_unpaid_order_and_one_free_supply_are_told_in_the_singular()
    {
        $this->order('2027-06-04 19:30:00', '4.00', paid: false);
        $this->supply('Tavoli della parrocchia', null, '2027-06-01', SupplyType::Loan);

        [$income, $expenses] = $this->page()['statement']['sections'];

        $this->assertSame([], $income['lines']);
        $this->assertSame(['Un ordine è ancora da pagare, per 4,00 €: non è tra le entrate.'], $income['notes']);
        $this->assertSame([], $expenses['lines']);
        $this->assertSame(['Una fornitura non ha un costo (un prestito o un regalo): non è tra le uscite.'], $expenses['notes']);
    }

    public function test_income_comes_before_expenses_whatever_module_adds_it()
    {
        $this->weekend();
        // A module that comes after the supplies, with money in.
        Events::listen(StatementRequested::class, fn (StatementRequested $statement) => $statement->add(
            new StatementSection(Kind::Income, 'Offerte', [new StatementLine('2027-06-05', 'Offerta libera', null, 5000)]),
        ));

        $statement = $this->page()['statement'];

        $this->assertSame(['Entrate della cassa', 'Offerte', 'Uscite: forniture'], array_column($statement['sections'], 'title'));
        $this->assertSame(['78.30', '175.50', '-97.20'], [$statement['income'], $statement['expenses'], $statement['balance']]);
    }

    public function test_an_event_without_supplies_exports_only_the_takings()
    {
        $this->weekend();
        $this->event->update(['enabled_modules' => ['orders']]);

        $statement = $this->page()['statement'];
        $this->assertSame(['Entrate della cassa'], array_column($statement['sections'], 'title'));
        $this->assertSame(['28.30', '0.00', '28.30'], [$statement['income'], $statement['expenses'], $statement['balance']]);

        $csv = $this->csv();
        $this->assertStringContainsString('Entrate della cassa', $csv);
        $this->assertStringNotContainsString('Uscite', $csv);
        $this->assertStringNotContainsString('Gazebo', $csv);
        $this->assertStringContainsString("\"Totale uscite\";;;;0,00\r\n", $csv);
    }

    public function test_an_event_without_orders_exports_only_the_expenses()
    {
        $this->weekend();
        $this->event->update(['enabled_modules' => ['supplies']]);

        $statement = $this->page()['statement'];
        $this->assertSame(['Uscite: forniture'], array_column($statement['sections'], 'title'));
        $this->assertSame(['0.00', '175.50', '-175.50'], [$statement['income'], $statement['expenses'], $statement['balance']]);
        $this->assertStringNotContainsString('Incassi', $this->csv());
    }

    public function test_an_event_with_neither_module_has_nothing_to_account_for()
    {
        $this->weekend();
        $this->event->update(['enabled_modules' => ['shifts']]);

        $this->assertSame(['sections' => [], 'income' => '0.00', 'expenses' => '0.00', 'balance' => '0.00'], $this->page()['statement']);
        $this->download('csv')->assertOk();
        $this->download('pdf')->assertOk();
    }

    public function test_only_the_current_events_and_associations_data_is_in_it()
    {
        $this->order('2027-06-04 19:30:00', '5.00');
        $this->supply('Gazebo', '20.00', '2027-06-02');

        // The association's other edition.
        $lastYear = Event::factory()->for($this->tenant)->create(['enabled_modules' => ['supplies', 'orders']]);
        $this->order('2026-06-04 19:30:00', '900.00', event: $lastYear);
        $this->supply('Palco edizione scorsa', '800.00', '2026-06-01', event: $lastYear);

        // Another association, asked for by its event's id.
        $other = Tenant::factory()->create();
        $theirs = Event::factory()->for($other)->create(['name' => 'Festa mrkother', 'enabled_modules' => ['supplies', 'orders']]);
        $this->order('2027-06-04 19:30:00', '700.00', event: $theirs);
        $this->supply('Cucina mrkother', '600.00', '2027-06-02', event: $theirs);

        $statement = $this->page()['statement'];
        $this->assertSame(['5.00', '20.00'], [$statement['income'], $statement['expenses']]);

        foreach (['/rendiconto' => '.00', '/rendiconto/csv' => ',00'] as $uri => $cents) {
            $response = $this->actingAs($this->organizer)->withSession(['current_event_id' => $theirs->id])->get($uri)->assertOk();
            foreach (['mrkother', 'Palco', "900{$cents}", "800{$cents}", "700{$cents}", "600{$cents}"] as $trace) {
                $this->assertStringNotContainsString($trace, $response->getContent(), "{$uri} shows {$trace}");
            }
        }
        $html = StatementPdf::html(EventStatement::for($this->event));
        $this->assertStringNotContainsString('mrkother', $html);
        $this->assertStringNotContainsString('Palco', $html);
    }

    public function test_the_csv_opens_in_a_spreadsheet_set_to_italian()
    {
        $this->weekend();
        $this->supply('1.234,00 € di birra', '1234.00', '2027-06-03');

        $response = $this->download('csv')->assertOk();
        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=rendiconto-sagra-della-polenta.csv', $response->headers->get('Content-Disposition'));

        $csv = $response->getContent();
        $this->assertStringStartsWith("\u{FEFF}Rendiconto;\"Sagra della Polenta\"\r\n\"Documento non fiscale\"\r\n", $csv);
        $this->assertStringContainsString("Sezione;Data;Voce;Dettaglio;\"Importo (€)\"\r\n", $csv);
        $this->assertStringContainsString("\"Entrate della cassa\";04/06/2027;\"Incassi della cassa\";Contanti;15,50\r\n", $csv);
        $this->assertStringContainsString("\"Entrate della cassa\";;Nota;\"2 ordini sono ancora da pagare, per 8,25 €: non sono tra le entrate.\";\r\n", $csv);
        $this->assertStringContainsString("\"Uscite: forniture\";03/06/2027;\"1.234,00 € di birra\";Acquisto;1234,00\r\n", $csv);
        $this->assertStringContainsString("\"Uscite: forniture\";;Pane;\"Acquisto · Forno Rossi\";35,01\r\n", $csv);
        $this->assertStringContainsString("\"Uscite: forniture\";;Totale;;1409,50\r\n", $csv);
        $this->assertStringEndsWith("\"Totale entrate\";;;;28,30\r\n\"Totale uscite\";;;;1409,50\r\nSaldo;;;;-1381,20\r\n", $csv);
    }

    public function test_the_csv_keeps_a_formula_typed_by_the_association_as_text()
    {
        $this->event->update(['name' => '=1+1 sagra']);
        $evil = Supplier::factory()->for($this->tenant)->create(['name' => '@SUM(A1)']);
        $this->supply('=HYPERLINK("http://x.example","clic")', '10.00', '2027-06-03', supplier: $evil);
        $this->supply('-2+3', '5.00', '2027-06-04');
        $this->supply("\tTab", '1.00', '2027-06-04');
        $this->supply('+39 numero', '1.00', '2027-06-04');
        $this->supply('@SUM(A1)', '2.00', '2027-06-04');

        $csv = $this->csv();

        $this->assertStringContainsString("Rendiconto;\"'=1+1 sagra\"\r\n", $csv);
        $this->assertStringContainsString(";\"'=HYPERLINK(\"\"http://x.example\"\",\"\"clic\"\")\";\"Acquisto · @SUM(A1)\";10,00\r\n", $csv);
        $this->assertStringContainsString(";'-2+3;Acquisto;5,00\r\n", $csv);
        $this->assertStringContainsString(";\"'\tTab\";Acquisto;1,00\r\n", $csv);
        $this->assertStringContainsString(";\"'+39 numero\";Acquisto;1,00\r\n", $csv);
        $this->assertStringContainsString(";'@SUM(A1);Acquisto;2,00\r\n", $csv);
        // An amount is a number, minus sign and all.
        $this->assertStringEndsWith("Saldo;;;;-19,00\r\n", $csv);
    }

    public function test_the_csv_keeps_a_formula_as_text_whatever_module_writes_it()
    {
        $this->event->update(['enabled_modules' => ['shifts']]);
        Events::listen(StatementRequested::class, fn (StatementRequested $statement) => $statement->add(new StatementSection(
            Kind::Income, '=Titolo', [new StatementLine('2027-06-04', '+Voce', '-Dettaglio', 5000)], ['@Nota'],
        )));

        $csv = $this->csv();

        $this->assertStringContainsString("\r\n'=Titolo;04/06/2027;'+Voce;'-Dettaglio;50,00\r\n", $csv);
        $this->assertStringContainsString("\r\n'=Titolo;;Totale;;50,00\r\n", $csv);
        $this->assertStringContainsString("\r\n'=Titolo;;Nota;'@Nota;\r\n", $csv);
    }

    public function test_the_pdf_is_a_pdf_named_after_the_event()
    {
        $this->weekend();

        $response = $this->download('pdf')->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=rendiconto-sagra-della-polenta.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        // The text is compressed; the title, from the view, is not.
        $this->assertStringContainsString(mb_convert_encoding('Rendiconto · Sagra della Polenta', 'UTF-16BE', 'UTF-8'), $response->getContent());
    }

    public function test_the_pdf_says_what_the_page_says()
    {
        $this->weekend();
        $this->supply('<b>Birra</b> & bibite', '1234.50', '2027-06-03');

        $html = StatementPdf::html(EventStatement::for($this->event->fresh()));

        $this->assertStringContainsString('<h1>Rendiconto</h1>', $html);
        $this->assertStringContainsString('>Sagra della Polenta</p>', $html);
        $this->assertStringContainsString('Documento non fiscale', $html);
        $this->assertStringContainsString('<h2>Entrate della cassa</h2>', $html);
        $this->assertStringContainsString('<h2>Uscite: forniture</h2>', $html);
        $this->assertStringContainsString('<td class="date">04/06/2027</td>', $html);
        $this->assertStringContainsString('<td class="date">senza data</td>', $html);
        $this->assertStringContainsString('&lt;b&gt;Birra&lt;/b&gt; &amp; bibite', $html);
        $this->assertStringContainsString('€ 1.234,50', $html);
        $this->assertStringContainsString('2 ordini sono ancora da pagare, per 8,25 €: non sono tra le entrate.', $html);
        $this->assertMatchesRegularExpression('#Totale entrate</td><td class="amount">€ 28,30</td>#', $html);
        $this->assertMatchesRegularExpression('#Totale uscite</td><td class="amount">€ 1.410,00</td>#', $html);
        $this->assertMatchesRegularExpression('#Saldo</td><td class="amount">€ -1.381,70</td>#', $html);
    }

    public function test_the_pdf_fetches_nothing_and_runs_nothing()
    {
        $options = StatementPdf::options();

        $this->assertFalse($options->getIsRemoteEnabled());
        $this->assertFalse($options->getIsPhpEnabled());
        $this->assertFalse($options->getIsJavascriptEnabled());
        $this->assertSame('DejaVu Sans', $options->getDefaultFont());
        $this->assertSame(storage_path('framework/cache/dompdf'), $options->getFontCache());
        $this->assertDirectoryExists($options->getFontCache());
    }

    public function test_it_is_the_organizers_only()
    {
        $area = Area::factory()->for($this->event)->create(['tenant_id' => $this->tenant->id]);
        $manager = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $area->id]);
        $volunteer = Person::factory()->for($this->tenant)->create();

        foreach (['/rendiconto', '/rendiconto/csv', '/rendiconto/pdf'] as $uri) {
            foreach (['manager' => $manager, 'volunteer' => $volunteer] as $who => $person) {
                $this->assertSame(403, $this->actingAs($person)->get($uri)->getStatusCode(), "{$uri} as {$who}");
            }
        }
    }

    public function test_without_an_event_there_is_nothing_to_download()
    {
        $this->event->delete();

        $this->actingAs($this->organizer)->get('/rendiconto')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Manage/Statement')->where('event', null)->where('statement', null));
        $this->actingAs($this->organizer)->get('/rendiconto/csv')->assertNotFound();
        $this->actingAs($this->organizer)->get('/rendiconto/pdf')->assertNotFound();
    }
}
