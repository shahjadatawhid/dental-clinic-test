<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What money is spent on (M08). Two levels: e.g. Utilities → Electricity. Taken out
        // of use, never deleted (old vouchers keep their category). A few carry a fixed
        // code so other modules can file their vouchers automatically (refund, settlement…).
        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->foreignId('parent_id')->nullable()->constrained('expense_categories')->restrictOnDelete();
            $table->string('code', 30)->nullable()->unique(); // system categories only
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->userstamps();
            $table->timestamps();

            $table->unique(['parent_id', 'name']);
        });

        // Who money is paid to: suppliers, labs, doctors, utilities, staff…
        Schema::create('payees', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('type', 20); // App\Enums\PayeeType
            $table->string('phone', 20)->nullable();
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->userstamps();
            $table->timestamps();

            $table->unique(['type', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payees');
        Schema::dropIfExists('expense_categories');
    }
};
