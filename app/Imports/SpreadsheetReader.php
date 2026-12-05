<?php

namespace App\Imports;

use Generator;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

/**
 * Reads an uploaded .xlsx or .csv one row at a time, so a 50,000-row file never sits in
 * memory. Row numbers are the ones the clinic sees in Excel (1 = first row), so an error
 * report can say "row 214". Blank rows are passed over.
 *
 * CSV: comma, semicolon or tab separated (worked out from the first line); UTF-8 with or
 * without Excel's BOM, else read as Windows-1252.
 */
final class SpreadsheetReader
{
    public const EXTENSIONS = ['xlsx', 'csv', 'txt'];

    private string $type;

    public function __construct(private string $path, ?string $extension = null)
    {
        $extension = strtolower($extension ?? pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => __('Upload an Excel (.xlsx) or CSV file.')]);
        }
        $this->type = $extension === 'xlsx' ? 'xlsx' : 'csv';
    }

    /** @return list<string> sheet names, in workbook order (a CSV has one) */
    public function sheets(): array
    {
        if ($this->type === 'csv') {
            return [__('CSV file')];
        }

        $names = [];
        $this->using(function (ReaderInterface $reader) use (&$names) {
            foreach ($reader->getSheetIterator() as $sheet) {
                $names[] = $sheet->getName();
            }
        });

        return $names;
    }

    /**
     * Non-blank rows of a sheet, keyed by their row number.
     *
     * @return Generator<int, list<mixed>>
     */
    public function rows(int $sheet = 0, int $from = 1): Generator
    {
        $reader = $this->open();
        try {
            foreach ($reader->getSheetIterator() as $index => $s) {
                if ($index - 1 !== $sheet) {
                    continue;
                }
                $number = 0;
                foreach ($s->getRowIterator() as $row) {
                    $number++;
                    if ($number < $from) {
                        continue;
                    }
                    $cells = $row->toArray();
                    if (array_filter($cells, fn ($c) => ValueParser::text($c) !== '') === []) {
                        continue;
                    }
                    yield $number => array_values($cells);
                }

                return;
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * The column names on the header row. Blank or repeated names become "Column C" so
     * every column can still be mapped and told apart.
     *
     * @return list<string>
     */
    public function header(int $sheet = 0, int $headerRow = 1): array
    {
        $cells = [];
        foreach ($this->rows($sheet, $headerRow) as $number => $row) {
            $cells = $number === $headerRow ? $row : [];
            break;
        }

        $names = [];
        foreach ($cells as $i => $cell) {
            $name = ValueParser::text($cell);
            if ($name === '' || in_array($name, $names, true)) {
                $name = trim($name.' '.__('(column :letter)', ['letter' => self::letter($i)]));
            }
            $names[] = $name;
        }
        // Drop trailing columns with no name: Excel often reports a few empty ones.
        while ($names !== [] && ValueParser::text($cells[count($names) - 1] ?? null) === '') {
            array_pop($names);
        }

        return $names;
    }

    /**
     * The row that most likely holds the column names. Clinics often put a title (and a
     * blank line) above them: the first row with two or more filled cells within the
     * first rows is taken, else the first row with anything in it (a one-column list).
     */
    public function guessHeaderRow(int $sheet = 0, int $scan = 20): int
    {
        $first = null;
        foreach ($this->rows($sheet) as $number => $row) {
            $first ??= $number;
            if (count(array_filter($row, fn ($c) => ValueParser::text($c) !== '')) >= 2) {
                return $number;
            }
            if ($number >= $scan) {
                break;
            }
        }

        return $first ?? 1;
    }

    /** 0 → A, 25 → Z, 26 → AA */
    public static function letter(int $index): string
    {
        $letter = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letter = chr(65 + ($n - 1) % 26).$letter;
        }

        return $letter;
    }

    private function open(): ReaderInterface
    {
        $reader = $this->type === 'xlsx'
            ? new XlsxReader(new XlsxOptions(SHOULD_PRESERVE_EMPTY_ROWS: true))
            : new CsvReader($this->csvOptions());

        try {
            $reader->open($this->path);
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => __('The file could not be opened. Save it again as .xlsx or .csv and retry.')]);
        }

        return $reader;
    }

    private function using(callable $callback): void
    {
        $reader = $this->open();
        try {
            $callback($reader);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => __('The file could not be read. Save it again as .xlsx or .csv and retry.')]);
        } finally {
            $reader->close();
        }
    }

    private function csvOptions(): CsvOptions
    {
        $sample = (string) @file_get_contents($this->path, false, null, 0, 65536);
        $first = strtok(preg_replace('/^\xEF\xBB\xBF/', '', $sample) ?? $sample, "\r\n") ?: '';
        $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($counts);

        return new CsvOptions(
            SHOULD_PRESERVE_EMPTY_ROWS: true,
            FIELD_DELIMITER: (string) array_key_first($counts),
            ENCODING: mb_check_encoding($sample, 'UTF-8') ? 'UTF-8' : 'Windows-1252',
        );
    }
}
