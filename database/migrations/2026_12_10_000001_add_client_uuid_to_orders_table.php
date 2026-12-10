<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cart's id, made by the till before it sends a sale (ADR-008, D29,
 * step 4.1): a retried sale finds its order instead of making a second one.
 * Unique within the association, so another association's sales never
 * meet it. Nullable: older orders have none, and a client from before 4.1
 * sends none. Nothing to backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('client_uuid')->nullable();
            $table->unique(['tenant_id', 'client_uuid']);
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'client_uuid']);
            $table->dropColumn('client_uuid');
        });
    }
};
