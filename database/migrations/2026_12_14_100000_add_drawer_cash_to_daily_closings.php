<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cash kept in the drawer overnight (a float for change). At closing the cashier says
     * how much they leave; it is the next day's opening cash, part of what that day expects.
     */
    public function up(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->decimal('opening_cash', 12, 2)->default(0)->after('status');   // left by the day closed before this one
            $table->decimal('cash_left', 12, 2)->default(0)->after('counted_total'); // left in the drawer for the next day
        });
    }

    public function down(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->dropColumn(['opening_cash', 'cash_left']);
        });
    }
};
