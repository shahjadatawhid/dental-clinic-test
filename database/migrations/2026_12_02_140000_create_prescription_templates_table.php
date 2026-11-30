<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A doctor's own saved set of prescription lines (M06-07), e.g. "Extraction
        // aftercare". Applying one only fills the draft; the doctor still reviews it.
        // A working aid, not a record: it may be deleted.
        Schema::create('prescription_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            // [{medicine_id, dose, frequency, duration, quantity, route, instructions}, …]
            $table->json('lines');
            $table->text('advice')->nullable();
            $table->unsignedInteger('times_used')->default(0);
            $table->timestamps();

            $table->unique(['doctor_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_templates');
    }
};
