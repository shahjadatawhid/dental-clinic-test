<?php

use App\Enums\RoleName;
use App\Imports\ColumnMatcher;
use App\Imports\ImporterRegistry;
use App\Imports\RowReader;
use App\Imports\SpreadsheetReader;
use App\Imports\ValueParser;
use App\Models\ImportBatch;
use App\Models\ImportTemplate;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\Imports\FakeImporter;

beforeEach(function () {
    config(['imports.importers' => [FakeImporter::class]]);
    $this->importer = new FakeImporter;
    $this->field = fn (string $key) => $this->importer->field($key);
    $this->parse = fn (string $key, mixed $raw, array $map = [], string $format = 'auto') => (new ValueParser)->parse(($this->field)($key), $raw, $map, $format);
});

function tempFile(string $extension, string $contents = ''): string
{
    $path = tempnam(sys_get_temp_dir(), 'imp').'.'.$extension;
    file_put_contents($path, $contents);

    return $path;
}

describe('reading cells', function () {
    it('reads amounts the way clinics write them', function () {
        foreach (['23,635.00' => '23635.00', '৳ 500' => '500.00', '500/-' => '500.00', 'Tk. 1,200' => '1200.00', '1500 BDT' => '1500.00'] as $raw => $expected) {
            expect(($this->parse)('amount', $raw)->value)->toBe($expected);
        }
        expect(($this->parse)('amount', 2162.5)->value)->toBe('2162.50')
            ->and(($this->parse)('amount', 'twelve')->error)->toContain('not an amount')
            ->and(($this->parse)('amount', '  ')->value)->toBeNull();
    });

    it('reads dates in common layouts, day before month', function () {
        expect(($this->parse)('joined_on', '8-Sep-2022')->value)->toBe('2022-09-08')
            ->and(($this->parse)('joined_on', '08/09/22')->value)->toBe('2022-09-08')
            ->and(($this->parse)('joined_on', '31.12.2025')->value)->toBe('2025-12-31')
            ->and(($this->parse)('joined_on', '2025-12-31')->value)->toBe('2025-12-31')
            ->and(($this->parse)('joined_on', 'Sep 8, 2022')->value)->toBe('2022-09-08')
            ->and(($this->parse)('joined_on', 44812)->value)->toBe('2022-09-08')           // Excel serial
            ->and(($this->parse)('joined_on', new DateTimeImmutable('2024-02-16'))->value)->toBe('2024-02-16')
            ->and(($this->parse)('joined_on', '09/08/2022', [], 'm/d/Y')->value)->toBe('2022-09-08')
            ->and(($this->parse)('joined_on', '31/02/2025')->error)->toContain('not a date');
    });

    it('puts back the zero Excel drops from mobile numbers', function () {
        expect(($this->parse)('phone', 1787000111)->value)->toBe('01787000111')
            ->and(($this->parse)('phone', '+880 1711-000000')->value)->toBe('01711000000')
            ->and(($this->parse)('phone', '0')->error)->toContain('not a phone number');
    });

    it('matches choices by value or label and lookups by what the staff chose', function () {
        expect(($this->parse)('gender', 'FEMALE')->value)->toBe('female')
            ->and(($this->parse)('gender', 'F')->error)->toContain('not matched')
            ->and(($this->parse)('gender', 'F', ['f' => 'female'])->value)->toBe('female')
            ->and(($this->parse)('colour', 'blue')->value)->toBe(2)
            ->and(($this->parse)('colour', 'Green', ['green' => 1])->value)->toBe(1)
            ->and(($this->parse)('colour', 'Green', ['green' => ValueParser::SKIP])->skip)->toBeTrue();
    });

    it('keeps text as text and refuses text that is too long', function () {
        expect(($this->parse)('name', '  Rahim   Uddin ')->value)->toBe('Rahim Uddin')
            ->and(($this->parse)('code', 1203.0)->value)->toBe('1203')
            ->and(($this->parse)('name', str_repeat('a', 300))->error)->toContain('longer than 255');
    });
});

describe('reading files', function () {
    it('reads a semicolon CSV saved by Excel with a BOM, skipping blank rows', function () {
        $path = tempFile('csv', "\xEF\xBB\xBFPatient name;Mobile;;Mobile\nRahim Uddin;01711000000;;x\n;;;\nKarima Begum;01811000000;;y\n");
        $reader = new SpreadsheetReader($path);

        expect($reader->sheets())->toHaveCount(1)
            ->and($reader->header())->toBe(['Patient name', 'Mobile', '(column C)', 'Mobile (column D)'])
            ->and(iterator_to_array($reader->rows(0, 2)))->toBe([
                2 => ['Rahim Uddin', '01711000000', '', 'x'],
                4 => ['Karima Begum', '01811000000', '', 'y'],
            ]);
    });

    it('reads every sheet of a workbook, with dates as dates', function () {
        $path = tempFile('xlsx');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName('Patients');
        $writer->addRow(Row::fromValues(['Name', 'Date', 'Earnings']));
        $writer->addRow(Row::fromValuesWithStyles(['Rahim Uddin', new DateTimeImmutable('2024-02-16'), 1200], [1 => new Style()->withFormat('d-mmm-yyyy')]));
        $writer->addNewSheetAndMakeItCurrent()->setName('Payments');
        $writer->addRow(Row::fromValues(['Account', 'Amount']));
        $writer->close();

        $reader = new SpreadsheetReader($path);
        $rows = iterator_to_array($reader->rows(0, 2));

        expect($reader->sheets())->toBe(['Patients', 'Payments'])
            ->and($reader->header(1))->toBe(['Account', 'Amount'])
            ->and($rows[2][0])->toBe('Rahim Uddin')
            ->and($rows[2][1])->toBeInstanceOf(DateTimeInterface::class)
            ->and(($this->parse)('joined_on', $rows[2][1])->value)->toBe('2024-02-16');
    });

    it('refuses other file types', function () {
        new SpreadsheetReader(tempFile('pdf'));
    })->throws(ValidationException::class);

    it('names columns like Excel does', function () {
        expect(SpreadsheetReader::letter(0))->toBe('A')
            ->and(SpreadsheetReader::letter(25))->toBe('Z')
            ->and(SpreadsheetReader::letter(26))->toBe('AA');
    });
});

it('suggests which column goes to which field', function () {
    $map = (new ColumnMatcher)->suggest(['Doctors', 'DATE', 'PATIENT ID', 'PATIENT NAME', 'MOBILE ', 'Sex', 'Notes'], $this->importer->fields());

    expect($map)->toBe([1 => 'joined_on', 2 => 'code', 3 => 'name', 4 => 'phone', 5 => 'gender']);
});

describe('reading a row', function () {
    it('fills the mapped fields, checks the required ones and runs the importer\'s own checks', function () {
        $reader = new RowReader($this->importer, [0 => 'name', 1 => 'phone', 2 => 'amount']);

        expect($reader->read(['Rahim Uddin', '1711000000', '1,200']))->toMatchArray(['errors' => [], 'skip' => false])
            ->and($reader->read(['Rahim Uddin', '1711000000', '1,200'])['values'])->toMatchArray(['name' => 'Rahim Uddin', 'phone' => '01711000000', 'amount' => '1200.00', 'gender' => null])
            ->and($reader->read(['', '1711000000', 'abc'])['errors'])->toBe(['"Amount" is not an amount: "abc".', '"Name" is blank.'])
            ->and($reader->read(['Nobody', '', ''])['errors'])->toBe(['"Nobody" is not a name.']);
    });

    it('leaves out rows the staff asked to skip', function () {
        $reader = new RowReader($this->importer, [0 => 'name', 1 => 'colour'], ['colour' => ['green' => ValueParser::SKIP]], skipRules: [
            ['column' => 0, 'op' => 'equals', 'value' => 'no patient'],
            ['column' => 2, 'op' => 'starts', 'value' => 'FD-00-00'],
        ]);

        expect($reader->read(['NO PATIENT', 'Red'])['skip'])->toBeTrue()
            ->and($reader->read(['Holiday', 'Red', 'FD-00-00-0001'])['skip'])->toBeTrue()
            ->and($reader->read(['Rahim', 'Green'])['skip'])->toBeTrue()
            ->and($reader->read(['Rahim', 'Red', 'FD-05-25-0001'])['skip'])->toBeFalse();
    });
});

it('lays a saved mapping over a new file by column name', function () {
    $template = new ImportTemplate(['importer' => 'fake', 'name' => 'Monthly', 'headers' => ['Name', 'Mobile', 'Extra'], 'mapping' => [0 => 'name', 1 => 'phone']]);

    expect($template->mappingFor(['Extra', 'MOBILE', 'Name']))->toBe([1 => 'phone', 2 => 'name']);
});

it('offers an importer only to those who may run it and hold its module right', function () {
    $this->artisan('app:sync-permissions');
    $registry = app(ImporterRegistry::class);

    expect(array_keys($registry->availableTo(User::factory()->withRole(RoleName::Manager)->create())))->toBe(['fake'])
        ->and($registry->availableTo(User::factory()->withRole(RoleName::Accountant)->create()))->toBe([])   // no patients.create
        ->and($registry->availableTo(User::factory()->withRole(RoleName::Receptionist)->create()))->toBe([]); // no imports.run
});

it('keeps a batch\'s settings and progress', function () {
    $this->actingAs(User::factory()->create());
    $batch = ImportBatch::query()->create(['importer' => 'fake', 'file_name' => 'patients.xlsx', 'mapping' => [0 => 'name', 3 => 'phone'], 'options' => ['date_format' => 'd/m/Y']]);
    $batch->forceFill(['total_rows' => 400, 'processed_rows' => 150])->save();
    $batch->refresh();

    expect($batch->status->value)->toBe('uploaded')
        ->and($batch->mapping)->toBe([0 => 'name', 3 => 'phone'])
        ->and($batch->option('date_format'))->toBe('d/m/Y')
        ->and($batch->progress())->toBe(37)
        ->and($batch->importerInstance())->toBeInstanceOf(FakeImporter::class)
        ->and($batch->created_by)->not->toBeNull();
});
