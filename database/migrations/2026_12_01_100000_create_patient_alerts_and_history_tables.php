<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Safety alerts shown wherever the patient is treated: allergies, conditions,
        // medicines that matter for dental work. Never deleted: resolved with a reason
        // (no longer applies, or entered by mistake), so the history stays readable.
        Schema::create('patient_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);            // App\Enums\AlertType
            $table->string('title');               // e.g. "Penicillin", "Diabetes (type 2)"
            $table->string('severity', 10);        // App\Enums\AlertSeverity
            $table->string('notes', 1000)->nullable();
            $table->string('source', 20);          // App\Enums\InfoSource: who said so
            $table->date('recorded_on');           // when the information was given
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolve_reason')->nullable();
            $table->userstamps();                  // created_by = who recorded it
            $table->timestamps();

            $table->index(['patient_id', 'resolved_at']);
        });

        // Past and ongoing illnesses, operations, pregnancies… for the doctor's context.
        Schema::create('patient_medical_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->string('condition');
            $table->string('details', 1000)->nullable();
            $table->string('since', 50)->nullable(); // as told: "2018", "childhood", "3 months"
            $table->boolean('is_current')->default(true);
            $table->string('source', 20);            // App\Enums\InfoSource
            $table->date('recorded_on');
            $table->timestamp('removed_at')->nullable(); // entered by mistake
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('remove_reason')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['patient_id', 'removed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_medical_history');
        Schema::dropIfExists('patient_alerts');
    }
};
