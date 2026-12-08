<?php

namespace Tests\Feature\Concurrency;

use App\Models\Person;
use App\Models\RegistrationInvite;
use App\Models\Tenant;
use PHPUnit\Framework\Attributes\Group;
use Tests\ConcurrencyTestCase;

/**
 * Two sign-ups on one invite at once (D22, ADR-012): the invite is claimed
 * before anything is made, so the second request waits for the first and
 * then finds it used, with a clean 404. Each child sleeps once its
 * association is in, so without the claim first both would get past the
 * checks and the second would fail on the unique email or slug.
 *
 * @see docs/review/03-roadmap.md step 8.0
 */
#[Group('pgsql')]
class RegistrationInviteRaceTest extends ConcurrencyTestCase
{
    public function test_an_invite_makes_one_association()
    {
        Tenant::factory()->create();
        $token = RegistrationInvite::issue('anna@proloco.it', now()->addDays(14));

        $statuses = $this->inParallel(2, function () use ($token) {
            Tenant::created(fn () => usleep(300_000));

            return $this->post('/register', [
                'invite' => $token,
                'name' => 'Anna',
                'association' => 'Pro Loco Nuova',
                'email' => 'anna@proloco.it',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])->getStatusCode();
        });

        sort($statuses);
        $this->assertSame([302, 404], $statuses);
        $this->assertSame(2, Tenant::query()->count());
        $tenant = Tenant::query()->where('name', 'Pro Loco Nuova')->sole();
        $this->assertSame($tenant->id, Person::query()->where('email', 'anna@proloco.it')->sole()->tenant_id);
        $this->assertSame($tenant->id, RegistrationInvite::query()->sole()->tenant_id);
    }
}
