<?php

namespace Tests\Feature\Auth;

use App\Models\Area;
use App\Models\Event;
use App\Models\Person;
use App\Models\PersonRole;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered()
    {
        $response = $this->get('/login');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen()
    {
        $user = Person::factory()->organizer()->create();

        $response = $this->post('/login', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password()
    {
        $user = Person::factory()->organizer()->create();

        $this->post('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout()
    {
        $user = Person::factory()->organizer()->create();

        $response = $this->actingAs($user)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    // Covered before step 6 changes the account email checks (P1 of the
    // audit, docs/review/03-roadmap.md step 6).

    public function test_login_is_throttled_after_five_failures()
    {
        // The message counts down the lockout in seconds.
        $this->freezeTime();
        $user = Person::factory()->organizer()->create();

        foreach (range(1, 5) as $attempt) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
                ->assertSessionHasErrors('email');
        }

        // The sixth try is refused even with the right password, and says
        // when to try again.
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => trans('auth.throttle', ['seconds' => 60, 'minutes' => 1])]);

        $this->assertGuest();
    }

    public function test_a_soft_deleted_account_cannot_log_in()
    {
        $user = Person::factory()->organizer()->create();
        $user->delete();

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors(['email' => trans('auth.failed')]);

        $this->assertGuest();
    }

    public function test_a_manager_lands_on_the_overview()
    {
        $tenant = Tenant::factory()->create();
        $area = Area::factory()->for(Event::factory()->for($tenant))->create(['tenant_id' => $tenant->id]);
        $manager = Person::factory()->withPassword()->create(['tenant_id' => $tenant->id]);
        PersonRole::factory()->create(['person_id' => $manager->id, 'area_id' => $area->id]);

        $this->post('/login', ['email' => $manager->email, 'password' => 'password'])
            ->assertRedirect(route('manage.overview', absolute: false));

        $this->assertAuthenticatedAs($manager);
    }
}
