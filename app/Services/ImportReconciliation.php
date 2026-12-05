<?php

namespace App\Services;

use App\Actions\Imports\ImportBatches;
use App\Imports\ValueParser;
use App\Models\ImportBatch;
use App\Models\ImportRecord;
use App\Support\Money;
use Illuminate\Validation\ValidationException;

/**
 * Checks an import against its file (M14-09), so the clinic can sign off that nothing was
 * lost on the way in:
 *
 *  - Rows: every row of the file is in exactly one count — added, filled in, left out
 *    (a rule, no amount, already in the app, repeated) or with errors.
 *  - Money (dues, income and expense history): the file's amounts totalled by month, split
 *    into left out, with errors and good rows; and what this import added, still in the
 *    app (not undone). Good rows that were not added were already in the app from before.
 *
 * Totals only — no patient details — so anyone who may see imports may see this.
 *
 * @phpstan-type Month array{month: string, file: string, left_out: string, errors: string, good: string, added: string, earlier: string}
 */
class ImportReconciliation
{
    public function __construct(private ImportBatches $batches) {}

    /**
     * @return array{
     *   rows: array{read: int, created: int, updated: int, skipped: int, failed: int, accounted: bool, still_in: int, undone: int, kept: int},
     *   money: array{months: list<Month>, totals: Month, unreadable: int}|null,
     *   file_kept: bool
     * }
     */
    public function check(ImportBatch $batch): array
    {
        $records = $batch->records()->get();
        $created = $records->where('action', ImportRecord::CREATED);
        $rows = [
            'read' => $batch->processed_rows,
            'created' => $batch->created_count,
            'updated' => $batch->updated_count,
            'skipped' => $batch->skipped_count,
            'failed' => $batch->failed_count,
            'accounted' => $batch->processed_rows === $batch->created_count + $batch->updated_count + $batch->skipped_count + $batch->failed_count,
            'still_in' => $created->whereNull('reverted_at')->count(),
            'undone' => $created->whereNotNull('reverted_at')->count(),
            'kept' => $created->whereNotNull('kept_reason')->count(),
        ];

        $importer = $batch->importerInstance();
        $fields = $importer->moneyFields();
        if ($fields === null) {
            return ['rows' => $rows, 'money' => null, 'file_kept' => $batch->file_path !== null];
        }

        try {
            $months = $this->fileMonths($batch, $fields);
        } catch (ValidationException) {
            return ['rows' => $rows, 'money' => null, 'file_kept' => false];
        }

        // What this import added and is still in the app.
        $created->whereNull('reverted_at')->load('record');
        foreach ($created->whereNull('reverted_at') as $r) {
            $money = $r->record !== null ? $importer->moneyOf($r->record) : null;
            if ($money !== null) {
                $m = substr($money[0], 0, 7);
                $months['data'][$m] ??= $this->empty();
                $months['data'][$m]['added'] += Money::toPaisa($money[1]);
            }
        }

        ksort($months['data']);
        $list = [];
        $sum = $this->empty();
        foreach ($months['data'] as $month => $p) {
            $p['earlier'] = $p['good'] - $p['added'];
            foreach ($p as $k => $v) {
                $sum[$k] += $v;
            }
            $list[] = $this->format($month, $p);
        }

        return ['rows' => $rows, 'money' => ['months' => $list, 'totals' => $this->format('total', $sum), 'unreadable' => $months['unreadable']], 'file_kept' => true];
    }

    /**
     * The file's amounts by month (in paisa): all, left out, with errors, good.
     *
     * @param  array{date: string, amount: string}  $fields
     * @return array{data: array<string, array<string, int>>, unreadable: int}
     */
    private function fileMonths(ImportBatch $batch, array $fields): array
    {
        $importer = $batch->importerInstance();
        $reader = $this->batches->rowReader($batch, $importer);
        $parser = new ValueParser;
        $columns = array_flip($batch->mapping ?? []);
        $format = (string) $batch->option('date_format', 'auto');
        $data = [];
        $unreadable = 0;

        foreach ($this->batches->dataRows($batch) as $cells) {
            $amountField = $importer->field($fields['amount']);
            $dateField = $importer->field($fields['date']);
            $amount = $amountField !== null && isset($columns[$fields['amount']]) ? $parser->parse($amountField, $cells[$columns[$fields['amount']]] ?? null) : null;
            if ($amount === null || $amount->failed()) {
                $unreadable++;

                continue;
            }
            $paisa = Money::toPaisa((string) ($amount->value ?? '0'));
            if ($paisa === 0) {
                continue;
            }
            $date = $dateField !== null && isset($columns[$fields['date']]) ? $parser->parse($dateField, $cells[$columns[$fields['date']]] ?? null, [], $format) : null;
            $month = $date !== null && ! $date->failed() && $date->value !== null ? substr((string) $date->value, 0, 7) : today()->format('Y-m');

            $data[$month] ??= $this->empty();
            $data[$month]['file'] += $paisa;
            $result = $reader->read($cells);
            $bucket = $result['skip'] ? 'left_out' : ($result['errors'] !== [] ? 'errors' : 'good');
            $data[$month][$bucket] += $paisa;
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /** @return array<string, int> */
    private function empty(): array
    {
        return ['file' => 0, 'left_out' => 0, 'errors' => 0, 'good' => 0, 'added' => 0, 'earlier' => 0];
    }

    /**
     * @param  array<string, int>  $p
     * @return Month
     */
    private function format(string $month, array $p): array
    {
        return ['month' => $month, ...array_map(fn (int $v) => Money::fromPaisa($v), $p)];
    }
}
