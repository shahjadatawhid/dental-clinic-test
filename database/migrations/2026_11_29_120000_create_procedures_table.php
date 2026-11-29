<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The clinic's treatment catalog. Never deleted (treatments and invoices refer to
        // it): deactivate instead. Every price change is kept in procedure_price_history.
        Schema::create('procedures', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();             // short, e.g. RCT-ANT
            $table->string('name');
            $table->string('category', 20);                   // App\Enums\ProcedureCategory
            $table->decimal('default_price', 12, 2);          // BDT, current price
            $table->boolean('is_tooth_specific')->default(false); // asks for a tooth number
            $table->boolean('is_settlement_eligible')->default(true); // counts for doctor settlement (M10)
            $table->boolean('is_active')->default(true);
            $table->string('notes', 500)->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['is_active', 'category']);
        });

        Schema::create('procedure_price_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procedure_id')->constrained()->restrictOnDelete();
            $table->decimal('price', 12, 2);
            $table->date('effective_from');
            $table->string('reason')->nullable();
            $table->userstamps();
            $table->timestamps();

            $table->index(['procedure_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_price_history');
        Schema::dropIfExists('procedures');
    }
};
