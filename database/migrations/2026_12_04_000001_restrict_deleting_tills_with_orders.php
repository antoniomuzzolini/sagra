<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An order keeps the till it was rung up at, so a till with orders can't be
 * deleted (D29). The till link was nullOnDelete (2026_07_24_000012).
 * TillController refuses first, with a message; this is the last guard.
 *
 * @see docs/review/03-roadmap.md step 1.1
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['till_id']);
            $table->foreign('till_id')->references('id')->on('tills')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['till_id']);
            $table->foreign('till_id')->references('id')->on('tills')->nullOnDelete();
        });
    }
};
