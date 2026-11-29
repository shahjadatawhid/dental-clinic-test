<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // People who want an appointment that isn't free yet. Kept after booking/removal
        // (status) so the history shows how the waitlist was used. Never deleted.
        Schema::create('waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('requested_name')->nullable();   // caller not registered yet
            $table->string('requested_phone', 20)->nullable();

            $table->foreignId('doctor_id')->nullable()->constrained()->restrictOnDelete(); // null = any doctor
            $table->foreignId('appointment_type_id')->constrained()->restrictOnDelete();
            $table->date('preferred_from');
            $table->date('preferred_to');
            $table->string('preferred_time', 10)->default('any'); // any | morning | afternoon | evening
            $table->string('notes', 500)->nullable();

            $table->string('status', 10)->default('waiting');     // waiting | booked | removed
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('removed_reason', 255)->nullable();
            $table->timestamp('closed_at')->nullable();

            $table->userstamps();
            $table->timestamps();

            $table->index(['status', 'preferred_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waitlist_entries');
    }
};
