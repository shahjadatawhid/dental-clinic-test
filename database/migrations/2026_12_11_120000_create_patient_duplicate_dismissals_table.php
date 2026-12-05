<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Pairs of patients staff have checked and found to be different people (M14-08), so the
 * duplicate review stops showing them together. One row per pair, lower id first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_duplicate_dismissals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('other_patient_id')->constrained('patients');
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['patient_id', 'other_patient_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_duplicate_dismissals');
    }
};
