<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M07 phase 1: invoices (bills), their lines, money receipts (Receipt Voucher, RV),
 * how each receipt was paid (split methods) and which invoices it paid.
 *
 * Money is decimal(12,2) BDT. Nothing is deleted or edited in place after issue: mistakes
 * are voided with a reason and the number stays used. Cached totals on invoices are
 * recalculated by BalanceService inside the same transaction as any money change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_no', 30)->nullable()->unique(); // given when issued (drafts have none)
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('invoice_date');
            $table->string('status', 20)->default('draft'); // App\Enums\InvoiceStatus

            // Cached totals (BalanceService)
            $table->decimal('subtotal', 12, 2)->default(0);       // Σ qty × unit price
            $table->decimal('discount_total', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);          // subtotal − discounts
            $table->decimal('paid_total', 12, 2)->default(0);     // Σ allocations from issued receipts
            $table->decimal('balance', 12, 2)->default(0);        // total − paid

            $table->string('notes', 500)->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['patient_id', 'invoice_date']);
            $table->index(['status', 'invoice_date']);
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->foreignId('procedure_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('treatment_id')->nullable()->constrained()->restrictOnDelete(); // billed once (checked in the action)
            $table->foreignId('doctor_id')->nullable()->constrained()->restrictOnDelete();     // who earns it (M10 settlements)
            $table->string('description');
            $table->string('tooth_number', 2)->nullable();
            $table->unsignedSmallInteger('qty')->default(1);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->string('discount_reason')->nullable();
            $table->foreignId('discount_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('line_total', 12, 2);             // qty × unit price − discount
            $table->string('status', 10)->default('active');   // active | void
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->userstamps();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
            $table->index('treatment_id');
        });

        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->string('voucher_no', 30)->unique();            // RV-2026-000001 (NumberSequenceService)
            $table->string('legacy_voucher_no', 30)->nullable()->index(); // old "V. NO" from the sheets
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->date('receipt_date');
            $table->decimal('amount', 12, 2);
            $table->string('status', 10)->default('issued');       // App\Enums\ReceiptStatus
            $table->string('notes', 500)->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('closing_id')->nullable();   // daily closing it belongs to (M09; FK then)
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['patient_id', 'receipt_date']);
            $table->index(['receipt_date', 'status']);
        });

        // One receipt can be paid partly in cash and partly by bKash etc.
        Schema::create('receipt_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained()->restrictOnDelete();
            $table->string('method', 10);                       // App\Enums\PaymentMethod
            $table->decimal('amount', 12, 2);
            $table->string('reference', 100)->nullable();       // bKash/Nagad TrxID, card slip, bank ref
            $table->timestamps();

            $table->index(['method', 'receipt_id']);
        });

        // Which invoices a receipt paid. Σ per receipt ≤ its amount (rest = patient credit);
        // Σ per invoice ≤ its total.
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->userstamps();
            $table->timestamps();

            $table->unique(['receipt_id', 'invoice_id']);
            $table->index('invoice_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('receipt_methods');
        Schema::dropIfExists('receipts');
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
    }
};
