<?php

namespace Tests\Feature\Authorization;

use App\Enums\ManualNoticeKind;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\ManualNotice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Phase;
use App\Models\Product;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\SubArea;
use App\Models\Supplier;
use App\Models\Supply;
use App\Models\SupplyAttachment;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * One association with two editions, for the access matrix (roadmap step
 * 0.3). The past edition ended 60 days ago, past the 30 days of D27; the
 * current one starts in a week. Every module is on in both, so a module
 * switched off never answers 404 in place of the access check.
 *
 * Areas: Cucina and Bar in the current edition, Cucina in the past one.
 * Each has the same records (`sets`): a shift with an assigned and a
 * pending signup, the assigned one's entry on the list "da avvisare"
 * (step 12), a supply with its attachment, a till selling a product,
 * an order at that till with a line to prepare, a spare till with no
 * orders. The two Cucinas also carry their edition's own records: a till
 * with no area and its order, and an order with no till (older data).
 *
 * Actors (`actors`):
 * - organizer: runs the whole association;
 * - cucina, bar: area managers of the current Cucina and Bar;
 * - ex: area manager of the past Cucina only, no role in the current one;
 * - volunteer: on the current Cucina shift, no role;
 * - stranger: organizer of another association.
 */
trait AccessFixture
{
    /** @var array<string, Person> */
    protected array $actors;

    /** @var array<string, array<string, mixed>> current Cucina, current Bar, past Cucina */
    protected array $sets;

    protected Supplier $supplier;

    protected function setUpAccessFixture(): void
    {
        Storage::fake(SupplyAttachment::DISK);

        $tenant = Tenant::factory()->create();
        $person = fn (string $name, array $attributes = []) => Person::factory()->withPassword()
            ->create(['tenant_id' => $tenant->id, 'name' => $name, ...$attributes]);

        $past = $this->edition($tenant, 'Sagra passata', today()->subDays(63), today()->subDays(60));
        $current = $this->edition($tenant, 'Sagra corrente', today()->addWeek(), today()->addWeek()->addDays(2));

        $this->actors = [
            'organizer' => $person('Organizzatrice', ['is_organizer' => true]),
            'cucina' => $person('Responsabile cucina'),
            'bar' => $person('Responsabile bar'),
            'ex' => $person('Ex responsabile'),
            'volunteer' => Person::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Volontario']),
            'stranger' => Person::factory()->withPassword()->organizer()->create(['name' => 'Organizzatore di un\'altra associazione']),
        ];

        $this->supplier = Supplier::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Fornitore']);
        $this->sets = [
            'cucina' => $this->areaSet($current, 'Cucina', $this->actors['cucina'], $this->actors['volunteer']) + $this->eventSet($current),
            'bar' => $this->areaSet($current, 'Bar', $this->actors['bar']),
            'past' => $this->areaSet($past, 'Cucina passata', $this->actors['ex']) + $this->eventSet($past),
        ];
    }

    private function edition(Tenant $tenant, string $name, Carbon $startsOn, Carbon $endsOn): Event
    {
        $event = Event::factory()->create(['tenant_id' => $tenant->id, 'name' => $name]);
        Phase::factory()->create(['event_id' => $event->id, 'starts_on' => $startsOn->toDateString(), 'ends_on' => $endsOn->toDateString()]);

        return $event;
    }

    /**
     * An area of $event run by $manager, with one record of every kind.
     * $volunteer (or a new person) is assigned to its shift; a new
     * candidate waits on it.
     *
     * @return array<string, mixed>
     */
    private function areaSet(Event $event, string $name, Person $manager, ?Person $volunteer = null): array
    {
        $tenantId = $event->tenant_id;
        $day = Carbon::parse($event->phases()->value('starts_on'));

        $area = Area::factory()->create(['event_id' => $event->id, 'name' => $name]);
        $subArea = SubArea::factory()->create(['area_id' => $area->id, 'name' => "Postazione {$name}"]);
        $role = PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $area->id]);

        $shift = Shift::factory()->create([
            'area_id' => $area->id,
            'sub_area_id' => $subArea->id,
            'starts_at' => $day->copy()->setTime(18, 0),
            'ends_at' => $day->copy()->setTime(22, 0),
            'needed_people' => 4,
        ]);
        $volunteer ??= Person::factory()->create(['tenant_id' => $tenantId, 'name' => "Volontario {$name}"]);
        $candidate = Person::factory()->create(['tenant_id' => $tenantId, 'name' => "Candidato {$name}"]);
        $signup = ShiftSignup::factory()->assigned()->create(['shift_id' => $shift->id, 'person_id' => $volunteer->id]);
        $pending = ShiftSignup::factory()->create(['shift_id' => $shift->id, 'person_id' => $candidate->id, 'status' => SignupStatus::Available]);
        // The volunteer has no channel: their confirmation is to tell by hand.
        $notice = ManualNotice::query()->create([
            'tenant_id' => $tenantId,
            'area_id' => $area->id,
            'person_id' => $volunteer->id,
            'shift_signup_id' => $signup->id,
            'kind' => ManualNoticeKind::Confirmed,
            'message' => "Sei confermato per il turno di {$name}.",
            'until' => $shift->starts_at,
        ]);

        $supply = Supply::factory()->create(['event_id' => $event->id, 'area_id' => $area->id, 'supplier_id' => $this->supplier->id, 'description' => "Gas {$name}"]);
        $path = "supplies/{$supply->id}/fattura.pdf";
        Storage::disk(SupplyAttachment::DISK)->put($path, 'fattura');
        $attachment = SupplyAttachment::create([
            'tenant_id' => $tenantId,
            'supply_id' => $supply->id,
            'path' => $path,
            'name' => 'fattura.pdf',
            'mime' => 'application/pdf',
            'size' => 7,
        ]);

        $product = Product::factory()->create(['event_id' => $event->id, 'area_id' => $area->id, 'name' => "Panino {$name}"]);
        $till = Till::factory()->create(['event_id' => $event->id, 'area_id' => $area->id, 'name' => "Cassa {$name}"]);
        $till->products()->attach($product);
        $spareTill = Till::factory()->create(['event_id' => $event->id, 'area_id' => $area->id, 'name' => "Cassa {$name} di riserva"]);
        $order = Order::factory()->create(['event_id' => $event->id, 'till_id' => $till->id, 'paid' => true]);
        $item = OrderItem::create([
            'tenant_id' => $tenantId,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'name' => $product->name,
            'unit_price' => $product->price,
            'quantity' => 1,
            'status' => 'pending',
            'area_id' => $area->id,
        ]);

        return compact(
            'event', 'area', 'subArea', 'role', 'shift', 'volunteer', 'candidate', 'signup', 'pending', 'notice',
            'supply', 'attachment', 'product', 'till', 'spareTill', 'order', 'item',
        ) + ['day' => $day->toDateString()];
    }

    /**
     * $event's records that belong to no area: a till with no area, which
     * is the organizer's, with an order; an order with no till.
     *
     * @return array<string, mixed>
     */
    private function eventSet(Event $event): array
    {
        $eventTill = Till::factory()->create(['event_id' => $event->id, 'area_id' => null, 'name' => 'Cassa senza area']);

        return [
            'eventTill' => $eventTill,
            'eventOrder' => Order::factory()->create(['event_id' => $event->id, 'till_id' => $eventTill->id, 'paid' => true]),
            'looseOrder' => Order::factory()->create(['event_id' => $event->id, 'till_id' => null, 'paid' => true]),
        ];
    }
}
