<?php

namespace App\Jobs;

use App\Imports\ImportRunner;
use App\Models\ImportBatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a checked import in the background (M14-03), so a large file doesn't hold up the
 * page. Needs a queue worker: `php artisan queue:work`.
 */
class RunImport implements ShouldQueue
{
    use Queueable;

    /** Big files take a while; never run the same import twice. */
    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $batchId) {}

    public function handle(ImportRunner $runner): void
    {
        $batch = ImportBatch::query()->find($this->batchId);
        if ($batch !== null) {
            $runner->run($batch);
        }
    }
}
