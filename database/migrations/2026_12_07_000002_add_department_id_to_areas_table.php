<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each area may belong to a department (ADR-007, D28). Nullable: nothing
 * fills it yet; the backfill and the area form do from step 5.2.
 *
 * - One department appears at most once per edition. NULLs never collide in
 *   a unique index, on PostgreSQL as on SQLite, so the rule only binds areas
 *   that have one.
 * - The key carries tenant_id: the department must be of the area's own
 *   association, even for a bulk update that skips the models.
 * - Deleting a department still in use is refused. NO ACTION, the default,
 *   rather than RESTRICT: it is checked when the statement ends, so deleting
 *   the tenant, which cascades to both tables, goes through whatever order
 *   the database deletes them in.
 *
 * @see docs/review/03-roadmap.md step 5.1
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('areas', function (Blueprint $table) {
            $table->unsignedBigInteger('department_id')->nullable()->after('event_id');

            $table->unique(['event_id', 'department_id']);
            $table->foreign(['department_id', 'tenant_id'])->references(['id', 'tenant_id'])->on('departments');
        });
    }

    public function down(): void
    {
        Schema::table('areas', function (Blueprint $table) {
            $table->dropForeign(['department_id', 'tenant_id']);
            $table->dropUnique(['event_id', 'department_id']);
            $table->dropColumn('department_id');
        });
    }
};
