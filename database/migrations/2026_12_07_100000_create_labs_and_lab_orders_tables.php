<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dental labs the clinic sends work to (M11). Each is also a payee, so its bills
        // are paid by payment voucher.
        Schema::create('labs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('contact_person', 100)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('address', 300)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('payee_id')->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(true);
            $table->userstamps();
            $table->timestamps();
        });

        // Work sent to a lab for a patient: from order to fitting, and what it cost.
        // Never deleted: cancelled with a reason; a remake points back to the original.
        Schema::create('lab_orders', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 30)->unique();              // LAB-YYYY-NNNNN
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('treatment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lab_id')->constrained()->restrictOnDelete();
            $table->string('work_type', 30);                       // App\Enums\LabWorkType
            $table->string('tooth_numbers', 100)->nullable();      // "11, 21" (FDI)
            $table->string('shade', 20)->nullable();               // e.g. A2
            $table->string('instructions', 1000)->nullable();
            $table->string('status', 20)->default('created');      // App\Enums\LabOrderStatus
            $table->date('sent_on')->nullable();
            $table->date('due_on')->nullable();
            $table->date('received_on')->nullable();
            $table->date('fitted_on')->nullable();
            $table->decimal('cost', 12, 2)->nullable();            // what the lab charges
            $table->decimal('paid_total', 12, 2)->default(0);      // from paid vouchers (M11-04)
            $table->string('payment_status', 10)->default('unpaid'); // unpaid | partial | paid
            $table->foreignId('remake_of_id')->nullable()->constrained('lab_orders')->restrictOnDelete();
            $table->string('remake_reason')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['status', 'due_on']);
            $table->index(['patient_id', 'status']);
            $table->index(['lab_id', 'payment_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_orders');
        Schema::dropIfExists('labs');
    }
};
