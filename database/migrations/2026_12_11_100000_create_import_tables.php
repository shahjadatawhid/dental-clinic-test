<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Data import (M14): each upload and what it did (import_batches), every record a batch
 * created or filled in so it can be undone (import_records), and saved column mappings
 * (import_templates).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('importer', 40);
            $table->string('file_name');
            $table->string('file_path')->nullable();         // private disk; cleared when the file is removed
            $table->unsignedInteger('file_size')->default(0);
            $table->unsignedSmallInteger('sheet_index')->default(0);
            $table->string('sheet_name')->nullable();
            $table->unsignedInteger('header_row')->default(1);
            $table->json('headers')->nullable();
            $table->json('mapping')->nullable();              // column index => field key
            $table->json('value_map')->nullable();            // field key => (file value => stored value)
            $table->json('options')->nullable();              // date format, skip rules, on existing
            $table->string('status', 12)->default('uploaded');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->string('error_file_path')->nullable();
            $table->string('failure', 1000)->nullable();       // why a run stopped
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('files_removed_at')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->foreignId('reverted_by')->nullable()->constrained('users');
            $table->string('revert_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->index(['importer', 'status']);
        });

        Schema::create('import_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained('import_batches');
            $table->morphs('record');
            $table->string('action', 10);                     // created | updated
            $table->unsignedInteger('row_number');
            $table->timestamp('reverted_at')->nullable();
            $table->string('kept_reason')->nullable();        // why undo left it in place
            $table->timestamps();
            $table->index(['import_batch_id', 'action']);
        });

        Schema::create('import_templates', function (Blueprint $table) {
            $table->id();
            $table->string('importer', 40);
            $table->string('name', 100);
            $table->json('headers')->nullable();
            $table->json('mapping');
            $table->json('value_map')->nullable();
            $table->json('options')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['importer', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_templates');
        Schema::dropIfExists('import_records');
        Schema::dropIfExists('import_batches');
    }
};
