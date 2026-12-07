<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The association's stable department (ADR-007, D28): the Cucina across
 * the editions, while each edition keeps its own area. No unique name: two
 * areas of one edition with the same name become two departments (5.2).
 *
 * @see docs/review/03-roadmap.md step 5.1
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('family')->nullable();
            $table->timestamps();

            $table->index('tenant_id');
            // The target of areas' composite key: an area only ever points
            // at a department of its own association.
            $table->unique(['id', 'tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('departments');
    }
};
