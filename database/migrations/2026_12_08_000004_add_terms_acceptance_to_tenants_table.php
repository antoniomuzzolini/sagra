<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who accepted the terms and the data processing agreement (art. 28 GDPR)
 * for the association, which version, and when (ADR-010, step 8). Empty
 * columns: nobody has yet, which only matters on Fieste SaaS
 * (LEGAL_SAAS). Nothing to backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('terms_version', 20)->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->foreignId('terms_accepted_by')->nullable()->constrained('people')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terms_accepted_by');
            $table->dropColumn(['terms_version', 'terms_accepted_at']);
        });
    }
};
