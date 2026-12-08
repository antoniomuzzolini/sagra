<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An email holds at most one active account whatever its capitals (D25,
 * ADR-004 D): people_account_email_unique moves from the exact email of
 * step S.2b to lower(email). Every write stores emails lower-case, so this
 * only binds rows written before that, or around the model. Both
 * PostgreSQL and SQLite take a partial index on an expression.
 *
 * Accounts already sharing an email in different capitals stop it before
 * anything changes: people:credential-conflicts lists them (D41), and it
 * must exit 0 in production before this deploy. The message holds no email,
 * as it ends up in the deploy log.
 *
 * @see docs/review/03-roadmap.md step 6
 */
return new class extends Migration
{
    public function up(): void
    {
        $shared = DB::table('people')
            ->whereNotNull('email')
            ->whereNotNull('password')
            ->whereNull('deleted_at')
            ->selectRaw('lower(email)')
            ->groupByRaw('lower(email)')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();

        if ($shared > 0) {
            throw new RuntimeException("{$shared} emails hold more than one account in different capitals: run php artisan people:credential-conflicts and settle them first.");
        }

        DB::statement('DROP INDEX people_account_email_unique');
        DB::statement(
            'CREATE UNIQUE INDEX people_account_email_unique ON people (lower(email)) '
            .'WHERE password IS NOT NULL AND deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX people_account_email_unique');
        DB::statement(
            'CREATE UNIQUE INDEX people_account_email_unique ON people (email) '
            .'WHERE password IS NOT NULL AND deleted_at IS NULL'
        );
    }
};
