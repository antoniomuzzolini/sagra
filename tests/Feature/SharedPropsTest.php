<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The props every page receives (ADR-001, ADR-010): `auth.role`, which drives
 * the sidebar, and `auth.user`.
 *
 * Each request signs in a fresh copy of the person, as the session guard does
 * in production: reusing the factory instance would carry relations loaded by
 * an earlier request, and miss the columns the factory didn't set.
 *
 * @see docs/review/03-roadmap.md step 0.6
 */
class SharedPropsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    /** @var array<string, Person> */
    private array $people;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-06-15 10:00');

        $this->tenant = Tenant::factory()->create();
        $this->tenant->inviteToken();

        $current = $this->edition('2027-06-20', ['shifts', 'supplies']);
        $past = $this->edition('2026-06-20', ['shifts']);
        $area = Area::factory()->for($current)->create(['tenant_id' => $this->tenant->id]);
        $oldArea = Area::factory()->for($past)->create(['tenant_id' => $this->tenant->id]);

        $this->people = [
            'volunteer' => Person::factory()->create(['tenant_id' => $this->tenant->id]),
            'manager' => $this->managerOf($area),
            // Ran an area last year only: still "manager" (D27, step 9.4).
            'ex manager' => $this->managerOf($oldArea),
            'organizer' => Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id]),
            'organizer and manager' => $this->managerOf($area, Person::factory()->organizer()->create(['tenant_id' => $this->tenant->id])),
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function roles(): array
    {
        return [
            'volunteer' => ['volunteer', 'volunteer'],
            'manager' => ['manager', 'manager'],
            'ex manager' => ['ex manager', 'manager'],
            'organizer' => ['organizer', 'organizer'],
            'organizer and manager' => ['organizer and manager', 'organizer'],
        ];
    }

    #[DataProvider('roles')]
    public function test_auth_role_says_what_the_person_is(string $who, string $role)
    {
        $this->actingAs($this->people[$who]->fresh())->get('/settings/profile')->assertInertia(
            fn (Assert $page) => $page->where('auth.role', $role)->where('auth.user.id', $this->people[$who]->id)
        );
    }

    public function test_a_guest_has_no_user_and_no_role()
    {
        $this->get('/login')->assertInertia(
            fn (Assert $page) => $page->where('auth.user', null)->where('auth.role', null)
        );
    }

    /**
     * Today `auth.user` is the whole Person model minus `$hidden`: these exact
     * keys. Step 7 replaces it with the fields the frontend reads; until then
     * a new column on `people` must show up here, not silently in every page.
     */
    #[DataProvider('roles')]
    public function test_auth_user_is_the_person_model_minus_the_secrets(string $who)
    {
        $this->actingAs($this->people[$who]->fresh())->get('/settings/profile')->assertInertia(function (Assert $page) {
            $keys = array_keys($page->toArray()['props']['auth']['user']);
            sort($keys);

            $this->assertSame([
                'created_at',
                'deleted_at',
                'email',
                'email_verified_at',
                'id',
                'is_organizer',
                'link_requested_at',
                'name',
                'notification_preferences',
                'phone',
                'tenant_id',
                'updated_at',
            ], $keys);
        });
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function pagesLoadingTheTenant(): array
    {
        return [
            'volunteer, /me' => ['volunteer', '/me'],
            'manager, /me' => ['manager', '/me'],
            'manager, /forniture' => ['manager', '/forniture'],
            'manager, /manage/shifts' => ['manager', '/manage/shifts'],
        ];
    }

    /**
     * A page that reads `$person->tenant` loads it on the signed-in person,
     * and `auth.user` serializes it: invite token and settings included.
     *
     * @see docs/review/03-roadmap.md step 7
     */
    #[DataProvider('pagesLoadingTheTenant')]
    public function test_bug_adr010_auth_user_leaks_tenant_invite_token(string $who, string $url)
    {
        $this->actingAs($this->people[$who]->fresh())->get($url)->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('auth.user.tenant.invite_token', $this->tenant->invite_token)
        );
    }

    /**
     * @param  array<int, string>  $modules
     */
    private function edition(string $startsOn, array $modules): Event
    {
        $event = Event::factory()->create(['tenant_id' => $this->tenant->id, 'enabled_modules' => $modules]);
        $event->phases()->create([
            'tenant_id' => $this->tenant->id,
            'type' => 'service',
            'starts_on' => $startsOn,
            'ends_on' => $startsOn,
        ]);

        return $event;
    }

    private function managerOf(Area $area, ?Person $person = null): Person
    {
        $person ??= Person::factory()->withPassword()->create(['tenant_id' => $this->tenant->id]);
        PersonRole::factory()->for($person)->create([
            'tenant_id' => $this->tenant->id,
            'event_id' => $area->event_id,
            'role' => Role::AreaManager,
            'area_id' => $area->id,
        ]);

        return $person;
    }
}
