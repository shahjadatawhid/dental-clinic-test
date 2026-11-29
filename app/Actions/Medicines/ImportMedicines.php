<?php

namespace App\Actions\Medicines;

use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Models\Medicine;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CSV import into the medicine catalog (medicines.manage), in two steps: read() checks
 * every line and reports what would happen; import() adds the new ones. Lines already
 * in the catalog (or twice in the file) are skipped, never overwritten.
 *
 * Columns (header row, any order, case-insensitive): generic_name (required), form
 * (required: "Tab", "capsule"…), brand_name, strength, route, manufacturer.
 * UTF-8 or Excel's UTF-8 with BOM; comma or semicolon separated.
 *
 * @phpstan-type Row array{line: int, data: array<string, mixed>, label: string}
 * @phpstan-type Report array{new: list<Row>, existing: list<Row>, errors: list<array{line: int, message: string}>}
 */
class ImportMedicines
{
    public const MAX_ROWS = 5000;

    private const COLUMNS = ['generic_name', 'brand_name', 'strength', 'form', 'route', 'manufacturer'];

    private const ALIASES = ['generic' => 'generic_name', 'brand' => 'brand_name', 'name' => 'generic_name', 'company' => 'manufacturer', 'dosage_form' => 'form'];

    public function __construct(private SaveMedicine $save) {}

    /** @return Report */
    public function read(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw ValidationException::withMessages(['csv' => __('The file could not be read.')]);
        }

        try {
            $first = fgets($handle);
            if ($first === false) {
                throw ValidationException::withMessages(['csv' => __('The file is empty.')]);
            }
            $first = preg_replace('/^\xEF\xBB\xBF/', '', $first) ?? $first;
            $sep = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
            $header = array_map(function ($h) {
                $h = str_replace([' ', '-'], '_', strtolower(trim((string) $h)));

                return self::ALIASES[$h] ?? $h;
            }, str_getcsv($first, $sep, '"', ''));
            foreach (['generic_name', 'form'] as $required) {
                if (! in_array($required, $header, true)) {
                    throw ValidationException::withMessages(['csv' => __('The first row must name the columns; ":column" is missing.', ['column' => $required])]);
                }
            }

            $report = ['new' => [], 'existing' => [], 'errors' => []];
            $seen = [];
            $line = 1;
            while (($cells = fgetcsv($handle, null, $sep, '"', '')) !== false) {
                $line++;
                if ($cells === [null] || implode('', array_map('trim', array_map('strval', $cells))) === '') {
                    continue; // blank line
                }
                if ($line - 1 > self::MAX_ROWS) {
                    throw ValidationException::withMessages(['csv' => __('Import at most :n medicines at a time.', ['n' => self::MAX_ROWS])]);
                }
                $row = [];
                foreach ($header as $i => $column) {
                    if (in_array($column, self::COLUMNS, true)) {
                        $row[$column] = isset($cells[$i]) ? trim((string) $cells[$i]) : null;
                    }
                }
                $row['form'] = MedicineForm::fromText($row['form'] ?? null)->value ?? ($row['form'] ?? null);
                if (($row['route'] ?? null) !== null && $row['route'] !== '') {
                    $row['route'] = MedicineRoute::fromText($row['route'])->value ?? $row['route'];
                }

                try {
                    $data = $this->save->validate($row);
                } catch (ValidationException $e) {
                    $report['errors'][] = ['line' => $line, 'message' => (string) collect($e->errors())->flatten()->first()];

                    continue;
                }
                $data['is_active'] = true;
                $key = Medicine::keyFor($data['generic_name'], $data['brand_name'] ?? null, $data['strength'] ?? null, $data['form']);
                $label = (new Medicine($data))->label();
                if (isset($seen[$key])) {
                    $report['errors'][] = ['line' => $line, 'message' => __('Same as line :n.', ['n' => $seen[$key]])];

                    continue;
                }
                $seen[$key] = $line;
                $bucket = Medicine::query()->where('dedupe_key', $key)->exists() ? 'existing' : 'new';
                $report[$bucket][] = ['line' => $line, 'data' => $data, 'label' => $label];
            }

            return $report;
        } finally {
            fclose($handle);
        }
    }

    /** Add the new medicines found by read(). @return int how many were added */
    public function import(string $path, string $fileName): int
    {
        $report = $this->read($path);

        return DB::transaction(function () use ($report, $fileName) {
            // One audit entry for the whole import instead of one per medicine.
            $added = activity()->withoutLogging(function () use ($report) {
                $added = 0;
                foreach ($report['new'] as $row) {
                    $medicine = new Medicine($row['data']);
                    if (Medicine::query()->where('dedupe_key', Medicine::keyFor($medicine->generic_name, $medicine->brand_name, $medicine->strength, $medicine->form))->exists()) {
                        continue; // added by someone else meanwhile
                    }
                    $medicine->save();
                    $added++;
                }

                return $added;
            });
            if ($added > 0) {
                Audit::record('imported', Medicine::query()->latest('id')->firstOrFail(), "Imported {$added} medicines from {$fileName}", [
                    'added' => $added, 'skipped_existing' => count($report['existing']), 'errors' => count($report['errors']),
                ]);
            }

            return $added;
        });
    }
}
