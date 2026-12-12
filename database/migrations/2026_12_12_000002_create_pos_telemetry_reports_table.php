<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How the till and the kitchen screen reach the server (ADR-008, D31, step
 * 3.2): each row is what one device counted over a stretch of time — its
 * requests, and how many failed on the network, took longer than 10
 * seconds, met an expired session or a server error. The data on which an
 * offline till is decided in October 2027. Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_telemetry_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            // cassa or comande.
            $table->string('page', 10);
            // The till sold from, or the area the kitchen screen showed;
            // the counts stay if it is deleted.
            $table->foreignId('till_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('area_id')->nullable()->constrained()->nullOnDelete();
            // A random id the browser keeps: tells two tablets apart, not who used them.
            $table->string('device', 36);
            $table->unsignedInteger('requests');
            $table->unsignedInteger('network_errors');
            $table->unsignedInteger('slow_requests');
            $table->unsignedInteger('expired_sessions');
            $table->unsignedInteger('server_errors');
            // The stretch counted, by the server's clock. Wall-clock time
            // like created_at (D36).
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['event_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_telemetry_reports');
    }
};
