<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per day: the last queue number given. Check-in locks it FOR UPDATE so
        // simultaneous check-ins take turns (tests/Concurrency/QueueNumberTest).
        Schema::create('queue_counters', function (Blueprint $table) {
            $table->date('queue_date')->primary();
            $table->unsignedSmallInteger('last_no')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_counters');
    }
};
