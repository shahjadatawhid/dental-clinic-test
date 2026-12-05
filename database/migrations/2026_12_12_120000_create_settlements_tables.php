<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doctor settlement statements (M10-04): one per doctor and period, with every line the
 * calculator produced (income, costs, the doctor's share) plus adjustments made by hand.
 * Drafts can be recalculated; approved ones are frozen; nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlements', function (Blueprint $table) {
            $table->id();
            $table->string('settlement_no', 30)->unique();          // ST-2025-00001
            $table->foreignId('doctor_id')->constrained('doctors');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('income', 12, 2)->default(0);
            $table->decimal('deductions_shared', 12, 2)->default(0);
            $table->decimal('deductions_doctor', 12, 2)->default(0);
            $table->decimal('share', 12, 2)->default(0);
            $table->decimal('adjustments', 12, 2)->default(0);
            $table->decimal('payable', 12, 2)->default(0);
            $table->decimal('clinic_part', 12, 2)->default(0);
            $table->json('notes')->nullable();                      // what the calculator wants staff to know
            $table->string('status', 10)->default('draft');         // draft | approved | paid | void
            $table->timestamp('calculated_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->foreignId('payment_voucher_id')->nullable()->constrained('payment_vouchers');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->string('void_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['doctor_id', 'period_start']);
            $table->index(['status', 'period_end']);
        });

        Schema::create('settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_id')->constrained('settlements');
            $table->string('section', 12);                          // income | deduction | share | adjustment
            $table->string('kind', 15);                             // collected, refund, lab, percent, minimum, manual…
            $table->string('bearer', 10)->nullable();               // deductions: shared | doctor
            $table->nullableMorphs('source');                       // the bill line, refund, lab order… it comes from
            $table->date('occurred_on');
            $table->string('description');
            $table->decimal('base', 12, 2)->nullable();
            $table->decimal('rate', 5, 2)->nullable();
            $table->decimal('amount', 12, 2);
            $table->foreignId('settlement_plan_id')->nullable()->constrained('settlement_plans');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['settlement_id', 'section']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_lines');
        Schema::dropIfExists('settlements');
    }
};
