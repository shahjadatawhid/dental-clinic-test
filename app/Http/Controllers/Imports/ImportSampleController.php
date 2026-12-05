<?php

namespace App\Http\Controllers\Imports;

use App\Http\Controllers\Controller;
use App\Imports\ImporterRegistry;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A sample file for one import (M14-10): a row of column names the import recognises
 * straight away, then a couple of made-up rows showing how to write each value. UTF-8 with
 * a BOM so Excel shows Bangla correctly.
 */
class ImportSampleController extends Controller
{
    public function __invoke(string $importer, ImporterRegistry $registry): StreamedResponse
    {
        $imp = $registry->get($importer);
        abort_unless($imp->allows(auth()->user()), 403);

        $fields = $imp->fields();
        $rows = [array_map(fn ($f) => $f->label, $fields)];
        foreach ($imp->examples() as $example) {
            $rows[] = array_map(fn ($f) => $example[$f->key] ?? '', $fields);
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($out, $row, ',', '"', '');
            }
            fclose($out);
        }, $imp->key().'-sample.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
