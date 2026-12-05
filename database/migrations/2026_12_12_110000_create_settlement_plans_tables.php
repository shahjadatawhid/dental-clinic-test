<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Doctors' settlement plans (M10-02). Each row is one version of a doctor's plan, in force
 * from effective_from until the day before the next version starts (effective_to). The
 * rules say what the doctor gets: a percentage (with overrides per category or procedure),
 * fixed amounts per visit, per procedure or per period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settlement_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained('doctors');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('preset', 30)->nullable();               // the preset it started from, if any
            $table->string('basis', 10)->default('collected');      // collected | billed
            $table->string('scope', 10)->default('all');            // all | only | except (procedure categories)
            $table->json('scope_categories')->nullable();
            $table->string('lab_cost', 10)->default('clinic');      // who bears it: shared | doctor | clinic
            $table->string('materials', 10)->default('clinic');
            $table->string('payment_charges', 10)->default('clinic');
            $table->string('shared_costs', 10)->default('clinic');
            $table->decimal('minimum_amount', 12, 2)->nullable();   // the doctor gets at least this…
            $table->string('minimum_per', 10)->nullable();          // …per week | month
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['doctor_id', 'effective_from']);
        });

        Schema::create('settlement_plan_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('settlement_plan_id')->constrained('settlement_plans');
            $table->string('type', 15);                              // percent | per_visit | per_procedure | per_period
            $table->string('category', 20)->nullable();              // percent override for a procedure category
            $table->foreignId('procedure_id')->nullable()->constrained('procedures');
            $table->decimal('rate', 5, 2)->nullable();               // percent
            $table->decimal('amount', 12, 2)->nullable();            // fixed amounts
            $table->string('per', 10)->nullable();                   // per_period: week | month
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settlement_plan_rules');
        Schema::dropIfExists('settlement_plans');
    }
};
