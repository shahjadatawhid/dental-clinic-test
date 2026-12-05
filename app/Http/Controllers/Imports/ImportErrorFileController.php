<?php

namespace App\Http\Controllers\Imports;

use App\Actions\Imports\ImportBatches;
use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Downloads the rows an import left out, with the reason for each (M14-03), named after
 * the uploaded file: "patients-errors.xlsx".
 */
class ImportErrorFileController extends Controller
{
    public function __invoke(ImportBatch $batch, ImportBatches $batches): BinaryFileResponse
    {
        try {
            $path = $batches->errorFile($batch);
        } catch (ValidationException) {
            abort(404);
        }

        return response()->download($path, pathinfo($batch->file_name, PATHINFO_FILENAME).'-errors.xlsx');
    }
}
