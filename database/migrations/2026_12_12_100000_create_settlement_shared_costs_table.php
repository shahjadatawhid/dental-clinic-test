<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Clinic costs that doctors share in their settlements (M10-01), e.g. a director's fixed
 * share or rent: an amount per week or month, split equally among the doctors whose plans
 * include shared costs and who earned in the period, or by their income.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlement_shared_costs', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->decimal('amount', 12, 2);
            $table->string('per', 10);                      // week | month
            $table->string('split', 10)->default('equal');  // equal | by_income
            $table->boolean('is_active')->default(true);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_shared_costs');
    }
};
