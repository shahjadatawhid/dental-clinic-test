<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Money given back to a patient (M07-13), out of money they paid that is not on any
        // bill (an advance or overpayment), linked to the receipt it came in on. Approving
        // it writes a draft payment voucher (category "refund"); the money leaves when that
        // voucher is paid. Never deleted: rejected or cancelled with a reason.
        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->restrictOnDelete(); // the bill it relates to, if any
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);                    // how it is given back (App\Enums\PaymentMethod)
            $table->string('reason', 500);
            $table->string('status', 20)->default('requested'); // App\Enums\RefundStatus
            $table->date('requested_on');
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note')->nullable();      // reason when rejected
            $table->foreignId('payment_voucher_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->userstamps();                             // created_by = who asked for it
            $table->timestamps();

            $table->index(['patient_id', 'status']);
            $table->index(['receipt_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
