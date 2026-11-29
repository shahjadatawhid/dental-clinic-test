<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Prescriptions written in a visit (M06). Never deleted: a wrong one is cancelled
        // with a reason, or replaced by a new one that points back to it. Each line keeps
        // a copy of the medicine as it was (name, strength, form), so later catalog edits
        // never change what the patient was given.
        Schema::create('prescriptions', function (Blueprint $table) {
            $table->id();
            $table->string('prescription_no', 30)->nullable()->unique(); // RX-2026-000001, given when issued
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('visit_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('draft');   // App\Enums\PrescriptionStatus
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('replaces_id')->nullable()->constrained('prescriptions')->restrictOnDelete();
            $table->text('advice')->nullable();                // Bangla or English free text
            $table->date('follow_up_on')->nullable();
            $table->boolean('wants_print')->default(false);    // the patient asked for a printed copy
            $table->timestamp('printed_at')->nullable();       // last print (each print is also logged)
            $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['patient_id', 'status', 'issued_at']);
            $table->index(['follow_up_on', 'status']);         // follow-ups due report (M13-04)
        });

        Schema::create('prescription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prescription_id')->constrained()->restrictOnDelete();
            $table->foreignId('medicine_id')->nullable()->constrained()->restrictOnDelete();
            // {generic_name, brand_name, strength, form, route, label} at the time of writing.
            $table->json('medicine_snapshot');
            $table->string('dose', 50)->nullable();            // "1 tablet", "5 ml", "a pea-sized amount"
            $table->string('frequency', 50)->nullable();       // "1+0+1", "every 8 hours"
            $table->string('duration', 50)->nullable();        // "5 days", "until finished"
            $table->string('quantity', 50)->nullable();        // "15 tablets", "1 bottle"
            $table->string('route', 20)->nullable();           // App\Enums\MedicineRoute, if not the usual
            $table->string('instructions', 500)->nullable();   // "after meals", "খাবারের পরে"
            $table->unsignedSmallInteger('sort');
            $table->timestamps();

            $table->index(['prescription_id', 'sort']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_items');
        Schema::dropIfExists('prescriptions');
    }
};
