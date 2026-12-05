<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An event with orders or supplies can't be deleted (D33): they are its
 * takings and its expenses. Both links cascaded (2026_07_24_000008 and
 * 2026_07_24_000005), so deleting the event wiped them, and the attachment
 * rows went without the hook that removes their files. The module providers
 * refuse first, with a message; this is the last guard.
 *
 * @see docs/review/03-roadmap.md step 1.3
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->foreign('event_id')->references('id')->on('events')->restrictOnDelete();
        });

        Schema::table('supplies', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->foreign('event_id')->references('id')->on('events')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('supplies', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['event_id']);
            $table->foreign('event_id')->references('id')->on('events')->cascadeOnDelete();
        });
    }
};
