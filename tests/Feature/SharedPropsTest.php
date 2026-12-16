<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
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
            // Ran an area last year only: still "manager", reading last
            // year's edition (D27, step 9.4).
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

    /**
     * @return array<string, array{string, bool|null}>
     */
    public static function readOnly(): array
    {
        return [
            'volunteer' => ['volunteer', null],
            'manager' => ['manager', false],
            'ex manager' => ['ex manager', true],
            'organizer' => ['organizer', false],
        ];
    }

    /**
     * `eventContext.current.readOnly`: the selected edition is only to read
     * (D27), so the menu leaves out Cassa and Comande and the pages their
     * actions. A volunteer has no context.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    #[DataProvider('readOnly')]
    public function test_the_context_says_whether_the_selected_edition_is_only_to_read(string $who, ?bool $readOnly)
    {
        $this->actingAs($this->people[$who]->fresh())->get('/me')->assertInertia(fn (Assert $page) => $readOnly === null
            ? $page->where('eventContext', null)
            : $page->where('eventContext.current.readOnly', $readOnly));
    }

    public function test_a_guest_has_no_user_and_no_role()
    {
        $this->get('/login')->assertInertia(
            fn (Assert $page) => $page->where('auth.user', null)->where('auth.role', null)
        );
    }

    /**
     * Exactly the keys that `SharedData` in resources/js/types describes: a
     * new one goes there too, and none is computed on every request for a
     * page that never reads it (the starter kit's `quote` was, until step 13).
     *
     * @see docs/review/03-roadmap.md step 13
     */
    public function test_every_page_shares_the_keys_that_shared_data_describes()
    {
        // A page with no props of its own: what it gets is only the shared.
        Route::middleware('web')->get('/_shared-props', fn () => Inertia::render('Welcome'));

        foreach ([null, 'volunteer', 'manager', 'organizer'] as $who) {
            if ($who !== null) {
                $this->actingAs($this->people[$who]->fresh());
            }

            $props = $this->get('/_shared-props')->assertOk()->viewData('page')['props'];

            $this->assertEqualsCanonicalizing(['errors', 'name', 'auth', 'flash', 'eventContext', 'modules'], array_keys($props), $who ?? 'guest');
            $this->assertEqualsCanonicalizing(['user', 'role'], array_keys($props['auth']), $who ?? 'guest');
            $this->assertEqualsCanonicalizing(['magicLink', 'accountInvite', 'recoveryRequested', 'success'], array_keys($props['flash']), $who ?? 'guest');
        }
    }

    /**
     * `auth.user` carries what the frontend reads, nothing more (ADR-010
     * point 4, step 7): the user menu (name, email), the profile form and its
     * verification notice. The TypeScript `User` describes these keys; a new
     * one is added here and there, never by a new column on `people`.
     *
     * Was test_auth_user_is_the_person_model_minus_the_secrets, which froze
     * the whole model until step 7.
     */
    #[DataProvider('roles')]
    public function test_auth_user_carries_only_what_the_frontend_reads(string $who)
    {
        $person = $this->people[$who]->fresh();

        $this->actingAs($person)->get('/settings/profile')->assertInertia(function (Assert $page) use ($person) {
            $this->assertSame([
                'id' => $person->id,
                'name' => $person->name,
                'email' => $person->email,
                'email_verified_at' => $person->email_verified_at?->toIso8601String(),
            ], $page->toArray()['props']['auth']['user']);
        });
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function pagesLoadingTheTenant(): array
    {
        return [
            'volunteer, /me' => ['volunteer', '/me', 0],
            'manager, /me' => ['manager', '/me', 0],
            'manager, /forniture' => ['manager', '/forniture', 0],
            // The invite panel of Gestione turni shares the join link (D16):
            // the token is there once, in `inviteUrl`.
            'manager, /manage/shifts' => ['manager', '/manage/shifts', 1],
            // Who only reads an edition that closed invites no one (D27).
            'ex manager, /manage/shifts' => ['ex manager', '/manage/shifts', 0],
        ];
    }

    /**
     * A page that reads `$person->tenant` loads it on the signed-in person,
     * and it no longer reaches the props through `auth.user`: neither the
     * invite token nor the settings.
     *
     * Was test_bug_adr010_auth_user_leaks_tenant_invite_token.
     *
     * @see docs/review/03-roadmap.md step 7
     */
    #[DataProvider('pagesLoadingTheTenant')]
    public function test_auth_user_carries_no_tenant(string $who, string $url, int $tokens)
    {
        $this->actingAs($this->people[$who]->fresh())->get($url)->assertOk()->assertInertia(function (Assert $page) use ($tokens) {
            $page->missing('auth.user.tenant');

            $props = json_encode($page->toArray()['props']);
            $this->assertSame($tokens, substr_count($props, $this->tenant->invite_token));
        });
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
