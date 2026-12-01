<?php

use App\Actions\Imports\ImportBatches;
use App\Enums\RoleName;
use App\Enums\StaffType;
use App\Imports\ImporterRegistry;
use App\Models\ImportBatch;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $this->batches = app(ImportBatches::class);

    // Upload with the suggested mapping, set options, check, run; returns the finished batch.
    $this->import = function (string $importer, string $csv, array $options = []): ImportBatch {
        $batch = $this->batches->upload($importer, UploadedFile::fake()->createWithContent('list.csv', $csv));
        $this->batches->saveOptions($batch, $options);
        $this->batches->preview($batch->fresh());
        $this->batches->start($batch->fresh());

        return $batch->fresh();
    };
});

it('offers the manager what the role may add, and the receptionist nothing', function () {
    expect(array_keys(app(ImporterRegistry::class)->availableTo(auth()->user())))->toBe(['patients', 'doctors', 'staff', 'procedures', 'medicines', 'labs', 'payees', 'patient-dues', 'income-history', 'expense-history'])
        ->and(app(ImporterRegistry::class)->availableTo(User::factory()->withRole(RoleName::Receptionist)->create()))->toBe([]);
});

describe('patients', function () {
    // The pilot clinic's layout: their own ID, names in capitals, phones without the 0.
    $csv = "Doctors,DATE,PATIENT ID,PATIENT NAME,MOBILE ,ADDRESS,PROFESSION,Sex,Age\n"
        ."Dr. Rahman,8-Sep-2022,FD-09-22-0001,RAHIM UDDIN,1711000001,Mohammadpur,Business,M,34\n"
        ."Dr. Rahman,9-Sep-2022,FD-09-22-0002,Karima Begum,1711000001,Mohammadpur,Teacher,F,30\n"
        ."Dr. Rahman,9-Sep-2022,fd-09-22-0001,Rahim Uddin,1711000001,Mohammadpur,Business,M,34\n"
        ."Dr. Rahman,10-Sep-2022,FD-09-22-0003,X,1711000003,,,M,\n"
        ."Dr. Rahman,10-Sep-2022,FD-09-22-0004,Nasir Ahmed,123456,,,M,\n";

    it('registers each patient with a new number, keeping the old ID and the first visit date', function () use ($csv) {
        $batch = ($this->import)('patients', $csv);

        $rahim = Patient::query()->where('legacy_code', 'FD-09-22-0001')->sole();
        expect($batch->only(['created_count', 'skipped_count', 'failed_count']))->toBe(['created_count' => 2, 'skipped_count' => 1, 'failed_count' => 2])
            ->and($rahim->full_name)->toBe('RAHIM UDDIN')
            ->and($rahim->phone)->toBe('01711000001')
            ->and($rahim->gender)->toBe('male')
            ->and($rahim->occupation)->toBe('Business')
            ->and($rahim->registered_on->toDateString())->toBe('2022-09-08')
            ->and($rahim->age_years)->toBe(34)
            ->and($rahim->age_recorded_on->toDateString())->toBe('2022-09-08')
            ->and($rahim->patient_code)->not->toBe('FD-09-22-0001')
            // Same phone, different name: a family member, not a duplicate.
            ->and(Patient::query()->where('phone', '01711000001')->count())->toBe(2);
    });

    it('explains the rows it leaves out', function () use ($csv) {
        $batch = $this->batches->upload('patients', UploadedFile::fake()->createWithContent('list.csv', $csv));
        $report = $this->batches->preview($batch);

        expect(collect($report['errors'])->pluck('messages', 'row')->map(fn ($m) => implode(' ', $m))->all())->toBe([
            5 => 'The full name field must be at least 2 characters.',
            6 => 'Enter an 11-digit Bangladeshi mobile number, e.g. 01711000000.',
        ]);
    });

    it('recognises patients already in the app and only fills in their blanks', function () use ($csv) {
        ($this->import)('patients', $csv);
        $rahim = Patient::query()->where('legacy_code', 'FD-09-22-0001')->sole();
        $rahim->forceFill(['address' => 'Dhanmondi', 'occupation' => null])->save();

        $batch = ($this->import)('patients', $csv, ['on_existing' => 'update']);

        $rahim->refresh();
        expect($batch->created_count)->toBe(0)
            ->and($batch->updated_count)->toBe(1)    // Karima had nothing blank
            ->and($rahim->address)->toBe('Dhanmondi')
            ->and($rahim->occupation)->toBe('Business');
    });

    it('matches by phone and name when the file has no old IDs', function () {
        $first = ($this->import)('patients', "Name,Mobile\nShila Akter,01711000009\n");
        $again = ($this->import)('patients', "Name,Mobile\nshila  akter,+8801711000009\nShila Akter,01711000010\n");

        expect($first->created_count)->toBe(1)
            ->and($again->created_count)->toBe(1)
            ->and($again->skipped_count)->toBe(1);
    });

    it('undoes by deactivating, except patients seen since', function () use ($csv) {
        $batch = ($this->import)('patients', $csv);
        $karima = Patient::query()->where('legacy_code', 'FD-09-22-0002')->sole();
        Visit::factory()->create(['patient_id' => $karima->id]);

        $result = $this->batches->revert($batch, 'Imported the wrong list');

        expect($result)->toMatchArray(['undone' => 1, 'kept' => 1])
            ->and(Patient::query()->where('legacy_code', 'FD-09-22-0001')->sole()->is_active)->toBeFalse()
            ->and($karima->fresh()->is_active)->toBeTrue();
    });
});

describe('doctors and staff', function () {
    it('adds doctors with their details once, however the name is written', function () {
        $batch = ($this->import)('doctors', "Doctor,BMDC,Speciality,Mobile\nDr. Rahman,A-1234,Orthodontics,01711000020\nDR RAHMAN,,,\nDr. Sultana,,Endodontics,\n");

        $rahman = Staff::query()->where('full_name', 'Dr. Rahman')->sole();
        expect($batch->created_count)->toBe(2)
            ->and($batch->skipped_count)->toBe(1)
            ->and($rahman->type)->toBe(StaffType::Doctor)
            ->and($rahman->user_id)->toBeNull()
            ->and($rahman->doctor->registration_no)->toBe('A-1234')
            ->and($rahman->doctor->specialty)->toBe('Orthodontics')
            ->and(($this->import)('doctors', "Doctor\nDr Rahman\nDr. Sultana\n")->created_count)->toBe(0);
    });

    it('keeps a doctor who has seen patients when the import is undone', function () {
        $batch = ($this->import)('doctors', "Doctor\nDr. Rahman\nDr. Sultana\n");
        $rahman = Staff::query()->where('full_name', 'Dr. Rahman')->sole();
        Visit::factory()->create(['doctor_id' => $rahman->doctor->id]);

        expect($this->batches->revert($batch, 'Wrong clinic list'))->toMatchArray(['undone' => 1, 'kept' => 1])
            ->and(Staff::query()->where('full_name', 'Dr. Sultana')->sole()->is_active)->toBeFalse()
            ->and($rahman->fresh()->is_active)->toBeTrue();
    });

    it('adds other staff and refuses bad phone numbers', function () {
        $batch = ($this->import)('staff', "Name,Designation,Mobile,Joining date\nLima Akter,Receptionist,1711000030,1/3/2024\nBabul Mia,Assistant,999,\n");

        $lima = Staff::query()->where('full_name', 'Lima Akter')->sole();
        expect($batch->created_count)->toBe(1)
            ->and($batch->failed_count)->toBe(1)
            ->and($lima->type)->toBe(StaffType::Staff)
            ->and($lima->designation)->toBe('Receptionist')
            ->and($lima->joined_on->toDateString())->toBe('2024-03-01');
    });
});
