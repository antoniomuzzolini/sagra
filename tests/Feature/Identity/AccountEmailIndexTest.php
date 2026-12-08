<?php

namespace Tests\Feature\Identity;

use App\Models\Person;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * people_account_email_unique on lower(email) (D25, step 6): an email holds
 * at most one active account whatever its capitals, on both engines. The
 * migration that moves the index off the exact email stops, naming the
 * check command, when accounts already share an email that way.
 *
 * @see docs/review/03-roadmap.md step 6
 */
class AccountEmailIndexTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_08_000003_make_account_emails_unique_whatever_the_case.php';

    public function test_two_accounts_differing_only_by_case_are_refused()
    {
        Person::factory()->organizer()->create(['email' => 'anna@example.com']);
        $other = Person::factory()->organizer()->create();

        $this->expectException(UniqueConstraintViolationException::class);

        // Around the model, which would store it lower-case.
        DB::table('people')->where('id', $other->id)->update(['email' => 'Anna@Example.com']);
    }

    public function test_deleted_accounts_and_passwordless_people_dont_hold_the_email()
    {
        Person::factory()->organizer()->create(['email' => 'anna@example.com'])->delete();
        Person::factory()->create(['phone' => null, 'email' => 'anna@example.com']);
        $account = Person::factory()->organizer()->create();

        DB::table('people')->where('id', $account->id)->update(['email' => 'Anna@Example.com']);

        $this->assertSame('Anna@Example.com', DB::table('people')->where('id', $account->id)->value('email'));
    }

    public function test_the_migration_stops_when_accounts_share_an_email_in_other_capitals()
    {
        $migration = $this->migration();
        // Back to the exact-email index of step S.2b, which lets them in.
        $migration->down();
        Person::factory()->organizer()->create(['email' => 'anna@example.com']);
        $other = Person::factory()->organizer()->create();
        DB::table('people')->where('id', $other->id)->update(['email' => 'Anna@Example.com']);
        // A deleted account holds no email, here as in the index.
        $deleted = Person::factory()->organizer()->create();
        $deleted->delete();
        DB::table('people')->where('id', $deleted->id)->update(['email' => 'ANNA@example.com']);

        try {
            $migration->up();
            $this->fail('The migration ran over two accounts sharing an email.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                '1 emails hold more than one account in different capitals: run php artisan people:credential-conflicts and settle them first.',
                $e->getMessage(),
            );
        }

        // Settled, it runs.
        $other->forceFill(['password' => null])->save();
        $migration->up();

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('people')->where('id', $other->id)->update(['password' => 'hash']);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }
}
