<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phone and email are unique among the active people of an association
 * (D34, ADR-004): a deleted row no longer holds them. The validation of
 * every entry already ignored deleted people (withoutTrashed), so a contact
 * of a deleted person passed it and failed on the index, with a 500. Both
 * PostgreSQL and SQLite take the partial index.
 *
 * The down fails if two rows, one of them deleted, share a contact: that is
 * the case this migration lets in.
 *
 * @see docs/review/03-roadmap.md step 1.4
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'phone']);
            $table->dropUnique(['tenant_id', 'email']);
        });

        DB::statement('CREATE UNIQUE INDEX people_tenant_id_phone_unique ON people (tenant_id, phone) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX people_tenant_id_email_unique ON people (tenant_id, email) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX people_tenant_id_phone_unique');
        DB::statement('DROP INDEX people_tenant_id_email_unique');

        Schema::table('people', function (Blueprint $table) {
            $table->unique(['tenant_id', 'phone']);
            $table->unique(['tenant_id', 'email']);
        });
    }
};
