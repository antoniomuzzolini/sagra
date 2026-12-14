<?php

namespace Tests\Feature\Authorization;

use App\Enums\SignupStatus;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Shift;
use App\Models\ShiftSignup;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may do what in the core (ADR-005, D27): Gestione turni, the area
 * manager's pages and the management actions on /me, for each actor of
 * AccessFixture on the records of the current Cucina and of the past one.
 * The routes behind `organizer` are read from the router. The format is in
 * ChecksAccess.
 *
 * @see docs/review/03-roadmap.md step 0.3
 */
class AccessMatrixTest extends TestCase
{
    use AccessFixture;
    use ChecksAccess;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp(); // builds the fixture (setUpAccessFixture)

        Notification::fake();
    }

    /**
     * @return array<string, array{string, string, Closure, array<string, mixed>}>
     */
    public static function routes(): array
    {
        $none = fn (array $r) => [];
        $shift = fn (array $r) => ['date' => $r['day'], 'start_time' => '10:00', 'end_time' => '12:00', 'needed_people' => 2];
        $managerPage = ['organizer' => 200, 'cucina' => 200, 'bar' => 200, 'ex' => 200, 'volunteer' => 403, 'stranger' => 403];
        // An action on the area of the record: its manager and the organizer.
        // Anyone else gets 404, as if the record did not exist.
        $areaAction = [
            'organizer' => [302, 302],
            'cucina' => [302, 404],
            'bar' => [404, 404],
            // A role of an edition that closed reads its records (D27).
            'ex' => [404, 403],
            'volunteer' => [404, 404],
            'stranger' => [404, 404],
        ];

        return [
            'GET manage/shifts' => ['get', 'manage/shifts', $none, [
                'organizer' => 200, 'cucina' => 200, 'bar' => 200, 'ex' => 200, 'volunteer' => 403, 'stranger' => 200,
            ]],
            'GET manage/overview' => ['get', 'manage/overview', $none, $managerPage],
            'GET manage/calendar' => ['get', 'manage/calendar', $none, $managerPage],
            'GET manage/people' => ['get', 'manage/people', $none, $managerPage],
            'POST me/people' => ['post', 'me/people', fn (array $r) => ['name' => 'Volontario nuovo'], [
                'organizer' => 302, 'cucina' => 302, 'bar' => 302, 'ex' => 403, 'volunteer' => 404, 'stranger' => 404,
            ]],
            'POST me/areas/{area}/shifts' => ['post', 'me/areas/{area}/shifts', $shift, $areaAction],
            'PUT me/shifts/{shift}' => ['put', 'me/shifts/{shift}', $shift, $areaAction],
            'DELETE me/shifts/{shift}' => ['delete', 'me/shifts/{shift}', $none, $areaAction],
            'POST me/shifts/{shift}/assign' => ['post', 'me/shifts/{shift}/assign', fn (array $r) => ['name' => 'Volontario al volo'], $areaAction],
            'PUT me/signups/{pending}' => ['put', 'me/signups/{pending}', fn (array $r) => ['status' => 'assigned'], $areaAction],
            'DELETE me/signups/{pending}' => ['delete', 'me/signups/{pending}', $none, $areaAction],
            'POST me/notices/{notice}/done' => ['post', 'me/notices/{notice}/done', $none, $areaAction],
            'POST areas/{area}/shifts/replicate-day' => ['post', 'areas/{area}/shifts/replicate-day', fn (array $r) => [
                'source_date' => $r['day'], 'target_date' => date('Y-m-d', strtotime($r['day'].' +1 day')),
            ], $areaAction],
            'DELETE areas/{area}/shifts/day/{day}' => ['delete', 'areas/{area}/shifts/day/{day}', $none, $areaAction],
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

    /**
     * Every route behind the `organizer` middleware, read from the router,
     * so a new one is covered from the start.
     */
    public function test_organizer_routes_refuse_every_other_role()
    {
        $records = $this->sets['cucina'] + ['person' => $this->actors['volunteer'], 'personRole' => $this->sets['cucina']['role']];
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn (Route $route) => in_array('organizer', $route->gatherMiddleware(), true));

        $this->assertGreaterThan(30, $routes->count());

        foreach ($routes as $route) {
            $method = collect($route->methods())->first(fn (string $m) => $m !== 'HEAD');
            foreach ($route->parameterNames() as $parameter) {
                $this->assertArrayHasKey($parameter, $records, "no record for {{$parameter}} in {$route->uri()}");
            }

            foreach (['cucina', 'bar', 'ex', 'volunteer'] as $actor) {
                $status = $this->send($this->actors[$actor], $method, $route->uri(), $records)->getStatusCode();
                $this->assertSame(403, $status, "{$method} {$route->uri()} as {$actor}");
            }

            // The organizer's request changes data (it may delete the person
            // the next route needs): it runs in a savepoint, then rolls back.
            DB::beginTransaction();
            $status = $this->send($this->actors['organizer'], $method, $route->uri(), $records)->getStatusCode();
            DB::rollBack();
            $this->assertNotContains($status, [403, 404], "{$method} {$route->uri()} as organizer");
        }
    }

    // The past role, unchanged by step 9.4: it reads its edition.

    public function test_a_past_role_still_reads_as_manager()
    {
        $this->actingAs($this->actors['ex'])->get('/me')
            ->assertInertia(fn (Assert $page) => $page->where('auth.role', 'manager'));
    }

    public function test_a_past_role_lands_on_the_manager_overview_after_login()
    {
        $this->post('/login', ['email' => $this->actors['ex']->email, 'password' => 'password'])
            ->assertRedirect('/manage/overview');
    }

    public function test_a_past_role_reads_its_past_edition_on_the_manager_pages()
    {
        $this->actingAs($this->actors['ex'])->get('/manage/overview')
            ->assertInertia(fn (Assert $page) => $page->where('areas', fn ($areas) => collect($areas)->pluck('name')->all() === ['Cucina passata']));
    }

    // Manager pages with roles in two editions: only the selected one.

    public function test_a_manager_with_roles_in_two_editions_sees_only_the_selected_one()
    {
        $manager = $this->actors['cucina'];
        PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $this->sets['past']['area']->id]);
        $names = fn ($areas) => collect($areas)->pluck('name')->all();

        foreach (['current' => 'Cucina', 'past' => 'Cucina passata'] as $edition => $area) {
            if ($edition === 'past') {
                $this->actingAs($manager)->post('/current-event', ['event_id' => $this->sets['past']['event']->id])->assertRedirect();
            }

            $this->actingAs($manager)->get('/manage/overview')
                ->assertInertia(fn (Assert $page) => $page->where('areas', fn ($areas) => $names($areas) === [$area]));
            $this->actingAs($manager)->get('/manage/calendar')
                ->assertInertia(fn (Assert $page) => $page->where('schedule.areas', fn ($areas) => $names($areas) === [$area]));
            $this->actingAs($manager)->get('/manage/shifts')
                ->assertInertia(fn (Assert $page) => $page->where('areas', fn ($areas) => $names($areas) === [$area]));
            $this->actingAs($manager)->get('/manage/people')
                ->assertInertia(fn (Assert $page) => $page->where('people', fn ($people) => collect($people)->pluck('name')->contains("Candidato {$area}")
                    && ! collect($people)->pluck('name')->contains($edition === 'past' ? 'Candidato Cucina' : 'Candidato Cucina passata')));
        }
    }

    // D27 at its edges (block 9, prima del cambio; step 9.4): the 30 days
    // after the last day end at midnight, and two editions open at once.

    /**
     * The past role at the end of its 30 days: days after the last day,
     * time, method, uri, record set, outcome now, target, step (step 9.4
     * reached every target).
     *
     * @return array<string, array{int, string, string, string, ?string, int, int, ?string}>
     */
    public static function window(): array
    {
        $cells = [];
        foreach (['day 30, 23:59:59' => [30, '23:59:59', false], 'day 31, 00:00' => [31, '00:00:00', true]] as $moment => [$days, $time, $over]) {
            $cells["GET cassa · {$moment}"] = [$days, $time, 'get', 'cassa', null, $over ? 403 : 200, $over ? 403 : 200, null];
            // Reading stays (9.4): the manager pages of the past edition.
            $cells["GET manage/overview · {$moment}"] = [$days, $time, 'get', 'manage/overview', null, 200, 200, null];
            $cells["POST me/areas/{area}/shifts · {$moment}"] = [$days, $time, 'post', 'me/areas/{area}/shifts', 'past', $over ? 403 : 302, $over ? 403 : 302, null];
        }

        return $cells;
    }

    #[DataProvider('window')]
    public function test_the_past_role_at_the_end_of_its_30_days(int $days, string $time, string $method, string $uri, ?string $set, int $now, int $target, ?string $step)
    {
        $lastDay = $this->sets['past']['event']->phases()->max('ends_on');
        $this->travelTo(Carbon::parse($lastDay)->addDays($days)->setTimeFromTimeString($time));
        $records = $set ? $this->sets[$set] : $this->sets['cucina'];
        $body = $method === 'post' ? ['date' => $records['day'], 'start_time' => '10:00', 'end_time' => '12:00', 'needed_people' => 2] : [];

        $this->assertOutcome($now, $this->send($this->actors['ex'], $method, $uri, $records, $body), "{$method} {$uri} as ex (target {$target})");
    }

    public function test_every_window_target_names_the_step_that_changes_it()
    {
        foreach (self::window() as $name => [, , , , , $now, $target, $step]) {
            $this->assertSame($step === null, $now === $target, $name);
        }
    }

    /**
     * A second edition running now, next to the current one (which starts
     * in a week): the Griglia, run by its own responsabile.
     *
     * @return array<string, mixed>
     */
    private function runningEdition(): array
    {
        $griglia = Person::factory()->withPassword()->create(['tenant_id' => $this->actors['organizer']->tenant_id, 'name' => 'Responsabile griglia']);
        $event = $this->edition($this->actors['organizer']->tenant, 'Sagra di primavera', today()->subDays(2), today()->addDays(3));

        return ['manager' => $griglia] + $this->areaSet($event, 'Griglia', $griglia);
    }

    private function addShift(Person $person, array $records): int
    {
        return $this->send($person, 'post', 'me/areas/{area}/shifts', $records, [
            'date' => $records['day'], 'start_time' => '10:00', 'end_time' => '12:00', 'needed_people' => 2,
        ])->getStatusCode();
    }

    /**
     * Step 9.4 doesn't change it: both editions are open.
     */
    public function test_with_two_editions_open_the_one_that_comes_first_is_current()
    {
        $this->runningEdition();

        $this->actingAs($this->actors['organizer'])->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('eventContext.current.name', 'Sagra di primavera')
                ->where('eventContext.options', fn ($options) => collect($options)->pluck('name')->all() === ['Sagra passata', 'Sagra di primavera', 'Sagra corrente']));
    }

    /**
     * Step 9.4 doesn't change it: a role in an open edition runs its area,
     * and only that.
     */
    public function test_with_two_editions_open_a_manager_runs_their_own_and_not_the_other()
    {
        $griglia = $this->runningEdition();

        $this->assertSame(302, $this->addShift($griglia['manager'], $griglia));
        $this->assertSame(404, $this->addShift($griglia['manager'], $this->sets['cucina']));
        $this->actingAs($griglia['manager'])->get('/cassa')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('event.name', 'Sagra di primavera'));
    }

    /**
     * Step 9.4 doesn't change it: roles in two open editions both run,
     * whichever edition is selected.
     */
    public function test_with_two_editions_open_roles_in_both_run_both()
    {
        $griglia = $this->runningEdition();
        $manager = $this->actors['cucina'];
        PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $griglia['area']->id]);

        foreach ([$griglia['event'], $this->sets['cucina']['event']] as $selected) {
            $this->actingAs($manager)->post('/current-event', ['event_id' => $selected->id])->assertRedirect();

            $this->assertSame(302, $this->addShift($manager, $griglia), "Griglia, with {$selected->name} selected");
            $this->assertSame(302, $this->addShift($manager, $this->sets['cucina']), "Cucina, with {$selected->name} selected");
        }
    }

    // The roster of an area manager.

    public function test_the_roster_holds_who_signed_up_in_the_managers_areas_and_their_co_managers_but_no_organizer()
    {
        $coManager = Person::factory()->withPassword()->create(['tenant_id' => $this->actors['cucina']->tenant_id, 'name' => 'Altra responsabile cucina']);
        PersonRole::factory()->create(['person_id' => $coManager->id, 'area_id' => $this->sets['cucina']['area']->id]);
        // The organizer is never in a manager's roster, even when signed up.
        ShiftSignup::factory()->create(['shift_id' => $this->sets['cucina']['shift']->id, 'person_id' => $this->actors['organizer']->id, 'status' => SignupStatus::Available]);

        $this->actingAs($this->actors['cucina'])->get('/manage/people')
            ->assertInertia(fn (Assert $page) => $page
                ->where('people', fn ($people) => collect($people)->pluck('name')->all() === [
                    'Altra responsabile cucina', 'Candidato Cucina', 'Responsabile cucina', 'Volontario',
                ])
                ->where('people.3', fn ($row) => $row['role'] === 'volunteer' && collect($row['areas'])->all() === ['Cucina'] && $row['shiftsCount'] === 1)
                ->where('people.2.role', 'manager'));
    }

    /**
     * Not decided: someone the manager turned down stays in the roster,
     * with no area. Frozen as it is today.
     */
    public function test_a_declined_candidate_stays_in_the_roster_without_an_area()
    {
        $this->sets['cucina']['pending']->update(['status' => SignupStatus::Declined]);

        $this->actingAs($this->actors['cucina'])->get('/manage/people')
            ->assertInertia(fn (Assert $page) => $page->where('people.0', fn ($row) => $row['name'] === 'Candidato Cucina' && collect($row['areas'])->isEmpty()));
    }

    // The table of step 9.4 (past role): one test per route, on the effect.

    /**
     * Gestione turni of an edition that closed: its shifts and who signed
     * up, without the people of the association, the invite link and the
     * contacts. Was test_bug_adr005_past_role_gets_people_and_invite_link_in_manage_shifts.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_reads_manage_shifts_without_people_invite_link_and_contacts()
    {
        $this->sets['past']['volunteer']->update(['phone' => '+39 333 000 0000']);

        $this->actingAs($this->actors['ex'])->get('/manage/shifts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('people')
                ->missing('inviteUrl')
                ->where('eventContext.current.readOnly', true)
                ->where('areas', fn ($areas) => collect($areas)->pluck('name')->all() === ['Cucina passata'])
                ->where('shifts.0.id', $this->sets['past']['shift']->id)
                ->where('shifts.0.signups', fn ($signups) => collect($signups)->pluck('personId')->contains($this->sets['past']['volunteer']->id)
                    && collect($signups)->every(fn ($signup) => $signup['personPhone'] === null && $signup['personEmail'] === null)));
    }

    /**
     * Who runs the area still gets all three, with the contacts.
     */
    public function test_the_manager_of_an_open_edition_gets_people_invite_link_and_contacts()
    {
        $this->sets['cucina']['volunteer']->update(['phone' => '+39 333 000 0000']);

        $this->actingAs($this->actors['cucina'])->get('/manage/shifts')
            ->assertInertia(fn (Assert $page) => $page
                ->where('people', fn ($people) => count($people) === Person::where('tenant_id', $this->actors['cucina']->tenant_id)->count())
                ->whereType('inviteUrl', 'string')
                ->where('eventContext.current.readOnly', false)
                ->where('shifts.0.signups', fn ($signups) => collect($signups)->contains('personPhone', '+39 333 000 0000')));
    }

    /**
     * Was test_bug_adr005_past_role_adds_people.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_adds_no_people()
    {
        $this->send($this->actors['ex'], 'post', 'me/people', [], ['name' => 'Volontario nuovo'])->assertForbidden();

        $this->assertFalse(Person::where('name', 'Volontario nuovo')->exists());
    }

    /**
     * Was test_bug_adr005_past_role_confirms_signups_of_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_confirms_no_signups_of_its_past_edition()
    {
        $this->send($this->actors['ex'], 'put', 'me/signups/{pending}', $this->sets['past'], ['status' => 'assigned'])->assertForbidden();

        $this->assertSame(SignupStatus::Available, $this->sets['past']['pending']->fresh()->status);
    }

    /**
     * Was test_bug_adr005_past_role_removes_signups_of_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_removes_no_signups_of_its_past_edition()
    {
        $this->send($this->actors['ex'], 'delete', 'me/signups/{pending}', $this->sets['past'])->assertForbidden();

        $this->assertNotNull(ShiftSignup::find($this->sets['past']['pending']->id));
    }

    /**
     * Was test_bug_adr005_past_role_creates_shifts_in_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_creates_no_shifts_in_its_past_edition()
    {
        $area = $this->sets['past']['area'];
        $this->send($this->actors['ex'], 'post', 'me/areas/{area}/shifts', $this->sets['past'], [
            'date' => $this->sets['past']['day'], 'start_time' => '10:00', 'end_time' => '12:00', 'needed_people' => 2,
        ])->assertForbidden();

        $this->assertSame(1, Shift::where('area_id', $area->id)->count());
    }

    /**
     * Was test_bug_adr005_past_role_edits_shifts_of_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_edits_no_shifts_of_its_past_edition()
    {
        $this->send($this->actors['ex'], 'put', 'me/shifts/{shift}', $this->sets['past'], [
            'date' => $this->sets['past']['day'], 'start_time' => '10:00', 'end_time' => '12:00', 'needed_people' => 7,
        ])->assertForbidden();

        $this->assertSame(4, $this->sets['past']['shift']->fresh()->needed_people);
    }

    /**
     * Was test_bug_adr005_past_role_deletes_shifts_of_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_deletes_no_shifts_of_its_past_edition()
    {
        $this->send($this->actors['ex'], 'delete', 'me/shifts/{shift}', $this->sets['past'])->assertForbidden();

        $this->assertNotNull(Shift::find($this->sets['past']['shift']->id));
    }

    /**
     * Was test_bug_adr005_past_role_assigns_people_in_its_past_edition.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_a_past_role_assigns_no_one_in_its_past_edition()
    {
        $this->send($this->actors['ex'], 'post', 'me/shifts/{shift}/assign', $this->sets['past'], ['name' => 'Volontario al volo'])->assertForbidden();

        $this->assertFalse(Person::where('name', 'Volontario al volo')->exists());
    }

    /**
     * The Policies look at the record's edition, not the selected one
     * (D27): roles in the current edition and in the closed one, either
     * selected, run the first and only read the second.
     *
     * @see docs/review/03-roadmap.md step 9.4
     */
    public function test_the_edition_of_the_record_decides_not_the_selected_one()
    {
        $manager = $this->actors['cucina'];
        PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $this->sets['past']['area']->id]);

        foreach ([$this->sets['past']['event'], $this->sets['cucina']['event']] as $selected) {
            $this->actingAs($manager)->post('/current-event', ['event_id' => $selected->id])->assertRedirect();

            $this->assertSame(302, $this->addShift($manager, $this->sets['cucina']), "Cucina, with {$selected->name} selected");
            $this->assertSame(403, $this->addShift($manager, $this->sets['past']), "Cucina passata, with {$selected->name} selected");
            $this->actingAs($manager)->get('/manage/shifts')
                ->assertInertia(fn (Assert $page) => $page->where('eventContext.current.readOnly', $selected->is($this->sets['past']['event'])));
        }
    }
}
