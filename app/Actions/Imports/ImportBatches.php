<?php

namespace App\Actions\Imports;

use App\Enums\ImportBatchStatus;
use App\Imports\ColumnMatcher;
use App\Imports\FieldType;
use App\Imports\Importer;
use App\Imports\ImporterRegistry;
use App\Imports\ImportField;
use App\Imports\RowReader;
use App\Imports\SpreadsheetReader;
use App\Imports\ValueParser;
use App\Jobs\RunImport;
use App\Models\ImportBatch;
use App\Models\ImportRecord;
use App\Models\ImportTemplate;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The import wizard's steps: upload a file, choose the sheet and header row, map columns
 * to fields, match lookup values, set the options and preview what would happen (M14-02,
 * nothing outside import_batches is written); then start it, download its error file or
 * undo it (M14-03). Any change after a preview sends the batch back to "uploaded": the
 * preview is stale and must be checked again before the import can start.
 *
 * @phpstan-type FileValue array{key: string, value: string, count: int, choice: string}
 * @phpstan-type PreviewRow array{row: int, values: array<string, mixed>}
 * @phpstan-type Preview array{
 *   total: int, new: int, existing: int, repeated: int, skipped: int, failed: int,
 *   samples: array{new: list<PreviewRow>, existing: list<PreviewRow>},
 *   errors: list<array{row: int, messages: list<string>}>,
 *   too_many: bool
 * }
 */
class ImportBatches
{
    /** Most distinct values listed per field on the "match values" step. */
    public const MAX_VALUES = 300;

    public const SAMPLE_ROWS = 20;

    public const ERRORS_SHOWN = 200;

    public const ON_EXISTING = ['skip' => 'Leave them as they are', 'update' => 'Fill in what is blank on them'];

    public function __construct(private ImporterRegistry $registry, private ColumnMatcher $matcher) {}

    public function upload(string $importerKey, UploadedFile $file): ImportBatch
    {
        $importer = $this->registry->get($importerKey);
        $this->authorize($importer);

        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, SpreadsheetReader::EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => __('Upload an Excel (.xlsx) or CSV file.')]);
        }
        if ($file->getSize() > (int) config('imports.max_file_kb') * 1024) {
            throw ValidationException::withMessages(['file' => __('The file is larger than :mb MB. Split it into smaller files.', ['mb' => intdiv((int) config('imports.max_file_kb'), 1024)])]);
        }

        $reader = new SpreadsheetReader((string) $file->getRealPath(), $extension);
        $sheets = $reader->sheets();
        $headerRow = $reader->guessHeaderRow(0);
        $headers = $reader->header(0, $headerRow);
        if ($headers === []) {
            throw ValidationException::withMessages(['file' => __('The first sheet is empty. The file needs a row of column names.')]);
        }

        $path = $file->storeAs('imports/'.now()->format('Y-m'), Str::uuid().'.'.$extension, ['disk' => $this->disk()]);

        $batch = ImportBatch::query()->create([
            'importer' => $importer->key(),
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'file_path' => $path,
            'file_size' => (int) $file->getSize(),
            'sheet_index' => 0,
            'sheet_name' => $sheets[0] ?? null,
            'header_row' => $headerRow,
            'headers' => $headers,
            'mapping' => $this->matcher->suggest($headers, $importer->fields()),
            'value_map' => [],
            'options' => ['date_format' => 'auto', 'skip' => [], 'on_existing' => 'skip', 'sheets' => $sheets],
        ]);

        Audit::record('uploaded', $batch, 'Import file uploaded', ['importer' => $importer->key(), 'file' => $batch->file_name]);

        return $batch;
    }

    /** Read another sheet or another header row; the mapping is suggested afresh. */
    public function chooseSheet(ImportBatch $batch, int $sheet, int $headerRow): ImportBatch
    {
        $importer = $this->editable($batch);
        $sheets = (array) $batch->option('sheets', []);
        if (! array_key_exists($sheet, $sheets) || $headerRow < 1 || $headerRow > 1000) {
            throw ValidationException::withMessages(['sheet' => __('Choose a sheet and a header row between 1 and 1000.')]);
        }

        $headers = $this->reader($batch)->header($sheet, $headerRow);
        if ($headers === []) {
            throw ValidationException::withMessages(['header_row' => __('Row :row of this sheet is empty. Choose the row with the column names.', ['row' => $headerRow])]);
        }

        $batch->fill([
            'sheet_index' => $sheet,
            'sheet_name' => $sheets[$sheet],
            'header_row' => $headerRow,
            'headers' => $headers,
            'mapping' => $this->matcher->suggest($headers, $importer->fields()),
            'value_map' => [],
        ]);

        return $this->stale($batch);
    }

    /**
     * @param  array<int|string, string|null>  $mapping  column index => field key ('' = don't import)
     */
    public function saveMapping(ImportBatch $batch, array $mapping): ImportBatch
    {
        $importer = $this->editable($batch);
        $clean = [];
        foreach ($mapping as $column => $key) {
            if ($key === null || $key === '') {
                continue;
            }
            if (! isset(($batch->headers ?? [])[(int) $column]) || $importer->field($key) === null) {
                throw ValidationException::withMessages(['mapping' => __('Choose fields from the list.')]);
            }
            if (in_array($key, $clean, true)) {
                throw ValidationException::withMessages(['mapping' => __('":field" is chosen for more than one column.', ['field' => $importer->field($key)->label])]);
            }
            $clean[(int) $column] = $key;
        }

        $missing = array_filter($importer->requiredFields(), fn ($f) => ! in_array($f->key, $clean, true));
        if ($missing !== []) {
            throw ValidationException::withMessages(['mapping' => __('Choose a column for: :fields.', ['fields' => implode(', ', array_map(fn ($f) => $f->label, $missing))])]);
        }
        ksort($clean);

        $batch->mapping = $clean;
        // Drop value matches for fields no longer mapped.
        $batch->value_map = array_intersect_key($batch->value_map ?? [], array_flip($clean));

        return $this->stale($batch);
    }

    public function applyTemplate(ImportBatch $batch, ImportTemplate $template): ImportBatch
    {
        $this->editable($batch);
        if ($template->importer !== $batch->importer) {
            throw ValidationException::withMessages(['template' => __('That saved mapping is for another kind of import.')]);
        }

        $batch->mapping = $template->mappingFor($batch->headers ?? []);
        $batch->value_map = $template->value_map ?? [];
        $batch->options = [...($batch->options ?? []), ...array_intersect_key($template->options ?? [], array_flip(['date_format', 'on_existing']))];

        return $this->stale($batch);
    }

    public function saveTemplate(ImportBatch $batch, string $name): ImportTemplate
    {
        $this->authorize($batch->importerInstance());
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages(['template_name' => __('Give the mapping a name of up to 100 characters.')]);
        }

        return ImportTemplate::query()->updateOrCreate(
            ['importer' => $batch->importer, 'name' => $name],
            ['headers' => $batch->headers, 'mapping' => $batch->mapping ?? [], 'value_map' => $batch->value_map,
                'options' => array_intersect_key($batch->options ?? [], array_flip(['date_format', 'on_existing']))],
        );
    }

    /**
     * Every distinct value in the file for each mapped choice/lookup field, with how many
     * rows carry it and the current or suggested match.
     *
     * @return array<string, array{values: list<FileValue>, more: bool}>
     */
    public function fileValues(ImportBatch $batch): array
    {
        $importer = $this->viewable($batch);
        $columns = [];
        foreach ($batch->mapping ?? [] as $column => $key) {
            $field = $importer->field($key);
            if ($field !== null && $field->type->needsValueMapping()) {
                $columns[(int) $column] = $key;
            }
        }
        if ($columns === []) {
            return [];
        }

        $found = array_fill_keys($columns, []);
        $more = array_fill_keys($columns, false);
        foreach ($this->dataRows($batch) as $cells) {
            foreach ($columns as $column => $key) {
                $text = ValueParser::text($cells[$column] ?? null);
                if ($text === '') {
                    continue;
                }
                $k = mb_strtolower($text);
                if (isset($found[$key][$k])) {
                    $found[$key][$k]['count']++;
                } elseif (count($found[$key]) < self::MAX_VALUES) {
                    $found[$key][$k] = ['key' => $k, 'value' => $text, 'count' => 1, 'choice' => ''];
                } else {
                    $more[$key] = true;
                }
            }
        }

        $result = [];
        foreach ($found as $key => $values) {
            $field = $importer->field($key);
            $saved = ($batch->value_map ?? [])[$key] ?? [];
            $values = array_values($values);
            foreach ($values as $i => $v) {
                $values[$i]['choice'] = (string) ($saved[$v['key']] ?? $this->guess($field, $v['value']) ?? '');
            }
            usort($values, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['value'], $b['value']));
            $result[$key] = ['values' => $values, 'more' => $more[$key]];
        }

        return $result;
    }

    /**
     * @param  array<string, array<string, string|null>>  $valueMap  field key => (file value key => choice)
     */
    public function saveValueMap(ImportBatch $batch, array $valueMap): ImportBatch
    {
        $importer = $this->editable($batch);
        $clean = [];
        foreach ($valueMap as $key => $values) {
            $field = $importer->field((string) $key);
            if ($field === null || ! $field->type->needsValueMapping() || ! in_array($key, $batch->mapping ?? [], true)) {
                continue;
            }
            $allowed = $this->choices($field);
            foreach ($values as $fileValue => $choice) {
                if ($choice === null || $choice === '') {
                    continue;
                }
                if (! array_key_exists((string) $choice, $allowed)) {
                    throw ValidationException::withMessages(['values' => __('Choose a match from the list for ":value".', ['value' => $fileValue])]);
                }
                $clean[$key][mb_strtolower((string) $fileValue)] = (string) $choice;
            }
        }
        $batch->value_map = $clean;

        return $this->stale($batch);
    }

    /**
     * @param  array{date_format?: string, on_existing?: string, skip?: list<array{column: int|string, op: string, value?: string|null}>}  $options
     */
    public function saveOptions(ImportBatch $batch, array $options): ImportBatch
    {
        $importer = $this->editable($batch);
        $format = $options['date_format'] ?? 'auto';
        $onExisting = $options['on_existing'] ?? 'skip';
        if (! array_key_exists($format, ValueParser::DATE_FORMATS) || ! array_key_exists($onExisting, self::ON_EXISTING) || ($onExisting === 'update' && ! $importer->canUpdate())) {
            throw ValidationException::withMessages(['options' => __('Choose the options from the lists.')]);
        }

        $skip = [];
        foreach ($options['skip'] ?? [] as $rule) {
            $column = (int) $rule['column'];
            $value = trim((string) ($rule['value'] ?? ''));
            if (! isset(($batch->headers ?? [])[$column]) || ! array_key_exists($rule['op'], RowReader::SKIP_OPS)) {
                throw ValidationException::withMessages(['skip' => __('Each rule needs a column and a condition.')]);
            }
            if ($rule['op'] !== 'empty' && $value === '') {
                throw ValidationException::withMessages(['skip' => __('Each rule needs a value to look for.')]);
            }
            $skip[] = ['column' => $column, 'op' => $rule['op'], 'value' => $rule['op'] === 'empty' ? '' : mb_substr($value, 0, 100)];
        }

        $batch->options = [...($batch->options ?? []), 'date_format' => $format, 'on_existing' => $onExisting, 'skip' => $skip];

        return $this->stale($batch);
    }

    /**
     * The dry run: reads every row as the import would and says what would happen. Writes
     * nothing but the batch's status and row count.
     *
     * @return Preview
     */
    public function preview(ImportBatch $batch): array
    {
        $importer = $this->editable($batch);
        $this->saveMapping($batch, $batch->mapping ?? []); // still valid?

        $rows = $this->rowReader($batch, $importer);
        $report = ['total' => 0, 'new' => 0, 'existing' => 0, 'repeated' => 0, 'skipped' => 0, 'failed' => 0,
            'samples' => ['new' => [], 'existing' => []], 'errors' => [], 'too_many' => false];
        $seen = [];
        $max = (int) config('imports.max_rows');

        foreach ($this->dataRows($batch) as $number => $cells) {
            if (++$report['total'] > $max) {
                $report['total'] = $max;
                $report['too_many'] = true;
                break;
            }
            $result = $rows->read($cells);
            if ($result['skip']) {
                $report['skipped']++;

                continue;
            }
            if ($result['errors'] !== []) {
                $report['failed']++;
                if (count($report['errors']) < self::ERRORS_SHOWN) {
                    $report['errors'][] = ['row' => $number, 'messages' => $result['errors']];
                }

                continue;
            }
            $identity = $importer->identity($result['values']);
            if ($identity !== null && isset($seen[$identity])) {
                $report['repeated']++;

                continue;
            }
            if ($identity !== null) {
                $seen[$identity] = true;
            }
            $kind = $importer->existing($result['values']) !== null ? 'existing' : 'new';
            $report[$kind]++;
            if (count($report['samples'][$kind]) < self::SAMPLE_ROWS) {
                $report['samples'][$kind][] = ['row' => $number, 'values' => $result['values']];
            }
        }

        $batch->forceFill(['status' => ImportBatchStatus::Previewed, 'total_rows' => $report['total']])->save();

        return $report;
    }

    /** Queue a checked import to run in the background (M14-03). */
    public function start(ImportBatch $batch): ImportBatch
    {
        $this->editable($batch);
        if ($batch->status !== ImportBatchStatus::Previewed) {
            throw ValidationException::withMessages(['batch' => __('Check the file first; something changed since the last check.')]);
        }

        $batch->forceFill(['status' => ImportBatchStatus::Queued])->save();
        Audit::record('queued', $batch, 'Import started', ['importer' => $batch->importer, 'file' => $batch->file_name, 'rows' => $batch->total_rows]);
        RunImport::dispatch($batch->id);

        return $batch;
    }

    /**
     * Undo a finished import: every record it created is voided or deactivated by its
     * importer (nothing is deleted), unless it has been used since — those stay, with the
     * reason. Records it only filled in keep their new values.
     *
     * @return array{undone: int, kept: int, updated: int}
     */
    public function revert(ImportBatch $batch, string $reason): array
    {
        $importer = $this->viewable($batch);
        if (! in_array($batch->status, [ImportBatchStatus::Done, ImportBatchStatus::Failed], true)) {
            throw ValidationException::withMessages(['batch' => __('Only a finished import can be undone.')]);
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => __('Say why the import is being undone (at least 5 characters).')]);
        }

        $result = ['undone' => 0, 'kept' => 0, 'updated' => $batch->records()->where('action', ImportRecord::UPDATED)->count()];
        $batch->records()->where('action', ImportRecord::CREATED)->whereNull('reverted_at')->whereNull('kept_reason')
            ->chunkById(200, function ($records) use ($importer, $reason, &$result) {
                foreach ($records as $record) {
                    DB::transaction(function () use ($record, $importer, $reason, &$result) {
                        $model = $record->record;
                        $kept = $model === null ? null : $importer->revert($model, $reason);
                        if ($kept === null) {
                            $record->forceFill(['reverted_at' => now()])->save();
                            $result['undone']++;
                        } else {
                            $record->forceFill(['kept_reason' => mb_substr($kept, 0, 255)])->save();
                            $result['kept']++;
                        }
                    });
                }
            });

        $batch->forceFill(['status' => ImportBatchStatus::Reverted, 'reverted_at' => now(), 'reverted_by' => auth()->id(), 'revert_reason' => $reason])->save();
        Audit::record('reverted', $batch, 'Import undone', $result, reason: $reason);

        return $result;
    }

    /** The error file of a finished import, for download (logged: it holds the file's data). */
    public function errorFile(ImportBatch $batch): string
    {
        $this->viewable($batch);
        if ($batch->error_file_path === null || ! Storage::disk($this->disk())->exists($batch->error_file_path)) {
            throw ValidationException::withMessages(['file' => __('There is no error file for this import, or it is no longer kept.')]);
        }
        Audit::record('exported', $batch, 'Import error file downloaded', ['rows' => $batch->failed_count]);

        return Storage::disk($this->disk())->path($batch->error_file_path);
    }

    /**
     * What can be chosen for a file value: the field's options or the lookup's records,
     * plus "create new" (when allowed) and "skip these rows".
     *
     * @return array<string, string> stored value => label
     */
    public function choices(ImportField $field): array
    {
        $choices = [];
        if ($field->type === FieldType::Choice) {
            $choices = $field->options;
        } elseif ($field->lookup !== null) {
            $lookup = app($field->lookup);
            foreach ($lookup->options() as $id => $label) {
                $choices[(string) $id] = $label;
            }
            if ($lookup->canCreate()) {
                $choices[ValueParser::CREATE] = __('+ Create new');
            }
        }
        if (! $field->required) {
            $choices[ValueParser::NONE] = __('Leave blank');
        }
        $choices[ValueParser::SKIP] = __('Skip these rows');

        return $choices;
    }

    /**
     * The first few values under each column, to help staff recognise it.
     *
     * @return array<int, list<string>> column index => samples
     */
    public function samples(ImportBatch $batch, int $count = 3): array
    {
        $this->viewable($batch);
        $samples = array_fill_keys(array_keys($batch->headers ?? []), []);
        $rows = 0;
        foreach ($this->dataRows($batch) as $cells) {
            foreach ($samples as $column => $list) {
                $text = ValueParser::text($cells[$column] ?? null);
                if ($text !== '' && count($list) < $count) {
                    $samples[$column][] = mb_strimwidth($text, 0, 40, '…');
                }
            }
            if (++$rows >= 50) {
                break;
            }
        }

        return $samples;
    }

    public function rowReader(ImportBatch $batch, ?Importer $importer = null): RowReader
    {
        return new RowReader(
            $importer ?? $batch->importerInstance(),
            $batch->mapping ?? [],
            $batch->value_map ?? [],
            (string) $batch->option('date_format', 'auto'),
            (array) $batch->option('skip', []),
        );
    }

    /** @return \Generator<int, list<mixed>> data rows (below the header), by row number */
    public function dataRows(ImportBatch $batch): \Generator
    {
        yield from $this->reader($batch)->rows($batch->sheet_index, $batch->header_row + 1);
    }

    private function reader(ImportBatch $batch): SpreadsheetReader
    {
        if ($batch->file_path === null || ! Storage::disk($this->disk())->exists($batch->file_path)) {
            throw ValidationException::withMessages(['file' => __('The uploaded file is no longer kept. Upload it again.')]);
        }

        return new SpreadsheetReader(Storage::disk($this->disk())->path($batch->file_path));
    }

    private function guess(ImportField $field, string $value): int|string|null
    {
        $parsed = (new ValueParser)->parse($field, $value);

        return $parsed->failed() || $parsed->skip ? null : $parsed->value;
    }

    private function stale(ImportBatch $batch): ImportBatch
    {
        $batch->status = ImportBatchStatus::Uploaded;
        $batch->save();

        return $batch;
    }

    private function editable(ImportBatch $batch): Importer
    {
        $importer = $this->viewable($batch);
        if (! $batch->status->isEditable()) {
            throw ValidationException::withMessages(['batch' => __('This import has already run; start a new one to change it.')]);
        }

        return $importer;
    }

    private function viewable(ImportBatch $batch): Importer
    {
        $importer = $batch->importerInstance();
        $this->authorize($importer);

        return $importer;
    }

    private function authorize(Importer $importer): void
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $importer->allows($user)) {
            throw new AuthorizationException(__('You may not run this import.'));
        }
    }

    private function disk(): string
    {
        return (string) config('imports.disk', 'local');
    }
}
