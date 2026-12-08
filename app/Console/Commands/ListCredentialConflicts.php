<?php

namespace App\Console\Commands;

use App\Models\Person;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * What stands in the way of an email holding one account whatever its
 * capitals (D25, step 6), across every association. It writes nothing: it
 * is the check D41 asks for, run in production before the migration that
 * puts people_account_email_unique on lower(email). Three lists:
 *
 * - active accounts sharing lower(email): the migration stops on them;
 * - active people of one association sharing lower(email): normalising
 *   their emails would collide on people_tenant_id_email_unique;
 * - emails stored with capitals or spaces (query 2 of step S.1): every
 *   write normalises them, so any row here predates that, or was written
 *   around the model, and its person can't sign in as they type the email.
 *
 * Exits 1 when any list has rows, 0 when all are empty.
 *
 * @see docs/review/03-roadmap.md step 6
 */
class ListCredentialConflicts extends Command
{
    protected $signature = 'people:credential-conflicts';

    protected $description = 'List what stops an email from holding one account whatever its capitals';

    public function handle(): int
    {
        $shared = Person::query()
            ->whereNotNull('password')
            ->whereExists(fn (QueryBuilder $other) => $this->sameEmail($other)->whereNotNull('other.password'))
            ->with('tenant')
            ->orderByRaw('lower(email)')
            ->orderBy('id')
            ->get();

        $collisions = Person::query()
            ->whereExists(fn (QueryBuilder $other) => $this->sameEmail($other)->whereColumn('other.tenant_id', 'people.tenant_id'))
            ->with('tenant')
            ->orderBy('tenant_id')
            ->orderByRaw('lower(email)')
            ->orderBy('id')
            ->get();

        $unnormalised = Person::withTrashed()
            ->whereRaw('email <> lower(trim(email))')
            ->with('tenant')
            ->orderBy('tenant_id')
            ->orderBy('id')
            ->get();

        if ($shared->isNotEmpty()) {
            $this->table(['Email', 'Association', 'Person'], $shared->map(fn (Person $person) => [
                $person->email, $person->tenant->name, $this->person($person),
            ]));
            $this->line("{$this->emails($shared, fn (Person $person) => mb_strtolower($person->email))} emails hold more than one account in different capitals: leave one account each (another email, or no password, for the others), then run this again.");
        }

        if ($collisions->isNotEmpty()) {
            $this->table(['Association', 'Email', 'Person'], $collisions->map(fn (Person $person) => [
                $person->tenant->name, $person->email, $this->person($person),
            ]));
            $this->line("{$this->emails($collisions, fn (Person $person) => $person->tenant_id.'|'.mb_strtolower($person->email))} emails appear twice in one association in different capitals: keep one person each, then run this again.");
        }

        if ($unnormalised->isNotEmpty()) {
            $this->table(['Association', 'Email', 'Person'], $unnormalised->map(fn (Person $person) => [
                $person->tenant->name, $person->email, $this->person($person),
            ]));
            $this->line("{$unnormalised->count()} emails are stored with capitals or spaces: normalise them (step 6 of docs/review/03-roadmap.md) before the deploy.");
        }

        if ($shared->isEmpty() && $collisions->isEmpty() && $unnormalised->isEmpty()) {
            $this->info('No credential conflicts.');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }

    /**
     * Another active person with the same email as the outer row, whatever
     * the capitals.
     */
    private function sameEmail(QueryBuilder $other): QueryBuilder
    {
        return $other->from('people as other')
            ->whereRaw('lower(other.email) = lower(people.email)')
            ->whereColumn('other.id', '<>', 'people.id')
            ->whereNull('other.deleted_at');
    }

    /**
     * How many emails the rows share, each one keyed by $key.
     *
     * @param  Collection<int, Person>  $people
     * @param  callable(Person): string  $key
     */
    private function emails(Collection $people, callable $key): int
    {
        return $people->groupBy($key)->count();
    }

    private function person(Person $person): string
    {
        return $person->trashed()
            ? "{$person->name} (#{$person->id}, deleted)"
            : "{$person->name} (#{$person->id})";
    }
}
