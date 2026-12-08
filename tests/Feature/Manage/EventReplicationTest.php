<?php

namespace Tests\Feature\Manage;

use App\Actions\AssignDepartment;
use App\Actions\ReplicateEdition;
use App\Enums\Role;
use App\Enums\SignupStatus;
use App\Models\Area;
use App\Models\Event;
use App\Models\Order;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Product;
use App\Models\Shift;
use App\Models\ShiftSignup;
use App\Models\SubArea;
use App\Models\Supply;
use App\Models\Tenant;
use App\Models\Till;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class EventReplicationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Person $organizer;

    private Event $source;

    private Area $area;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->organizer = Person::factory()->organizer()->for($this->tenant)->create();

        // Source edition: prep phase then a service weekend.
        $this->source = Event::factory()->for($this->tenant)->create(['name' => 'Sagra 2026']);
        $this->source->phases()->create(['tenant_id' => $this->tenant->id, 'type' => 'preparation', 'starts_on' => '2026-07-01', 'ends_on' => '2026-07-03']);
        $this->source->phases()->create(['tenant_id' => $this->tenant->id, 'type' => 'service', 'starts_on' => '2026-07-04', 'ends_on' => '2026-07-05']);

        $this->area = Area::factory()->for($this->source)->create(['tenant_id' => $this->tenant->id, 'name' => 'Cucina', 'family' => 'food_service']);

        // A shift with a signup: the shift travels, the signup doesn't.
        $shift = Shift::factory()->for($this->area)->create([
            'tenant_id' => $this->tenant->id,
            'starts_at' => '2026-07-04 18:00',
            'ends_at' => '2026-07-04 22:00',
            'needed_people' => 6,
            'notes' => 'Portare i coltelli',
        ]);
        $volunteer = Person::factory()->for($this->tenant)->create();
        ShiftSignup::factory()->for($shift)->for($volunteer)->create(['tenant_id' => $this->tenant->id, 'status' => SignupStatus::Assigned]);
    }

    /**
     * A sub-area with the source's shift on it, a product it prepares, and
     * a till of the area selling that product.
     *
     * @return array{SubArea, Product, Till}
     */
    private function withSubAreaListinoAndTill(): array
    {
        $grill = SubArea::factory()->for($this->area)->create(['name' => 'Griglia']);
        $this->area->shifts()->sole()->update(['sub_area_id' => $grill->id]);
        $panino = Product::factory()->for($this->source)->create([
            'area_id' => $this->area->id,
            'sub_area_id' => $grill->id,
            'name' => 'Panino salamella',
            'price' => '5.50',
        ]);
        $till = Till::factory()->for($this->source)->create(['area_id' => $this->area->id, 'name' => 'Cassa cucina']);
        $till->products()->attach($panino);

        return [$grill, $panino, $till];
    }

    private function replicate(array $overrides = [])
    {
        return $this->actingAs($this->organizer)->post("/events/{$this->source->id}/replicate", array_merge([
            'name' => 'Sagra 2027',
            'starts_on' => '2027-07-01',
        ], $overrides));
    }

    public function test_it_copies_the_skeleton_onto_the_new_dates()
    {
        $this->replicate()->assertRedirect();

        $new = Event::where('name', 'Sagra 2027')->firstOrFail();
        $new->load('phases', 'areas.shifts');

        // Phases remapped by the whole-year offset, structure intact.
        $this->assertEqualsCanonicalizing(
            ['2027-07-01', '2027-07-04'],
            $new->phases->map(fn ($p) => $p->starts_on->toDateString())->all(),
        );
        $this->assertSame('2027-07-05', $new->endsOn()->toDateString());

        // Area copied with its family.
        $this->assertCount(1, $new->areas);
        $newArea = $new->areas->first();
        $this->assertSame('Cucina', $newArea->name);
        $this->assertSame('food_service', $newArea->family->value);

        // Shift copied, remapped, headcount and notes travel.
        $this->assertCount(1, $newArea->shifts);
        $newShift = $newArea->shifts->first();
        $this->assertSame('2027-07-04 18:00', $newShift->starts_at->format('Y-m-d H:i'));
        $this->assertSame('2027-07-04 22:00', $newShift->ends_at->format('Y-m-d H:i'));
        $this->assertSame(6, $newShift->needed_people);
        $this->assertSame('Portare i coltelli', $newShift->notes);
    }

    /**
     * @see docs/review/03-roadmap.md step 5.2
     */
    public function test_replicated_areas_keep_their_department()
    {
        $department = (new AssignDepartment)($this->area);

        $this->replicate()->assertRedirect();

        $newArea = Event::where('name', 'Sagra 2027')->firstOrFail()->areas()->sole();
        $this->assertNotSame($this->area->id, $newArea->id);
        $this->assertSame($department->id, $newArea->department_id);
    }

    public function test_availabilities_and_assignments_never_travel()
    {
        $this->replicate()->assertRedirect();

        $new = Event::where('name', 'Sagra 2027')->firstOrFail();
        $newShiftIds = Shift::whereIn('area_id', $new->areas()->pluck('id'))->pluck('id');

        $this->assertSame(0, ShiftSignup::whereIn('shift_id', $newShiftIds)->count());
    }

    public function test_area_managers_travel()
    {
        $manager = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id,
            'person_id' => $manager->id,
            'event_id' => $this->source->id,
            'area_id' => $this->area->id,
            'role' => Role::AreaManager,
        ]);

        $this->replicate()->assertRedirect();

        $new = Event::where('name', 'Sagra 2027')->firstOrFail();
        $newArea = $new->areas()->first();

        $this->assertTrue(
            PersonRole::where('event_id', $new->id)->where('area_id', $newArea->id)->where('person_id', $manager->id)->exists()
        );
    }

    public function test_a_soft_deleted_managers_role_is_skipped()
    {
        $manager = Person::factory()->for($this->tenant)->create();
        PersonRole::factory()->create([
            'tenant_id' => $this->tenant->id,
            'person_id' => $manager->id,
            'event_id' => $this->source->id,
            'area_id' => $this->area->id,
            'role' => Role::AreaManager,
        ]);
        $manager->delete();

        $this->replicate()->assertRedirect();

        $new = Event::where('name', 'Sagra 2027')->firstOrFail();
        $this->assertSame(0, PersonRole::where('event_id', $new->id)->count());
    }

    /**
     * Was test_bug_adr007_replication_drops_sub_areas_listino_and_tills (the
     * audit's P1): the copy lost the sub-areas, the shifts' sub-area, the
     * listino and the tills. Now each comes along, pointing at the new
     * edition's copies, and the old edition keeps its own.
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_replication_copies_sub_areas_listino_and_tills()
    {
        [$grill, $panino, $till] = $this->withSubAreaListinoAndTill();

        $this->replicate()->assertRedirect();

        $new = Event::where('name', 'Sagra 2027')->firstOrFail();
        $newArea = $new->areas()->sole();
        $newGrill = $newArea->subAreas()->sole();
        $this->assertSame('Griglia', $newGrill->name);
        $this->assertNotSame($grill->id, $newGrill->id);
        $this->assertSame($newGrill->id, $newArea->shifts()->sole()->sub_area_id);

        $newPanino = Product::query()->where('event_id', $new->id)->sole();
        $this->assertSame(
            ['tenant_id' => $this->tenant->id, 'area_id' => $newArea->id, 'sub_area_id' => $newGrill->id, 'name' => 'Panino salamella', 'price' => '5.50', 'active' => true],
            $newPanino->only(['tenant_id', 'area_id', 'sub_area_id', 'name', 'price', 'active']),
        );

        $newTill = Till::query()->where('event_id', $new->id)->sole();
        $this->assertSame(['tenant_id' => $this->tenant->id, 'area_id' => $newArea->id, 'name' => 'Cassa cucina'], $newTill->only(['tenant_id', 'area_id', 'name']));
        $this->assertSame([$newPanino->id], $newTill->products()->pluck('products.id')->all());

        // The old edition is as it was.
        $this->assertSame($grill->id, $this->area->shifts()->sole()->sub_area_id);
        $this->assertSame([$panino->id], $till->products()->pluck('products.id')->all());
        $this->assertSame(1, Product::query()->where('event_id', $this->source->id)->count());
    }

    /**
     * A till that never had a menu sells the whole listino, and so does
     * its copy. A product nobody prepares, or switched off, stays so.
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_a_till_without_a_menu_and_loose_products_copy_as_they_are()
    {
        Till::factory()->for($this->source)->create(['name' => 'Cassa centrale']);
        Product::factory()->for($this->source)->create(['name' => 'Acqua', 'active' => false]);
        // Another edition's listino and tills stay out of the copy.
        $other = Event::factory()->for($this->tenant)->create(['name' => 'Festa d\'inverno']);
        Till::factory()->for($other)->create(['name' => 'Cassa inverno']);
        Product::factory()->for($other)->create(['name' => 'Vin brulé']);

        $this->replicate()->assertRedirect();

        $new = Event::where('name', 'Sagra 2027')->firstOrFail();
        $till = Till::query()->where('event_id', $new->id)->sole();
        $this->assertNull($till->area_id);
        $this->assertSame(0, $till->products()->count());
        $water = Product::query()->where('event_id', $new->id)->sole();
        $this->assertSame([null, null, false], [$water->area_id, $water->sub_area_id, $water->active]);
    }

    /**
     * The copy is one write: a module that fails leaves no new edition
     * behind, not even the core's part.
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_a_module_that_fails_undoes_the_whole_copy()
    {
        $this->withSubAreaListinoAndTill();
        Till::creating(fn () => throw new RuntimeException('No tills today.'));

        $this->replicate()->assertServerError();

        $this->assertSame(['Sagra 2026'], Event::query()->pluck('name')->all());
        $this->assertSame(1, Area::query()->count());
        $this->assertSame(1, SubArea::query()->count());
        $this->assertSame(1, Shift::query()->count());
        $this->assertSame(1, Product::query()->count());
    }

    /**
     * The Action checks its caller itself (D23), whichever way it is
     * reached.
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_only_an_organizer_of_the_association_may_replicate_through_the_action()
    {
        $replicate = app(ReplicateEdition::class);
        $strangers = [
            Person::factory()->for($this->tenant)->create(),
            Person::factory()->organizer()->for(Tenant::factory())->create(),
        ];

        foreach ($strangers as $stranger) {
            try {
                $replicate($stranger, $this->source, 'Sagra 2027', now()->addYear());
                $this->fail('The Action let a stranger in.');
            } catch (AuthorizationException) {
                // Refused, as it should.
            }
        }

        $this->assertSame(1, Event::query()->count());
        $this->assertSame('Sagra 2027', $replicate($this->organizer, $this->source, 'Sagra 2027', now()->addYear())->name);
    }

    /**
     * What the edition took in and spent stays with it.
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_supplies_and_orders_never_travel()
    {
        Supply::factory()->for($this->source)->create();
        Order::factory()->for($this->source)->create();

        $this->replicate()->assertRedirect();

        $new = Event::where('name', 'Sagra 2027')->firstOrFail();
        $this->assertSame(0, Supply::query()->where('event_id', $new->id)->count());
        $this->assertSame(0, Order::query()->where('event_id', $new->id)->count());
        $this->assertSame(1, Supply::query()->where('event_id', $this->source->id)->count());
        $this->assertSame(1, Order::query()->where('event_id', $this->source->id)->count());
    }

    /**
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_phase_types_are_kept()
    {
        $this->source->phases()->create(['tenant_id' => $this->tenant->id, 'type' => 'teardown', 'starts_on' => '2026-07-06', 'ends_on' => '2026-07-06']);

        $this->replicate()->assertRedirect();

        $phases = Event::where('name', 'Sagra 2027')->firstOrFail()->phases()->orderBy('starts_on')->get();
        $this->assertSame(['preparation', 'service', 'teardown'], $phases->map(fn ($phase) => $phase->type->value)->all());
        $this->assertSame('2027-07-06', $phases->last()->starts_on->toDateString());
    }

    /**
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_a_source_without_phases_is_refused_and_nothing_is_made()
    {
        $empty = Event::factory()->for($this->tenant)->create(['name' => 'Bozza']);

        $this->actingAs($this->organizer)->post("/events/{$empty->id}/replicate", ['name' => 'Copia', 'starts_on' => '2027-07-01'])
            ->assertSessionHasErrors(['starts_on' => 'Questo evento non ha fasi da replicare.']);

        $this->assertSame(['Bozza', 'Sagra 2026'], Event::query()->orderBy('name')->pluck('name')->all());
    }

    /**
     * An edition from before the modules (enabled_modules null) runs Turni
     * only, and so does its copy.
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_a_legacy_edition_copies_as_shifts_only()
    {
        $this->source->forceFill(['enabled_modules' => null])->save();

        $this->replicate()->assertRedirect();

        $this->assertSame(['shifts'], Event::where('name', 'Sagra 2027')->firstOrFail()->enabled_modules);
    }

    /**
     * Copying onto earlier dates works the same, and tells nobody.
     *
     * @see docs/review/03-roadmap.md step 5.4
     */
    public function test_it_replicates_into_the_past()
    {
        Notification::fake();

        $this->replicate(['name' => 'Sagra 2025', 'starts_on' => '2025-07-03'])->assertRedirect();

        $new = Event::where('name', 'Sagra 2025')->firstOrFail();
        $this->assertSame('2025-07-03', $new->startsOn()->toDateString());
        $this->assertSame('2025-07-06 18:00', $new->areas()->sole()->shifts()->sole()->starts_at->format('Y-m-d H:i'));
        Notification::assertNothingSent();
    }

    public function test_it_needs_a_name_and_a_start_date()
    {
        $this->replicate(['name' => '', 'starts_on' => ''])
            ->assertSessionHasErrors(['name', 'starts_on']);
    }

    public function test_only_the_owning_tenant_can_replicate()
    {
        $stranger = Person::factory()->organizer()->for(Tenant::factory())->create();

        $this->actingAs($stranger)->post("/events/{$this->source->id}/replicate", [
            'name' => 'Rubata',
            'starts_on' => '2027-07-01',
        ])->assertNotFound();

        $this->assertDatabaseMissing('events', ['name' => 'Rubata']);
    }

    public function test_a_non_organizer_cannot_replicate()
    {
        $volunteer = Person::factory()->for($this->tenant)->create();

        $this->actingAs($volunteer)->post("/events/{$this->source->id}/replicate", [
            'name' => 'Nope',
            'starts_on' => '2027-07-01',
        ])->assertForbidden();
    }
}
