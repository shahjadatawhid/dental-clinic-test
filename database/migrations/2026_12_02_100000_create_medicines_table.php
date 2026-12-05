<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The medicine catalog the doctor picks from when prescribing (M06). Prescriptions
        // keep a copy of the name and strength, so editing the catalog never changes an
        // old prescription. Medicines are taken out of use, never deleted.
        Schema::create('medicines', function (Blueprint $table) {
            $table->id();
            $table->string('generic_name', 150);
            $table->string('brand_name', 150)->nullable();
            $table->string('strength', 50)->nullable();      // "500 mg", "0.2% w/v"
            $table->string('form', 20);                       // App\Enums\MedicineForm
            $table->string('route', 20)->nullable();          // App\Enums\MedicineRoute
            $table->string('manufacturer', 150)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 500)->nullable();
            // One row per generic + brand + strength + form (brand '' when none), so an
            // import can't add the same medicine twice.
            $table->string('dedupe_key', 191)->unique();
            $table->userstamps();
            $table->timestamps();

            $table->index('generic_name');
            $table->index('brand_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medicines');
    }
};
