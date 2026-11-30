<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // M07-11: a bill whose discount is above the clinic's limit is issued only after a
        // manager approves it. Changing a discount afterwards clears the approval.
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('discount_approved_by')->nullable()->after('discount_total')->constrained('users')->nullOnDelete();
            $table->timestamp('discount_approved_at')->nullable()->after('discount_approved_by');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discount_approved_by');
            $table->dropColumn('discount_approved_at');
        });
    }
};
