<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One clinical visit: what the doctor heard, saw and found. Opened when an
        // appointment goes "In treatment" (one visit per appointment) or directly.
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('appointment_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->date('visit_date');
            $table->text('chief_complaint')->nullable();  // in the patient's words
            $table->text('examination')->nullable();
            $table->text('diagnosis')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 10)->default('open');  // App\Enums\VisitStatus
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->userstamps();
            $table->timestamps();

            $table->index(['patient_id', 'visit_date']);
            $table->index(['doctor_id', 'visit_date']);
            $table->index(['status', 'visit_date']);
        });

        // What was actually done in a visit, at what price. Mistakes are voided with a
        // reason (kept), never deleted — invoices and settlements refer to these rows.
        Schema::create('treatments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->foreignId('procedure_id')->constrained()->restrictOnDelete();
            $table->string('tooth_number', 2)->nullable();   // FDI: 11–48 permanent, 51–85 milk teeth
            $table->string('surface', 5)->nullable();        // letters from M O D B L I F, e.g. "MO"
            $table->string('notes', 500)->nullable();
            $table->decimal('catalog_price', 12, 2);         // the catalog price at the time
            $table->decimal('price', 12, 2);                 // what is charged (may differ: audited)
            $table->string('status', 10)->default('done');   // App\Enums\TreatmentStatus
            $table->string('void_reason')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('treatment_plan_item_id')->nullable(); // FK added with treatment plans (M05-11)
            $table->userstamps();
            $table->timestamps();

            $table->index(['patient_id', 'tooth_number']);
            $table->index(['visit_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treatments');
        Schema::dropIfExists('visits');
    }
};
