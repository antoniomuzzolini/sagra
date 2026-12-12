<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last order number given in each event (ADR-008, D29, step 4.2). A
 * sale locks its event's row, so two tills selling at once take turns and
 * never draw the same number. The row is made by the first sale after the
 * migration, which also counts the orders already there: nothing to
 * backfill (D41), and a version from before this step keeps selling.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_order_counters', function (Blueprint $table) {
            $table->foreignId('event_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('last_number')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_order_counters');
    }
};
