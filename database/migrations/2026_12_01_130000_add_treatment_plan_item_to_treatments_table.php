<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A treatment done in a visit can carry out one item of a treatment plan (M05-12).
        // The column came with the treatments table; the plan tables exist now, so it gets
        // its foreign key. Recording the treatment marks the item done; removing it puts
        // the item back.
        Schema::table('treatments', function (Blueprint $table) {
            $table->foreign('treatment_plan_item_id')->references('id')->on('treatment_plan_items')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('treatments', function (Blueprint $table) {
            $table->dropForeign(['treatment_plan_item_id']);
        });
    }
};
