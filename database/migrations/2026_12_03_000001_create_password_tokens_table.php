<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Set-password links (account invites and password resets) bound to a
 * person, not to an email. Emails are unique only per tenant, so Laravel's
 * email-keyed `password_reset_tokens` let a token minted for a person in one
 * tenant set the password of a same-email person in another.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        // Email-keyed tokens are no longer honoured.
        DB::table('password_reset_tokens')->delete();

        // Login is by email across tenants, so an email may belong to at most
        // one account (a person with a password). Passwordless volunteers can
        // still share an email across tenants.
        DB::statement(
            'CREATE UNIQUE INDEX people_account_email_unique ON people (email) '
            .'WHERE password IS NOT NULL AND deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX people_account_email_unique');

        Schema::dropIfExists('password_tokens');
    }
};
