<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dues the clinic gives up on (M07-14): part or all of a bill's balance, with a
        // reason, approved by someone with refunds.approve. Once approved it is taken off
        // the bill's balance; nothing is deleted.
        Schema::create('write_offs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('reason', 500);
            $table->string('status', 20)->default('requested'); // requested | approved | rejected
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['invoice_id', 'status']);
            $table->index(['patient_id', 'status']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('written_off_total', 12, 2)->default(0)->after('paid_total');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('written_off_total');
        });
        Schema::dropIfExists('write_offs');
    }
};
