<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set when the visit is closed: "ready" (treatments to bill) or "none" (nothing
        // charged). M07 moves it to "billed" when an invoice is issued.
        Schema::table('visits', function (Blueprint $table) {
            $table->string('billing_status', 10)->nullable()->after('closed_by'); // App\Enums\BillingStatus
            $table->index('billing_status');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropIndex(['billing_status']);
            $table->dropColumn('billing_status');
        });
    }
};
