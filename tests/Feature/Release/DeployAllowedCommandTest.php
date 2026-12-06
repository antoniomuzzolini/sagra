<?php

namespace Tests\Feature\Release;

use App\Enums\PhaseType;
use App\Models\Event;
use App\Models\Phase;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * deploy:allowed, the computed freeze (ADR-011, D37): it fails while any
 * association has a service phase touching yesterday to tomorrow, so that
 * scripts/deploy.sh never deploys during an event, nor the day before or
 * after. Today is Thursday 10 June 2027 here.
 *
 * @see docs/review/03-roadmap.md step 2.3
 */
class DeployAllowedCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-06-10 12:00'));
    }

    public function test_with_no_phase_at_all_deploying_is_allowed()
    {
        $this->artisan('deploy:allowed')
            ->expectsOutputToContain('No service phase from 2027-06-09 to 2027-06-11: deploying is allowed.')
            ->assertSuccessful();
    }

    public function test_a_service_phase_today_freezes_deploys_and_is_named()
    {
        $this->servicePhase('2027-06-10', '2027-06-13', 'Pro Loco Borgo', 'Sagra del Borgo');

        $this->artisan('deploy:allowed')
            ->expectsOutputToContain('Deploys are frozen: a service phase touches 2027-06-09 to 2027-06-11.')
            ->expectsTable(['Association', 'Event', 'From', 'To'], [
                ['Pro Loco Borgo', 'Sagra del Borgo', '2027-06-10', '2027-06-13'],
            ])
            ->assertFailed();
    }

    public function test_a_service_phase_starting_tomorrow_freezes_deploys()
    {
        $this->servicePhase('2027-06-11', '2027-06-13');

        $this->artisan('deploy:allowed')->assertFailed();
    }

    public function test_a_service_phase_that_ended_yesterday_freezes_deploys()
    {
        $this->servicePhase('2027-06-06', '2027-06-09');

        $this->artisan('deploy:allowed')->assertFailed();
    }

    public function test_a_service_phase_starting_the_day_after_tomorrow_leaves_deploys_open()
    {
        $this->servicePhase('2027-06-12', '2027-06-13');

        $this->artisan('deploy:allowed')->assertSuccessful();
    }

    public function test_a_service_phase_that_ended_two_days_ago_leaves_deploys_open()
    {
        $this->servicePhase('2027-06-05', '2027-06-08');

        $this->artisan('deploy:allowed')->assertSuccessful();
    }

    /**
     * Setting up and clearing away happen with nobody served yet, or anymore:
     * only the service phase (fruizione) freezes.
     */
    public function test_preparation_and_teardown_today_leave_deploys_open()
    {
        $event = Event::factory()->create();
        Phase::factory()->for($event)->create(['type' => PhaseType::Preparation, 'starts_on' => '2027-06-08', 'ends_on' => '2027-06-10']);
        Phase::factory()->for($event)->create(['type' => PhaseType::Teardown, 'starts_on' => '2027-06-11', 'ends_on' => '2027-06-12']);

        $this->artisan('deploy:allowed')->assertSuccessful();
    }

    /**
     * One installation serves every association: any of them in service
     * freezes the deploy for all, and the others' quiet phases don't hide it.
     */
    public function test_any_association_in_service_freezes_deploys_for_everyone()
    {
        $this->servicePhase('2027-07-01', '2027-07-04', 'Pro Loco Borgo', 'Sagra del Borgo');
        $this->servicePhase('2027-06-10', '2027-06-10', 'Gruppo Alpini', 'Festa alpina');

        $this->artisan('deploy:allowed')
            ->expectsTable(['Association', 'Event', 'From', 'To'], [
                ['Gruppo Alpini', 'Festa alpina', '2027-06-10', '2027-06-10'],
            ])
            ->assertFailed();
    }

    /**
     * The day turns at midnight in the app's timezone, where the events are:
     * at 00:30 of 10 June in Rome it is still 9 June in UTC, but tomorrow is
     * already the 11th.
     */
    public function test_the_day_turns_at_midnight_in_the_apps_timezone()
    {
        $this->assertSame('Europe/Rome', config('app.timezone'));
        $this->servicePhase('2027-06-11', '2027-06-13');

        $this->travelTo(Carbon::parse('2027-06-09 23:30'));
        $this->artisan('deploy:allowed')->assertSuccessful();

        $this->travelTo(Carbon::parse('2027-06-10 00:30'));
        $this->artisan('deploy:allowed')->assertFailed();
    }

    /**
     * The first deploy runs the check before any migration: an empty
     * database has no service phase.
     */
    public function test_a_database_with_no_schema_yet_allows_the_first_deploy()
    {
        Schema::drop('phases');

        $this->artisan('deploy:allowed')
            ->expectsOutputToContain('No schema yet: deploying is allowed.')
            ->assertSuccessful();
    }

    private function servicePhase(string $from, string $to, string $tenant = 'Pro Loco', string $event = 'Sagra'): Phase
    {
        return Phase::factory()
            ->for(Event::factory()->for(Tenant::factory()->create(['name' => $tenant]))->create(['name' => $event]))
            ->create(['type' => PhaseType::Service, 'starts_on' => $from, 'ends_on' => $to]);
    }
}
