<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The history ledger (M14-07): a clinic's income and expenses from before it started using
 * the app, imported from its spreadsheets. Kept apart from receipts and payment vouchers so
 * it never touches the cash drawer, daily closings, dues or doctor settlements; reports show
 * it separately as "before go-live". Undoing an import voids its rows; nothing is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 10);                       // income | expense
            $table->date('occurred_on');
            $table->decimal('amount', 12, 2);
            $table->foreignId('doctor_id')->nullable()->constrained('doctors');
            $table->foreignId('patient_id')->nullable()->constrained('patients');
            $table->string('patient_name')->nullable();             // as written, when no patient matched
            $table->foreignId('expense_category_id')->nullable()->constrained('expense_categories');
            $table->string('account')->nullable();                  // source / account as written in the file
            $table->string('payee')->nullable();
            $table->string('method', 50)->nullable();
            $table->string('voucher_no', 50)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('fingerprint', 64)->index();             // recognises a row imported before
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->string('void_reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['direction', 'occurred_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_transactions');
    }
};
