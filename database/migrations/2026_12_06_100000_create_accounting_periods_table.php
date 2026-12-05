<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Accounting periods (M09-06): by default calendar months (cutoff open, Q7). Closed
        // by the accountant once every day with money in it is closed; reopened with a
        // reason. While closed, no money dated in it can change (ClosedPeriodGuard, M09-07).
        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->date('starts_on')->unique();
            $table->date('ends_on')->unique();
            $table->string('status', 10)->default('open'); // open | closed
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('close_note', 500)->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reopen_reason')->nullable(); // the latest; every reopen is in the audit log
            $table->userstamps();
            $table->timestamps();

            $table->index(['starts_on', 'ends_on', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_periods');
    }
};
