<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Money paid out (M08): one Payment Voucher (PV-YYYY-NNNNNN) per payment. Numbered
        // when created; voided vouchers keep their number (never reused), never deleted.
        Schema::create('payment_vouchers', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_no', 30)->unique();
            $table->string('legacy_voucher_no', 30)->nullable();     // the old paper PV number, if any
            $table->date('voucher_date');
            $table->foreignId('payee_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('payee_name', 150);                       // from the payee, or typed for a one-off
            $table->foreignId('expense_category_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);                            // App\Enums\PaymentMethod
            $table->string('reference', 100)->nullable();            // TrxID, cheque no., bank ref
            $table->string('description', 500);
            $table->string('status', 20)->default('draft');          // App\Enums\PaymentVoucherStatus
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            // What made it, when another module did (refund, settlement, lab order, purchase).
            $table->nullableMorphs('source');
            $table->userstamps();
            $table->timestamps();

            $table->index(['voucher_date', 'status']);
            $table->index(['expense_category_id', 'voucher_date']);
            $table->index(['method', 'voucher_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_vouchers');
    }
};
