<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ManualNoticeKind;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\ManualNotice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPaymentChange;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Phase;
use App\Models\PosTelemetryReport;
use App\Models\Product;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\SubArea;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Tenant;
use App\Models\Till;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Two complete associations, A and B, for the tenancy tests (roadmap step
 * 0.2). Each has a current event with every module on, so a module switched
 * off never answers 404 in place of the tenant check, and one record of every
 * kind a route can address. Every free-text field of a tenant carries its
 * marker ("mrka" for A, "mrkb" for B), so a leak shows up as the marker in a
 * page of the other tenant.
 */
trait TwoTenants
{
    /** @var array<string, mixed> */
    protected array $a;

    /** @var array<string, mixed> */
    protected array $b;

    protected function setUpTwoTenants(): void
    {
        Storage::fake(SupplyAttachment::DISK);

        $this->a = $this->buildTenant('mrka');
        $this->b = $this->buildTenant('mrkb');
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildTenant(string $marker): array
    {
        $tenant = Tenant::factory()->create(['name' => "Associazione {$marker}", 'slug' => "associazione-{$marker}"]);
        $person = fn (array $attributes, bool $account = false) => ($account ? Person::factory()->withPassword() : Person::factory())
            ->create(['tenant_id' => $tenant->id, ...$attributes]);

        $organizer = $person(['name' => "Organizzatore {$marker}", 'email' => "organizzatore.{$marker}@example.com", 'is_organizer' => true], true);
        $manager = $person(['name' => "Responsabile {$marker}", 'email' => "responsabile.{$marker}@example.com"], true);
        $volunteer = $person(['name' => "Volontario {$marker}", 'email' => "volontario.{$marker}@example.com"]);
        $candidate = $person(['name' => "Candidato {$marker}", 'email' => "candidato.{$marker}@example.com"]);

        $day = today()->addWeek();
        $event = Event::factory()->create(['tenant_id' => $tenant->id, 'name' => "Sagra {$marker}"]);
        Phase::factory()->create(['event_id' => $event->id, 'starts_on' => $day->toDateString(), 'ends_on' => $day->copy()->addDays(2)->toDateString()]);
        $area = Area::factory()->create(['event_id' => $event->id, 'name' => "Cucina {$marker}"]);
        $subArea = SubArea::factory()->create(['area_id' => $area->id, 'name' => "Griglia {$marker}"]);
        $managerRole = PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $area->id]);

        $shift = Shift::factory()->create([
            'area_id' => $area->id,
            'sub_area_id' => $subArea->id,
            'starts_at' => $day->copy()->setTime(18, 0),
            'ends_at' => $day->copy()->setTime(22, 0),
            'notes' => "Note {$marker}",
        ]);
        // The volunteer is on the shift (withdraw, substitution); the
        // candidate has only said "ci sono" (moderation).
        $signup = ShiftSignup::factory()->assigned()->create(['shift_id' => $shift->id, 'person_id' => $volunteer->id]);
        $pending = ShiftSignup::factory()->create(['shift_id' => $shift->id, 'person_id' => $candidate->id, 'status' => SignupStatus::Available]);
        // Whom a notification could not reach, to tell by hand (step 12).
        $notice = ManualNotice::query()->create([
            'tenant_id' => $tenant->id,
            'area_id' => $area->id,
            'person_id' => $volunteer->id,
            'shift_signup_id' => $signup->id,
            'kind' => ManualNoticeKind::Confirmed,
            'message' => "Sei confermato per il turno di Cucina {$marker}.",
            'until' => $shift->starts_at,
        ]);
        $volunteer->createMagicLink();

        $product = Product::factory()->create(['event_id' => $event->id, 'area_id' => $area->id, 'sub_area_id' => $subArea->id, 'name' => "Panino {$marker}"]);
        $till = Till::factory()->create(['event_id' => $event->id, 'area_id' => $area->id, 'name' => "Cassa {$marker}"]);
        $till->products()->attach($product);
        // A till with orders can't be deleted (step 1.1): deleting goes here.
        $spareTill = Till::factory()->create(['event_id' => $event->id, 'area_id' => $area->id, 'name' => "Cassa di riserva {$marker}"]);
        // An event with orders or supplies can't be deleted (step 1.3):
        // deleting goes to an edition with nothing in it.
        $spareEvent = Event::factory()->create(['tenant_id' => $tenant->id, 'name' => "Edizione vuota {$marker}"]);
        $order = Order::factory()->create(['event_id' => $event->id, 'till_id' => $till->id, 'notes' => "Ordine {$marker}", 'created_by' => $organizer->id]);
        $item = OrderItem::create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'unit_price' => $product->price,
            'quantity' => 2,
            'status' => 'pending',
            'area_id' => $area->id,
            'sub_area_id' => $subArea->id,
        ]);
        // Its payment changed once after the sale (step 4.4).
        OrderPaymentChange::create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'paid' => true,
            'payment_method' => 'card',
            'person_id' => $manager->id,
        ]);
        // The counter its sales draw their numbers from (step 4.2).
        DB::table('event_order_counters')->insert(['event_id' => $event->id, 'last_number' => $order->number]);
        // What its till counted of the connection (step 3.2).
        PosTelemetryReport::create([
            'tenant_id' => $tenant->id,
            'event_id' => $event->id,
            'page' => 'cassa',
            'till_id' => $till->id,
            'device' => '0a1b2c3d',
            'requests' => 40,
            'network_errors' => 1,
            'slow_requests' => 2,
            'expired_sessions' => 0,
            'server_errors' => 0,
            'started_at' => now()->subMinutes(5),
            'ended_at' => now(),
        ]);

        $supplier = Supplier::factory()->create(['tenant_id' => $tenant->id, 'name' => "Fornitore {$marker}", 'email' => "fornitore.{$marker}@example.com", 'notes' => "Note {$marker}"]);
        $supply = Supply::factory()->create(['event_id' => $event->id, 'supplier_id' => $supplier->id, 'area_id' => $area->id, 'description' => "Gas {$marker}", 'notes' => "Note {$marker}"]);
        $path = "supplies/{$supply->id}/fattura-{$marker}.pdf";
        Storage::disk(SupplyAttachment::DISK)->put($path, "fattura {$marker}");
        $attachment = SupplyAttachment::create([
            'tenant_id' => $tenant->id,
            'supply_id' => $supply->id,
            'path' => $path,
            'name' => "fattura-{$marker}.pdf",
            'mime' => 'application/pdf',
            'size' => 13,
        ]);

        return compact(
            'tenant', 'organizer', 'manager', 'volunteer', 'candidate', 'event', 'area', 'subArea', 'managerRole',
            'shift', 'signup', 'pending', 'notice', 'product', 'till', 'spareTill', 'spareEvent', 'order', 'item', 'supplier', 'supply', 'attachment',
        ) + ['marker' => $marker, 'day' => $day->toDateString()];
    }

    /**
     * Everything tenant $tenant owns: every row of every table with a
     * tenant_id, its till menus, its events' order counters, its people's
     * push subscriptions, its own tenants row and its attachment files.
     *
     * @param  array<string, mixed>  $tenant
     * @return array<string, mixed>
     */
    protected function snapshot(array $tenant): array
    {
        $id = $tenant['tenant']->id;
        $rows = fn ($query) => $query->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $snapshot = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (Schema::hasColumn($table, 'tenant_id')) {
                $snapshot[$table] = $rows(DB::table($table)->where('tenant_id', $id));
            }
        }

        $snapshot['tenants'] = $rows(DB::table('tenants')->where('id', $id));
        $snapshot['product_till'] = $rows(DB::table('product_till')->whereIn('till_id', DB::table('tills')->where('tenant_id', $id)->select('id')));
        $snapshot['event_order_counters'] = DB::table('event_order_counters')
            ->whereIn('event_id', DB::table('events')->where('tenant_id', $id)->select('id'))
            ->orderBy('event_id')->get()->map(fn ($row) => (array) $row)->all();
        $snapshot['push_subscriptions'] = $rows(DB::table('push_subscriptions')
            ->where('subscribable_type', (new Person)->getMorphClass())
            ->whereIn('subscribable_id', DB::table('people')->where('tenant_id', $id)->select('id')));
        $snapshot['files'] = collect(Storage::disk(SupplyAttachment::DISK)->allFiles())
            ->filter(fn (string $file) => str_contains($file, $tenant['marker']))
            ->mapWithKeys(fn (string $file) => [$file => md5(Storage::disk(SupplyAttachment::DISK)->get($file))])
            ->sort()
            ->all();

        return $snapshot;
    }

    /**
     * What a queue worker starts from: no request, no session, no person,
     * no resolved state. The test keeps its own TenantContext: the commands
     * it runs next start with one of their own (TestCase).
     */
    protected function resetToAWorker(): void
    {
        $test = app(TenantContext::class);
        app('session.store')->flush();
        // The console's own request, as SetRequestForConsole makes it.
        app()->instance('request', Request::create(config('app.url')));
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        Facade::clearResolvedInstances();
        app()->instance(TenantContext::class, $test);
        $this->assertTrue(auth()->guest());
    }

    /**
     * The one message sent to $email, as text (subject and body).
     */
    protected function mailTo(string $email): string
    {
        /** @var ArrayTransport $transport */
        $transport = app('mail.manager')->mailer('array')->getSymfonyTransport();
        $messages = $transport->messages()
            ->filter(fn ($message) => collect($message->getEnvelope()->getRecipients())->contains(fn ($address) => $address->getAddress() === $email));

        $this->assertCount(1, $messages, "mail to {$email}");

        return quoted_printable_decode($messages->first()->toString());
    }
}
