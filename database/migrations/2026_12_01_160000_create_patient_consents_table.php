<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the patient (or, for a child, a guardian) agreed to, when and how, with the
        // scanned form if there is one. Never deleted: a consent that is taken back is
        // withdrawn with a date and reason, and the record stays.
        Schema::create('patient_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);                       // App\Enums\ConsentType
            $table->string('details', 500)->nullable();       // e.g. "RCT and crown on 36"
            $table->date('given_on');
            $table->string('given_by_name');                  // the patient or the guardian who agreed
            $table->string('given_by_relation', 20)->nullable(); // null = the patient; else Patient::GUARDIAN_RELATIONS
            $table->string('method', 20);                     // App\Enums\ConsentMethod
            $table->foreignId('patient_file_id')->nullable()->constrained()->nullOnDelete(); // scanned form
            $table->foreignId('treatment_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->date('withdrawn_on')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('withdraw_reason')->nullable();
            $table->userstamps();                             // created_by = who recorded it
            $table->timestamps();

            $table->index(['patient_id', 'type', 'withdrawn_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_consents');
    }
};
