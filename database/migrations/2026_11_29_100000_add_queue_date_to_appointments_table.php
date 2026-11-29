<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Queue numbers restart every day and must never repeat within a day, even when two
 * desks check patients in at the same moment: the unique index is the final guard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->date('queue_date')->nullable()->after('queue_no');
            $table->unique(['queue_date', 'queue_no']);
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropUnique(['queue_date', 'queue_no']);
            $table->dropColumn('queue_date');
        });
    }
};
