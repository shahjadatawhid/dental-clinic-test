<?php

namespace App\Console\Commands;

use App\Enums\ImportBatchStatus;
use App\Models\ImportBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Uploaded spreadsheets and error files hold patient and money data, so they are kept only
 * for a while after an import finishes (config imports.keep_files_days). The batch, its
 * counts and its mapping stay. Imports never started are cleared after the same time.
 */
class PruneImportFiles extends Command
{
    protected $signature = 'app:prune-import-files';

    protected $description = 'Remove uploaded import files and error files older than the keep period';

    public function handle(): int
    {
        $disk = Storage::disk((string) config('imports.disk', 'local'));
        $before = now()->subDays((int) config('imports.keep_files_days', 30));
        $removed = 0;

        ImportBatch::query()->whereNull('files_removed_at')
            ->whereNotIn('status', [ImportBatchStatus::Queued->value, ImportBatchStatus::Running->value])
            ->where(fn ($q) => $q->where('finished_at', '<', $before)->orWhere(fn ($q) => $q->whereNull('finished_at')->where('created_at', '<', $before)))
            ->chunkById(100, function ($batches) use ($disk, &$removed) {
                foreach ($batches as $batch) {
                    foreach (array_filter([$batch->file_path, $batch->error_file_path]) as $path) {
                        $disk->delete($path);
                    }
                    $batch->forceFill(['file_path' => null, 'error_file_path' => null, 'files_removed_at' => now()])->save();
                    $removed++;
                }
            });

        $this->info("Removed the files of {$removed} import(s).");

        return self::SUCCESS;
    }
}
