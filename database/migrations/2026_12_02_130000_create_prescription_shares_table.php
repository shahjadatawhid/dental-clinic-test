<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every time a prescription leaves the system: printed (M06-05) or shared as an
        // expiring link (M06-06). Who, when, and for links when it was opened.
        Schema::create('prescription_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prescription_id')->constrained()->restrictOnDelete();
            $table->string('channel', 20);                    // App\Enums\ShareChannel
            $table->string('token_hash', 64)->nullable()->unique(); // links only: sha256 of the token
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('shared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('shared_at');
            $table->timestamp('first_opened_at')->nullable();
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['prescription_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prescription_shares');
    }
};
