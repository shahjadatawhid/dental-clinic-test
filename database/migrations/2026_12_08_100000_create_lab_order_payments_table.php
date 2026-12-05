<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which lab orders a payment voucher pays, and how much of each (M11-04). Labs
        // usually bill several pieces of work at once, so one voucher can cover many
        // orders. An order counts as paid by the vouchers that are paid; void ones don't.
        Schema::create('lab_order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_voucher_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['lab_order_id', 'payment_voucher_id']);
            $table->index('payment_voucher_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_order_payments');
    }
};
