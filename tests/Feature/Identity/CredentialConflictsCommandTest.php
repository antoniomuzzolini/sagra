<?php

namespace Tests\Feature\Identity;

use App\Models\Person;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * people:credential-conflicts (D25, D41): what stands in the way of the
 * index on lower(email), run in production before deploying step 6. It
 * writes nothing.
 *
 * @see docs/review/03-roadmap.md step 6
 */
class CredentialConflictsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $borgo;

    private Tenant $valle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->borgo = Tenant::factory()->create(['name' => 'Pro Loco Borgo']);
        $this->valle = Tenant::factory()->create(['name' => 'Pro Loco Valle']);
    }

    public function test_accounts_sharing_an_email_in_other_capitals_are_listed()
    {
        // As before step 6, when the index compared the exact email.
        $this->exactEmailIndex();
        $anna = $this->person($this->borgo, 'Anna Rossi', 'anna@example.com', account: true);
        $namesake = $this->person($this->valle, 'Anna R.', 'Anna@Example.com', account: true);
        // The same email without a password, or deleted, holds no account.
        $this->person($this->valle, 'Anna volontaria', 'anna@example.com');
        $this->person($this->valle, 'Anna cancellata', 'ANNA@example.com', account: true, deleted: true);

        $this->artisan('people:credential-conflicts')
            ->expectsTable(['Email', 'Association', 'Person'], [
                ['anna@example.com', 'Pro Loco Borgo', "Anna Rossi (#{$anna->id})"],
                ['Anna@Example.com', 'Pro Loco Valle', "Anna R. (#{$namesake->id})"],
            ])
            ->expectsOutput('1 emails hold more than one account in different capitals: leave one account each (another email, or no password, for the others), then run this again.')
            ->assertFailed();
    }

    public function test_case_collisions_within_an_association_are_listed()
    {
        $first = $this->person($this->borgo, 'Luigi Bianchi', 'luigi@example.com');
        $second = $this->person($this->borgo, 'Luigi B.', 'Luigi@example.com');
        // Another association, or a deleted row, collides with nothing.
        $this->person($this->valle, 'Luigi Verdi', 'LUIGI@example.com');
        $this->person($this->borgo, 'Luigi cancellato', 'luigi@EXAMPLE.com', deleted: true);

        $this->artisan('people:credential-conflicts')
            ->expectsTable(['Association', 'Email', 'Person'], [
                ['Pro Loco Borgo', 'luigi@example.com', "Luigi Bianchi (#{$first->id})"],
                ['Pro Loco Borgo', 'Luigi@example.com', "Luigi B. (#{$second->id})"],
            ])
            ->expectsOutput('1 emails appear twice in one association in different capitals: keep one person each, then run this again.')
            ->assertFailed();
    }

    public function test_emails_not_normalised_are_listed()
    {
        $capitals = $this->person($this->borgo, 'Maria Neri', 'Maria@example.com');
        $deleted = $this->person($this->valle, 'Maria cancellata', ' maria@example.com', deleted: true);
        $this->person($this->valle, 'Maria Gialli', 'maria.gialli@example.com');

        $this->artisan('people:credential-conflicts')
            ->expectsTable(['Association', 'Email', 'Person'], [
                ['Pro Loco Borgo', 'Maria@example.com', "Maria Neri (#{$capitals->id})"],
                ['Pro Loco Valle', ' maria@example.com', "Maria cancellata (#{$deleted->id}, deleted)"],
            ])
            ->expectsOutput('2 emails are stored with capitals or spaces: normalise them (step 6 of docs/review/03-roadmap.md) before the deploy.')
            ->assertFailed();
    }

    public function test_no_conflicts_exits_zero()
    {
        $this->person($this->borgo, 'Anna Rossi', 'anna@example.com', account: true);
        $this->person($this->valle, 'Anna volontaria', 'anna@example.com');
        $this->person($this->valle, 'Anna cancellata', 'anna@example.com', account: true, deleted: true);
        $this->person($this->borgo, 'Senza email', null);

        $this->artisan('people:credential-conflicts')
            ->expectsOutput('No credential conflicts.')
            ->doesntExpectOutputToContain('emails')
            ->assertSuccessful();
    }

    /**
     * $email is written around the model, which would store it lower-case.
     */
    private function person(Tenant $tenant, string $name, ?string $email, bool $account = false, bool $deleted = false): Person
    {
        $person = Person::factory()
            ->when($account, fn ($factory) => $factory->withPassword())
            ->create(['tenant_id' => $tenant->id, 'name' => $name, 'phone' => null, 'email' => null]);

        // Deleted first: a deleted row holds neither index.
        if ($deleted) {
            $person->delete();
        }

        DB::table('people')->where('id', $person->id)->update(['email' => $email]);

        return $person;
    }

    private function exactEmailIndex(): void
    {
        DB::statement('DROP INDEX people_account_email_unique');
        DB::statement('CREATE UNIQUE INDEX people_account_email_unique ON people (email) WHERE password IS NOT NULL AND deleted_at IS NULL');
    }
}
