<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Imports\ImportBatches;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Models\ImportBatch;
use App\Models\OpeningBalance;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->batches = app(ImportBatches::class);

    // Two patients brought in earlier from the old list, and a family sharing a phone.
    $this->rahim = Patient::factory()->create(['full_name' => 'Rahim Uddin', 'legacy_code' => 'FD-09-22-0001', 'phone' => '01711000001']);
    $this->karima = Patient::factory()->create(['full_name' => 'Karima Begum', 'phone' => '01711000002']);
    Patient::factory()->create(['full_name' => 'Nasir Ahmed', 'phone' => '01711000003']);
    Patient::factory()->create(['full_name' => 'Shila Ahmed', 'phone' => '01711000003']);

    $this->import = function (string $csv): ImportBatch {
        $batch = $this->batches->upload('patient-dues', UploadedFile::fake()->createWithContent('dues.csv', $csv));
        $this->batches->preview($batch);
        $this->batches->start($batch->fresh());

        return $batch->fresh();
    };
});

const DUES_CSV = "PATIENT ID,PATIENT NAME,MOBILE,PRIVIOUS DUE,DATE,V. NO\n"
    ."FD-09-22-0001,Rahim Uddin,,\"2,500.00\",30-Nov-2026,V-118\n"
    .",Karima Begum,1711000002,800,,\n"
    .",Nasir,1711000003,0.00,,\n"
    .",,1711000003,600,,\n"
    ."FD-99-99-9999,Nobody Known,,400,,\n";

it('turns each due into a bill the patient can pay, finding patients by old ID or mobile', function () {
    $batch = ($this->import)(DUES_CSV);

    $rahim = OpeningBalance::query()->where('patient_id', $this->rahim->id)->sole();
    expect($batch->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 2, 'skipped_count' => 1, 'failed_count' => 2])
        ->and($rahim->amount)->toBe('2500.00')
        ->and($rahim->as_of->toDateString())->toBe('2026-11-30')
        ->and($rahim->source_ref)->toBe('V-118')
        ->and($rahim->invoice->status)->toBe(InvoiceStatus::Issued)
        ->and($rahim->invoice->total)->toBe('2500.00')
        ->and(OpeningBalance::query()->where('patient_id', $this->karima->id)->sole()->as_of->isToday())->toBeTrue();
});

it('says why a due could not be matched to a patient', function () {
    $batch = $this->batches->upload('patient-dues', UploadedFile::fake()->createWithContent('dues.csv', DUES_CSV));
    $report = $this->batches->preview($batch);

    expect(collect($report['errors'])->pluck('messages', 'row')->map(fn ($m) => $m[0])->all())->toBe([
        5 => 'No patient found for 01711000003. Import the patients first.',   // two patients share it, no name
        6 => 'No patient found for FD-99-99-9999. Import the patients first.',
    ]);
});

it('does not enter a due twice when the file is imported again', function () {
    ($this->import)(DUES_CSV);
    $again = ($this->import)(DUES_CSV);

    expect($again->created_count)->toBe(0)
        ->and(OpeningBalance::query()->count())->toBe(2);
});

it('voids the bills on undo, except one already being paid', function () {
    $batch = ($this->import)(DUES_CSV);
    app(RecordPayment::class)->handle($this->karima, ['methods' => [['method' => 'cash', 'amount' => '300']]]);

    expect($this->batches->revert($batch, 'Figures not verified'))->toMatchArray(['undone' => 1, 'kept' => 1])
        ->and(OpeningBalance::query()->where('patient_id', $this->rahim->id)->sole()->invoice->status)->toBe(InvoiceStatus::Void)
        ->and(OpeningBalance::query()->where('patient_id', $this->karima->id)->sole()->invoice->status)->not->toBe(InvoiceStatus::Void);
});

it('is for those who may enter old dues', function () {
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());

    expect(fn () => ($this->import)(DUES_CSV))->toThrow(AuthorizationException::class);
});
