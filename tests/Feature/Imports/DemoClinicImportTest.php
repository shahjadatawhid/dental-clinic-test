<?php

use App\Actions\Imports\ImportBatches;
use App\Enums\StaffType;
use App\Imports\ValueParser;
use App\Models\ImportBatch;
use App\Models\LegacyTransaction;
use App\Models\OpeningBalance;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Services\DuplicatePatients;
use App\Services\HistoryReport;
use App\Services\ImportReconciliation;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Imports\DemoClinics;

/*
 * M14-10: two made-up clinics' records go through the whole import, in the order the guide
 * gives, the way staff would do it: upload, check the suggested columns, match the values the
 * app can't guess, set the options, check, import. Every result is compared with what the
 * generator knows the files contain.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->user = User::factory()->create();
    $this->user->givePermissionTo(['imports.view', 'imports.run', 'patients.create', 'staff.manage', 'procedures.manage',
        'invoices.opening_balance', 'expenses.create', 'expenses.update', 'reports.finance']);
    $this->actingAs($this->user);
    $this->dir = sys_get_temp_dir().'/demo-clinic-'.uniqid();
    mkdir($this->dir);
    $this->batches = app(ImportBatches::class);

    /*
     * One import, start to finish. $columns: column index => field ('' drops it), applied
     * over the suggestion. Values the app can't place are created when it may create them;
     * $values overrides by field => (file value => choice).
     */
    $this->run = function (string $importer, string $file, int $sheet = 0, int $header = 1, array $columns = [], array $values = [], array $options = []): ImportBatch {
        $batch = $this->batches->upload($importer, new UploadedFile($file, basename($file), null, null, true));
        if ($sheet !== 0 || $header !== 1) {
            $this->batches->chooseSheet($batch, $sheet, $header);
        }
        $this->batches->saveMapping($batch->fresh(), array_replace($batch->fresh()->mapping ?? [], $columns));
        $this->batches->saveOptions($batch->fresh(), $options);
        $map = [];
        foreach ($this->batches->fileValues($batch->fresh()) as $key => $found) {
            $choices = $this->batches->choices($batch->fresh()->importerInstance()->field($key));
            foreach ($found['values'] as $v) {
                $map[$key][$v['key']] = $values[$key][$v['key']] ?? ($v['choice'] !== '' ? $v['choice'] : (isset($choices[ValueParser::CREATE]) ? ValueParser::CREATE : ''));
            }
        }
        $this->batches->saveValueMap($batch->fresh(), $map);
        $report = $this->batches->preview($batch->fresh());
        expect($report['too_many'])->toBeFalse();
        $this->batches->start($batch->fresh());

        return $batch->fresh();
    };

    // The file's money by month as the reconciliation reports it, in paisa.
    $this->fileMoney = function (ImportBatch $batch): array {
        $r = app(ImportReconciliation::class)->check($batch);
        expect($r['rows']['accounted'])->toBeTrue();

        return collect($r['money']['months'])->mapWithKeys(fn ($m) => [$m['month'] => Money::toPaisa($m['good'])])->filter()->all();
    };
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $file) {
        @unlink($file);   // Windows may still hold a workbook open; the temp folder is cleared later
    }
    @rmdir($this->dir);
});

it('brings in Smile Care\'s workbook: title rows, Excel numbers and dates, fee and lab bill on one row', function () {
    $m = DemoClinics::smileCare($this->dir);
    $s = $m['sheets'];

    $doctors = ($this->run)('doctors', $m['file'], $s['Doctors']);
    $procedures = ($this->run)('procedures', $m['file'], $s['Procedures']);
    $patients = ($this->run)('patients', $m['file'], $s['Patient List'], header: 3);
    $dues = ($this->run)('patient-dues', $m['file'], $s['Dues']);
    // The register is imported twice: the fee as income, the lab bill as an expense.
    $income = ($this->run)('income-history', $m['file'], $s['Daily Register'], columns: [5 => '', 6 => ''], values: ['doctor_id' => ['clinic' => ValueParser::NONE]]);
    $labBills = ($this->run)('expense-history', $m['file'], $s['Daily Register'], columns: [4 => ''], values: ['doctor_id' => ['clinic' => ValueParser::NONE]]);
    $running = ($this->run)('expense-history', $m['file'], $s['Expenses']);

    expect($doctors->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 3, 'skipped_count' => 1, 'failed_count' => 0])
        ->and(Staff::query()->where('type', StaffType::Doctor->value)->count())->toBe(3)
        ->and($procedures->created_count)->toBe(6)
        ->and(Procedure::query()->where('name', 'Root canal (molar)')->sole()->default_price)->toBe('8000.00')
        // Patients: the title above the list is skipped by choosing row 3; repeats and bad rows are reported.
        ->and($patients->only(['processed_rows', 'created_count', 'skipped_count', 'failed_count']))
        ->toBe(['processed_rows' => $m['patients']['rows'], 'created_count' => $m['patients']['created'], 'skipped_count' => $m['patients']['skipped'], 'failed_count' => 2])
        ->and(Patient::query()->where('legacy_code', 'SC-0005')->sole()->phone)->toBe('01711000005')   // Excel had dropped the 0
        ->and(Patient::query()->where('legacy_code', 'SC-0003')->sole()->phone)->toBeNull()
        ->and($dues->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => $m['dues']['created'], 'skipped_count' => 1, 'failed_count' => 1])
        ->and(OpeningBalance::query()->sum('amount'))->toEqual($m['dues']['total'])
        ->and($income->failed_count)->toBe(0)
        ->and(($this->fileMoney)($income))->toBe($m['income'])
        ->and($labBills->failed_count + $running->failed_count)->toBe(0);

    // Every income line is linked to its patient; "Clinic" lines have no doctor.
    expect(LegacyTransaction::query()->where('direction', 'income')->whereNull('patient_id')->count())->toBe(0)
        ->and(LegacyTransaction::query()->where('direction', 'income')->whereNull('doctor_id')->count())->toBeGreaterThan(0);

    // Before go-live shows exactly the clinic's own monthly totals.
    $report = app(HistoryReport::class)->between(Carbon::parse('2025-01-01'), Carbon::parse('2025-12-31'));
    foreach ($report['months'] as $month) {
        expect(Money::toPaisa($month['income']))->toBe($m['income'][$month['month']] ?? 0, "income {$month['month']}")
            ->and(Money::toPaisa($month['expense']))->toBe($m['expense'][$month['month']] ?? 0, "expense {$month['month']}");
    }
});

it('brings in Bright Dental\'s Bangla CSV files: month-first dates, Bangla digits, families on one phone', function () {
    $m = DemoClinics::brightDental($this->dir);
    $monthFirst = ['date_format' => 'm/d/Y'];

    $doctors = ($this->run)('doctors', $m['files']['doctors']);
    $patients = ($this->run)('patients', $m['files']['patients'], options: $monthFirst);
    $income = ($this->run)('income-history', $m['files']['income'], options: $monthFirst);
    $expenses = ($this->run)('expense-history', $m['files']['expenses'], options: $monthFirst);

    expect($doctors->created_count)->toBe(2)
        ->and($patients->only(['processed_rows', 'created_count', 'skipped_count', 'failed_count']))
        ->toBe(['processed_rows' => $m['patients']['rows'], 'created_count' => $m['patients']['created'], 'skipped_count' => $m['patients']['skipped'], 'failed_count' => 0])
        ->and(Patient::query()->whereNotNull('gender')->count())->toBe($m['patients']['created'])   // পুরুষ / মহিলা understood
        ->and(Patient::query()->whereNotNull('age_years')->count())->toBe($m['patients']['created'])   // Bangla digits understood
        ->and($income->failed_count)->toBe(0)
        ->and(($this->fileMoney)($income))->toBe($m['income'])
        ->and(LegacyTransaction::query()->where('direction', 'income')->whereNotNull('patient_id')->count())->toBe($m['linked'])
        ->and(LegacyTransaction::query()->where('direction', 'income')->whereNull('doctor_id')->count())->toBe(0)
        ->and($expenses->failed_count)->toBe(0)
        ->and(($this->fileMoney)($expenses))->toBe($m['expense']);

    // Families share a phone but are different people: no duplicates to review.
    expect(app(DuplicatePatients::class)->groups($patients->id))->toBe([]);
});

it('flags month-first dates it cannot read when the format is not set', function () {
    $m = DemoClinics::brightDental($this->dir, patients: 30);

    $batch = $this->batches->upload('patients', new UploadedFile($m['files']['patients'], 'patients.csv', null, null, true));
    $report = $this->batches->preview($batch);

    // Read day-first, every date whose second part is above 12 is reported, not dropped.
    expect($report['failed'])->toBeGreaterThan(0)
        ->and(collect($report['errors'])->flatMap(fn ($e) => $e['messages'])->every(fn ($msg) => str_contains($msg, 'not a date')))->toBeTrue();
});

it('adds nothing when the same files are imported a second time', function () {
    $m = DemoClinics::smileCare($this->dir, patients: 40, days: 20);
    $s = $m['sheets'];
    $all = fn () => [
        ($this->run)('doctors', $m['file'], $s['Doctors']),
        ($this->run)('patients', $m['file'], $s['Patient List'], header: 3),
        ($this->run)('patient-dues', $m['file'], $s['Dues']),
        ($this->run)('income-history', $m['file'], $s['Daily Register'], columns: [5 => '', 6 => ''], values: ['doctor_id' => ['clinic' => ValueParser::NONE]]),
        ($this->run)('expense-history', $m['file'], $s['Expenses']),
    ];
    $all();
    $counts = [Patient::query()->count(), OpeningBalance::query()->count(), LegacyTransaction::query()->count()];

    $again = $all();

    expect(collect($again)->sum('created_count'))->toBe(0)
        ->and([Patient::query()->count(), OpeningBalance::query()->count(), LegacyTransaction::query()->count()])->toBe($counts);
});
