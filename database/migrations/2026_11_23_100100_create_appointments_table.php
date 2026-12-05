<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One booked time with one doctor (and usually one chair). ends_at is exclusive:
        // 10:00–10:30 and 10:30–11:00 do not overlap. Never deleted: cancel instead.
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();

            // A phone request may come before the person is registered: then only the
            // requested name/phone are known, and patient_id is filled in on arrival.
            $table->foreignId('patient_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('requested_name')->nullable();
            $table->string('requested_phone', 20)->nullable();

            $table->foreignId('doctor_id')->constrained()->restrictOnDelete();
            $table->foreignId('chair_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('appointment_type_id')->constrained()->restrictOnDelete();

            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 20)->default('confirmed'); // App\Enums\AppointmentStatus
            $table->string('source', 20)->default('phone');     // phone | walk_in | in_person | portal
            $table->string('reason', 500)->nullable();          // why the patient is coming (front desk words)

            $table->timestamp('checked_in_at')->nullable();
            $table->unsignedSmallInteger('queue_no')->nullable(); // today's queue number, given at check-in
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_reason', 500)->nullable();

            $table->userstamps(); // created_by = who booked it
            $table->timestamps();

            // Double-booking checks look up a doctor's / chair's bookings around a time.
            $table->index(['doctor_id', 'starts_at']);
            $table->index(['chair_id', 'starts_at']);
            $table->index(['patient_id', 'starts_at']);
            $table->index(['starts_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
