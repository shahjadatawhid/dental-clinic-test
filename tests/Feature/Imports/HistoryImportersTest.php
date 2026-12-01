<?php

use App\Actions\Imports\ImportBatches;
use App\Enums\RoleName;
use App\Imports\ValueParser;
use App\Models\Doctor;
use App\Models\ExpenseCategory;
use App\Models\ImportBatch;
use App\Models\LegacyTransaction;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\Receipt;
use App\Models\User;
use App\Services\HistoryReport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

// The pilot clinic's daily sheet layout: income and an expense can share a row.
const DAILY_CSV = "WEEK,DR. NAME,V. NO,DATE,DAY,SOURCE,PATIENT NAME,EARNINGS,EXPENSES,AMOUNT\n"
    ."13-Feb-2024,DR. RAHMAN,1,16-Feb-2024,Fri,FD-00-00-0000,NO PATIENT,0.00,,\n"
    ."13-Feb-2024,DR. RAHMAN,1,16-Feb-2024,Fri,FD-02-24-0001,Rahim Uddin,\"1,200.00\",LAB BILL,700\n"
    ."13-Feb-2024,CLINIC,2,17-Feb-2024,Sat,FD-02-24-0002,Karima Begum,500,,\n"
    ."13-Feb-2024,DR. RAHMAN,2,17-Feb-2024,Sat,FD-02-24-0003,Nasir Ahmed,500,,\n"
    ."13-Feb-2024,DR. RAHMAN,2,17-Feb-2024,Sat,FD-02-24-0003,Nasir Ahmed,500,,\n"
    ."13-Feb-2024,DR. RAHMAN,3,19-Feb-2024,Mon,FD-00-00-0002,FIXED PROFIT,0.00,FIXED PROFIT,2162.50\n";

beforeEach(function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->batches = app(ImportBatches::class);

    $this->rahman = Doctor::factory()->create();
    $this->rahman->staff->forceFill(['full_name' => 'Dr. Rahman'])->save();
    $this->rahim = Patient::factory()->create(['full_name' => 'Rahim Uddin', 'legacy_code' => 'FD-02-24-0001']);
    $this->lab = ExpenseCategory::query()->create(['name' => 'Lab bills']);

    $this->import = function (string $importer, string $csv, array $valueMap = []): ImportBatch {
        $batch = $this->batches->upload($importer, UploadedFile::fake()->createWithContent('daily.csv', $csv));
        $this->batches->saveValueMap($batch, $valueMap);
        $this->batches->preview($batch->fresh());
        $this->batches->start($batch->fresh());

        return $batch->fresh();
    };
    $this->income = fn (string $csv = DAILY_CSV) => ($this->import)('income-history', $csv, ['doctor_id' => ['clinic' => ValueParser::NONE]]);
    $this->expense = fn () => ($this->import)('expense-history', DAILY_CSV, ['expense_category_id' => ['lab bill' => (string) $this->lab->id, 'fixed profit' => ValueParser::CREATE]]);
});

it('reads income from the daily sheet, linking doctors and known patients', function () {
    $batch = ($this->income)();

    $rahim = LegacyTransaction::query()->where('patient_id', $this->rahim->id)->sole();
    $karima = LegacyTransaction::query()->where('patient_name', 'Karima Begum')->sole();
    expect($batch->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 4, 'skipped_count' => 2, 'failed_count' => 0])
        ->and($rahim->direction)->toBe('income')
        ->and($rahim->amount)->toBe('1200.00')
        ->and($rahim->occurred_on->toDateString())->toBe('2024-02-16')
        ->and($rahim->doctor_id)->toBe($this->rahman->id)
        ->and($rahim->voucher_no)->toBe('1')
        ->and($karima->doctor_id)->toBeNull()     // "CLINIC" was matched to "leave blank"
        ->and($karima->patient_id)->toBeNull()
        // Two identical rows are two payments, not a duplicate.
        ->and(LegacyTransaction::query()->where('patient_name', 'Nasir Ahmed')->count())->toBe(2);
});

it('reads the expense columns of the same sheet, creating a category when asked', function () {
    $batch = ($this->expense)();

    $fixed = ExpenseCategory::query()->where('name', 'FIXED PROFIT')->sole();
    expect($batch->created_count)->toBe(2)
        ->and($batch->skipped_count)->toBe(4)
        ->and(LegacyTransaction::query()->where('expense_category_id', $this->lab->id)->sole()->amount)->toBe('700.00')
        ->and(LegacyTransaction::query()->where('expense_category_id', $fixed->id)->sole()->amount)->toBe('2162.50');
});

it('never becomes receipts or vouchers', function () {
    ($this->income)();
    ($this->expense)();

    expect(Receipt::query()->count())->toBe(0)
        ->and(PaymentVoucher::query()->count())->toBe(0)
        ->and(LegacyTransaction::query()->count())->toBe(6);
});

it('adds nothing when a file is imported again, but adds a genuinely new identical row', function () {
    ($this->income)();
    $again = ($this->income)();
    $more = ($this->income)(DAILY_CSV."13-Feb-2024,DR. RAHMAN,2,17-Feb-2024,Sat,FD-02-24-0003,Nasir Ahmed,500,,\n");

    expect($again->created_count)->toBe(0)
        ->and($more->created_count)->toBe(1)
        ->and(LegacyTransaction::query()->where('patient_name', 'Nasir Ahmed')->count())->toBe(3);
});

describe('the before go-live report', function () {
    it('totals income and expenses by month, doctor and category', function () {
        ($this->income)();
        ($this->expense)();

        $r = app(HistoryReport::class)->between(Carbon::parse('2024-02-01'), Carbon::parse('2024-02-29'));

        expect($r['totals'])->toBe(['income' => '2700.00', 'expense' => '2862.50', 'net' => '-162.50', 'rows' => 6])
            ->and($r['months'])->toBe([['month' => '2024-02', 'income' => '2700.00', 'expense' => '2862.50', 'net' => '-162.50']])
            ->and($r['doctors'])->toBe([['name' => 'Dr. Rahman', 'income' => '2200.00', 'rows' => 3], ['name' => 'No doctor', 'income' => '500.00', 'rows' => 1]])
            ->and(collect($r['categories'])->pluck('expense', 'name')->all())->toBe(['FIXED PROFIT' => '2162.50', 'Lab bills' => '700.00']);
    });

    it('leaves out an import that was undone', function () {
        $batch = ($this->income)();
        $this->batches->revert($batch, 'Wrong sheet');

        expect(app(HistoryReport::class)->span())->toBeNull()
            ->and(LegacyTransaction::query()->whereNotNull('voided_at')->count())->toBe(4);
    });

    it('shows the page to finance and opens on the imported dates', function () {
        ($this->income)();

        $this->get(route('reports.history'))->assertOk()
            ->assertSee('Before go-live')->assertSee('৳2,700')->assertSee('Feb 2024')->assertSee('Dr. Rahman');
    });

    it('explains how to bring history in when there is none', function () {
        $this->get(route('reports.history'))->assertOk()->assertSee('No history has been imported.');
    });

    it('is closed to the receptionist', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('reports.history'))->assertForbidden();
    });
});
