<?php

namespace App\Imports;

use App\Actions\Imports\ImportBatches;
use App\Enums\ImportBatchStatus;
use App\Models\ImportBatch;
use App\Models\ImportRecord;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * Runs a checked import (M14-03). Rows are saved in chunks, each chunk in one transaction
 * and each row in its own savepoint, so a row the app refuses is left out without losing
 * the others, and progress shows after every chunk. It runs as the person who started it,
 * so permissions, userstamps and the audit log name them.
 *
 * Every row ends up in exactly one count: created, updated, skipped (left out by a rule,
 * already in the app, or repeated in the file) or failed. Failed rows are written to an
 * error file — the original cells plus the reason — that can be fixed and imported again;
 * since rows already in are recognised, only the fixed rows go in.
 */
class ImportRunner
{
    /** @var array<string, true> identities of rows already handled in this run */
    private array $seen = [];

    /** @var array<string, array<string, int|string>> field key => (file value => record made for it) */
    private array $made = [];

    public function __construct(private ImportBatches $batches) {}

    public function run(ImportBatch $batch): void
    {
        if ($batch->status !== ImportBatchStatus::Queued) {
            return;
        }
        if (Auth::user() === null && $batch->creator !== null) {
            Auth::setUser($batch->creator);
        }

        $batch->forceFill(['status' => ImportBatchStatus::Running, 'started_at' => now(), 'processed_rows' => 0,
            'created_count' => 0, 'updated_count' => 0, 'skipped_count' => 0, 'failed_count' => 0])->save();

        $errors = $this->errorWriter($batch);
        try {
            $this->process($batch, $errors);
            $errors->close();
            $this->keepErrorFile($batch);
            $batch->forceFill(['status' => ImportBatchStatus::Done, 'finished_at' => now()])->save();
            Audit::record('imported', $batch, 'Import finished', $this->counts($batch));
        } catch (Throwable $e) {
            rescue(fn () => $errors->close(), report: false);
            $this->keepErrorFile($batch);
            $batch->forceFill(['status' => ImportBatchStatus::Failed, 'finished_at' => now(),
                'failure' => mb_substr($e instanceof ValidationException ? (string) collect($e->errors())->flatten()->first() : $e->getMessage(), 0, 1000)])->save();
            Audit::record('import_failed', $batch, 'Import stopped', [...$this->counts($batch), 'failure' => $batch->failure]);
            report($e);
        }
    }

    private function process(ImportBatch $batch, Writer $errors): void
    {
        $importer = $batch->importerInstance();
        $reader = $this->batches->rowReader($batch, $importer);
        $update = $batch->option('on_existing') === 'update' && $importer->canUpdate();
        $columns = array_flip($batch->mapping ?? []);  // field key => column
        $this->seen = [];
        $this->made = [];

        foreach ($this->chunks($batch) as $chunk) {
            // If the chunk fails as a whole, its rows were rolled back: so are its counts.
            $before = $batch->only(['created_count', 'updated_count', 'skipped_count', 'failed_count']);
            try {
                DB::transaction(function () use ($chunk, $batch, $importer, $reader, $update, $columns, $errors) {
                    foreach ($chunk as $number => $cells) {
                        $this->row($batch, $importer, $reader->read($cells), $number, $cells, $update, $columns, $errors);
                    }
                    $batch->processed_rows += count($chunk);
                    $batch->save();
                });
            } catch (Throwable $e) {
                $batch->forceFill($before);
                throw $e;
            }
        }
    }

    /**
     * The file's data rows in groups of imports.chunk, keyed by row number.
     *
     * @return \Generator<int, array<int, list<mixed>>>
     */
    private function chunks(ImportBatch $batch): \Generator
    {
        $size = max(1, (int) config('imports.chunk', 200));
        $max = (int) config('imports.max_rows');
        $chunk = [];
        $total = 0;
        foreach ($this->batches->dataRows($batch) as $number => $cells) {
            if (++$total > $max) {
                throw ValidationException::withMessages(['file' => __('The file has more than :n rows. Split it into smaller files.', ['n' => number_format($max)])]);
            }
            $chunk[$number] = $cells;
            if (count($chunk) >= $size) {
                yield $chunk;
                $chunk = [];
            }
        }
        if ($chunk !== []) {
            yield $chunk;
        }
    }

    /**
     * @param  array{values: array<string, mixed>, errors: list<string>, skip: bool}  $result
     * @param  list<mixed>  $cells
     * @param  array<string, int>  $columns
     */
    private function row(ImportBatch $batch, Importer $importer, array $result, int $number, array $cells, bool $update, array $columns, Writer $errors): void
    {
        if ($result['skip']) {
            $batch->skipped_count++;

            return;
        }
        if ($result['errors'] !== []) {
            $this->fail($batch, $errors, $number, $cells, $result['errors']);

            return;
        }

        $values = $result['values'];
        $identity = $importer->identity($values);
        if ($identity !== null && isset($this->seen[$identity])) {
            $batch->skipped_count++;

            return;
        }

        try {
            // "Create new" lookups are made outside the row's savepoint: a row that fails
            // later must not roll back a doctor or category the next rows will point at.
            foreach ($values as $key => $value) {
                if ($value === ValueParser::CREATE) {
                    $values[$key] = $this->createLookup($importer, $key, ValueParser::text($cells[$columns[$key]] ?? null));
                }
            }

            DB::transaction(function () use ($batch, $importer, $values, $number, $update) {
                $existing = $importer->existing($values);
                if ($existing !== null) {
                    if ($update && $importer->update($existing, $values)) {
                        $this->remember($batch, $existing, ImportRecord::UPDATED, $number);
                        $batch->updated_count++;
                    } else {
                        $batch->skipped_count++;
                    }

                    return;
                }

                $this->remember($batch, $importer->create($values), ImportRecord::CREATED, $number);
                $batch->created_count++;
            });
        } catch (ValidationException $e) {
            $this->fail($batch, $errors, $number, $cells, array_values(array_map('strval', collect($e->errors())->flatten()->all())));

            return;
        }

        if ($identity !== null) {
            $this->seen[$identity] = true;
        }
    }

    private function createLookup(Importer $importer, string $key, string $text): int|string
    {
        $lookupClass = $importer->field($key)?->lookup;
        if ($lookupClass === null || $text === '') {
            throw ValidationException::withMessages([$key => __('Nothing to create for ":field".', ['field' => $key])]);
        }
        $k = mb_strtolower($text);
        if (! isset($this->made[$key][$k])) {
            $lookup = app($lookupClass);
            $this->made[$key][$k] = $lookup->guess($text) ?? $lookup->create($text);
        }

        return $this->made[$key][$k];
    }

    private function remember(ImportBatch $batch, Model $record, string $action, int $number): void
    {
        ImportRecord::query()->create([
            'import_batch_id' => $batch->id,
            'record_type' => $record->getMorphClass(),
            'record_id' => $record->getKey(),
            'action' => $action,
            'row_number' => $number,
        ]);
    }

    /**
     * @param  list<mixed>  $cells
     * @param  list<string>  $messages
     */
    private function fail(ImportBatch $batch, Writer $errors, int $number, array $cells, array $messages): void
    {
        $batch->failed_count++;
        $row = [$number];
        foreach (array_keys($batch->headers ?? []) as $i) {
            $cell = $cells[$i] ?? null;
            $row[] = $cell instanceof \DateTimeInterface || is_scalar($cell) || $cell === null ? $cell : ValueParser::text($cell);
        }
        $row[] = implode(' ', $messages);
        $errors->addRow(Row::fromValues($row));
    }

    private function errorWriter(ImportBatch $batch): Writer
    {
        $writer = new Writer;
        $writer->openToFile($this->errorTempPath($batch));
        $writer->addRow(Row::fromValues([__('Row'), ...($batch->headers ?? []), __('Error')]));

        return $writer;
    }

    private function keepErrorFile(ImportBatch $batch): void
    {
        $temp = $this->errorTempPath($batch);
        if ($batch->failed_count > 0 && is_file($temp)) {
            $path = 'imports/errors/batch-'.$batch->id.'.xlsx';
            Storage::disk((string) config('imports.disk', 'local'))->put($path, (string) file_get_contents($temp));
            $batch->error_file_path = $path;
        }
        @unlink($temp);
    }

    private function errorTempPath(ImportBatch $batch): string
    {
        return storage_path('app/import-errors-'.$batch->id.'.xlsx');
    }

    /** @return array<string, int> */
    private function counts(ImportBatch $batch): array
    {
        return ['rows' => $batch->processed_rows, 'created' => $batch->created_count, 'updated' => $batch->updated_count,
            'skipped' => $batch->skipped_count, 'failed' => $batch->failed_count];
    }
}
