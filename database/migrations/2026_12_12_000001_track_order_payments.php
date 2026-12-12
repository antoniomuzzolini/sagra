<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payments as facts (ADR-008, D29, step 4.4): who took the money and when,
 * and every later change of an order's payment with its author. Plus the
 * number of the receipt printed outside Fieste, for an association that
 * certifies with a register of its own (D32: Fieste issues no fiscal
 * document). Additive: older orders keep no payment time, nothing to fill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Wall-clock time like created_at (D36).
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('people')->nullOnDelete();
            $table->string('receipt_number', 50)->nullable();
        });

        Schema::create('order_payment_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            // The payment as it is after the change.
            $table->boolean('paid');
            $table->string('payment_method');
            // Who changed it; a paired device (block 11) comes with its own column.
            $table->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payment_changes');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paid_by');
            $table->dropColumn(['paid_at', 'receipt_number']);
        });
    }
};
