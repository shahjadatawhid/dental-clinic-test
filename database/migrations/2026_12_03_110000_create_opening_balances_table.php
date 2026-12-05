<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // M07-15: dues a patient already owed in the old records (spreadsheets, ledger),
        // entered from verified figures — separate from bills made in this system.
        Schema::table('invoices', function (Blueprint $table) {
            // treatment = a bill made here; opening_balance = carried over (OB-YYYY-NNNNNN)
            $table->string('kind', 20)->default('treatment')->after('invoice_no');
            $table->index('kind');
        });

        // Each one is paid through its own bill of kind opening_balance, so taking money,
        // using an advance and the dues list treat it like any other bill.
        Schema::create('opening_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->unique()->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('as_of');                         // the date it was owed in the old records
            $table->string('source_ref', 100)->nullable(); // e.g. "Ledger 2025 p. 41", old voucher no.
            $table->string('notes', 500)->nullable();
            $table->userstamps();                          // created_by = who entered it
            $table->timestamps();

            $table->index(['patient_id', 'as_of']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balances');
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn('kind');
        });
    }
};
