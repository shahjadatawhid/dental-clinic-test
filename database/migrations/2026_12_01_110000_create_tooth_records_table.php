<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The dental chart: each row is one finding about one tooth on one day. A tooth's
        // current state is its latest finding; older ones stay as its history. A finding
        // entered by mistake is voided with a reason, never deleted.
        Schema::create('tooth_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->string('tooth_number', 2);              // FDI (App\Support\Tooth)
            $table->string('condition', 20);                // App\Enums\ToothCondition
            $table->string('surfaces', 7)->nullable();      // e.g. "MO"
            $table->string('notes', 500)->nullable();
            $table->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $table->date('recorded_on');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason')->nullable();
            $table->userstamps();                           // created_by = who recorded it
            $table->timestamps();

            $table->index(['patient_id', 'tooth_number', 'recorded_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tooth_records');
    }
};
