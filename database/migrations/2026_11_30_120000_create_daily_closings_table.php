<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per business day once someone closes it. Expected amounts are what the
        // system recorded; counted/confirmed are what the cashier actually has. A day can
        // be reopened (with a reason) and closed again: the row is updated, the audit log
        // keeps every close and reopen.
        Schema::create('daily_closings', function (Blueprint $table) {
            $table->id();
            $table->date('closing_date')->unique();
            $table->string('status', 10)->default('closed');       // App\Enums\ClosingStatus
            $table->json('expected');                               // {"cash": "5000.00", "bkash": "1500.00", ...}
            $table->json('counted');                                // the same keys, as counted/confirmed
            $table->decimal('expected_total', 12, 2);
            $table->decimal('counted_total', 12, 2);
            $table->decimal('difference', 12, 2);                   // counted − expected (+ over, − short)
            $table->unsignedInteger('receipt_count')->default(0);
            $table->string('notes', 1000)->nullable();              // required when there is a difference
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reopen_reason')->nullable();
            $table->userstamps();
            $table->timestamps();
        });

        Schema::table('receipts', function (Blueprint $table) {
            $table->foreign('closing_id')->references('id')->on('daily_closings')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropForeign(['closing_id']);
        });
        Schema::dropIfExists('daily_closings');
    }
};
