<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the doctor proposes to do over several visits, with a price estimate the
        // patient accepts or rejects. Progress follows the items as they are done.
        // Plans are never deleted: rejected or cancelled with a reason.
        Schema::create('treatment_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->string('notes', 1000)->nullable();
            $table->string('status', 20)->default('proposed'); // App\Enums\TreatmentPlanStatus
            $table->decimal('estimated_total', 12, 2)->default(0); // sum of items not cancelled
            $table->timestamp('decided_at')->nullable();         // accepted or rejected
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_note')->nullable();         // e.g. "Accepted by mother"; reason if rejected
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['patient_id', 'status']);
        });

        Schema::create('treatment_plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('treatment_plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('procedure_id')->constrained()->restrictOnDelete();
            $table->string('tooth_number', 2)->nullable();
            $table->string('surface', 7)->nullable();
            $table->string('notes', 500)->nullable();
            $table->decimal('estimated_price', 12, 2);
            $table->unsignedSmallInteger('sequence');           // order of work; "visit 1, 2…"
            $table->string('status', 20)->default('planned');   // App\Enums\PlanItemStatus
            $table->timestamp('completed_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['treatment_plan_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treatment_plan_items');
        Schema::dropIfExists('treatment_plans');
    }
};
