<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The list "da avvisare" (ADR-009 B, step 12): people a notification that
 * asks them to act could not reach, to be told by hand by whoever runs the
 * area. Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manual_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('area_id')->constrained()->cascadeOnDelete();
            $table->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            // The signup it is about: a reminder or a confirmation goes with
            // it. A cancelled shift took its signups along, so it has none.
            $table->foreignId('shift_signup_id')->nullable()->constrained()->cascadeOnDelete();
            // reminder, confirmed or cancelled.
            $table->string('kind', 20);
            // What the mail would have said, as it was then.
            $table->text('message');
            // The start of the shift, on the event's clock (D36): after it
            // there is nothing left to tell.
            $table->timestampTz('until');
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            // One per signup and kind: telling it again reopens it.
            $table->unique(['shift_signup_id', 'kind']);
            $table->index(['area_id', 'done_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_notices');
    }
};
