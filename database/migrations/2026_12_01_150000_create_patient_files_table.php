<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // X-rays, photos and documents of a patient (M05-14). The file itself is a media
        // row (spatie/laravel-medialibrary) on the private disk; this row says what it is.
        // Never deleted: removed with a reason, the file kept.
        Schema::create('patient_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained()->restrictOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);                 // App\Enums\FileKind
            $table->string('caption')->nullable();
            $table->date('taken_on');                   // when the X-ray / photo was taken
            $table->string('tooth_number', 2)->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('remove_reason')->nullable();
            $table->userstamps();                       // created_by = who uploaded it
            $table->timestamps();

            $table->index(['patient_id', 'removed_at', 'taken_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_files');
    }
};
