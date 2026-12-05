<?php

use App\Actions\Imports\ImportBatches;
use App\Enums\ImportBatchStatus;
use App\Enums\RoleName;
use App\Imports\ValueParser;
use App\Models\ImportBatch;
use App\Models\ImportTemplate;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\Support\Imports\FakeImporter;

// A clinic's patient list with its own column names, a placeholder row, a repeated
// patient, an unknown colour and a bad amount.
const PATIENT_CSV = "Doctor,PATIENT ID,PATIENT NAME,MOBILE ,Sex,Colour,Earnings\n"
    ."Dr. Rahman,FD-00-00-0000,NO PATIENT,0,,,\n"
    ."Dr. Rahman,FD-01-25-0001,Rahim Uddin,1711000001,M,Red,\"1,200\"\n"
    ."Dr. Rahman,FD-01-25-0002,Karima Begum,1711000002,F,blue,500/-\n"
    ."Dr. Rahman,FD-01-25-0003,Nasir Ahmed,1711000003,M,Green,300\n"
    ."Dr. Rahman,FD-01-25-0004,Shila Akter,1711000004,F,Red,lots\n"
    ."Dr. Rahman,FD-01-25-0001,Rahim Uddin,1711000001,M,Red,200\n";

beforeEach(function () {
    config(['imports.importers' => [FakeImporter::class]]);
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $this->batches = app(ImportBatches::class);
    $this->upload = fn (string $csv = PATIENT_CSV, string $name = 'patients.csv') => $this->batches->upload('fake', UploadedFile::fake()->createWithContent($name, $csv));
});

describe('the steps', function () {
    it('keeps the upload privately and suggests where each column goes', function () {
        $batch = ($this->upload)();

        expect($batch->headers)->toBe(['Doctor', 'PATIENT ID', 'PATIENT NAME', 'MOBILE', 'Sex', 'Colour', 'Earnings'])
            ->and($batch->mapping)->toBe([1 => 'code', 2 => 'name', 3 => 'phone', 4 => 'gender', 5 => 'colour', 6 => 'amount'])
            ->and($batch->status)->toBe(ImportBatchStatus::Uploaded)
            ->and($batch->option('sheets'))->toBe(['CSV file']);
        Storage::disk('local')->assertExists($batch->file_path);
    });

    it('refuses files that are not spreadsheets or have no column names', function () {
        expect(fn () => $this->batches->upload('fake', UploadedFile::fake()->create('scan.pdf', 10)))->toThrow(ValidationException::class)
            ->and(fn () => ($this->upload)("\n\n"))->toThrow(ValidationException::class);
    });

    it('insists on the required fields and on one column per field', function () {
        $batch = ($this->upload)();

        expect(fn () => $this->batches->saveMapping($batch, [1 => 'code']))->toThrow(ValidationException::class, 'Choose a column for: Name.')
            ->and(fn () => $this->batches->saveMapping($batch, [1 => 'name', 2 => 'name']))->toThrow(ValidationException::class, 'more than one column')
            ->and(fn () => $this->batches->saveMapping($batch, [2 => 'name', 9 => 'code']))->toThrow(ValidationException::class);

        $this->batches->saveMapping($batch, [2 => 'name', 1 => '', 3 => 'phone']);
        expect($batch->fresh()->mapping)->toBe([2 => 'name', 3 => 'phone']);
    });

    it('lists each value of the matched fields with its row count and best guess', function () {
        $values = $this->batches->fileValues(($this->upload)());

        expect(collect($values['colour']['values'])->keyBy('key')->map(fn ($v) => [$v['count'], $v['choice']])->all())
            ->toBe(['red' => [3, '1'], 'green' => [1, ''], 'blue' => [1, '2']])
            ->and(collect($values['gender']['values'])->pluck('choice', 'key')->all())->toBe(['m' => '', 'f' => '']);
    });

    it('only accepts matches from the list', function () {
        $batch = ($this->upload)();

        expect(fn () => $this->batches->saveValueMap($batch, ['colour' => ['green' => '99']]))->toThrow(ValidationException::class);

        $this->batches->saveValueMap($batch, ['colour' => ['Green' => ValueParser::SKIP], 'gender' => ['m' => 'male', 'f' => 'female', 'x' => '']]);
        expect($batch->fresh()->value_map)->toBe(['colour' => ['green' => ValueParser::SKIP], 'gender' => ['m' => 'male', 'f' => 'female']]);
    });

    it('checks every row and says what would happen, saving nothing', function () {
        $batch = ($this->upload)();
        Setting::query()->create(['key' => 'fake.FD-01-25-0002', 'value' => []]);   // Karima is already in
        $this->batches->saveValueMap($batch, ['gender' => ['m' => 'male', 'f' => 'female'], 'colour' => ['green' => ValueParser::SKIP]]);
        $this->batches->saveOptions($batch, ['date_format' => 'auto', 'on_existing' => 'skip', 'skip' => [['column' => 1, 'op' => 'starts', 'value' => 'FD-00-00']]]);

        $report = $this->batches->preview($batch->fresh());

        expect($report)->toMatchArray(['total' => 6, 'new' => 1, 'existing' => 1, 'repeated' => 1, 'skipped' => 2, 'failed' => 1])
            ->and($report['errors'])->toBe([['row' => 6, 'messages' => ['"Amount" is not an amount: "lots".']]])
            ->and($report['samples']['new'][0]['values'])->toMatchArray(['name' => 'Rahim Uddin', 'phone' => '01711000001', 'gender' => 'male', 'colour' => 1, 'amount' => '1200.00'])
            ->and($batch->fresh()->status)->toBe(ImportBatchStatus::Previewed)
            ->and(Setting::query()->where('key', 'like', 'fake.%')->count())->toBe(1);
    });

    it('sends a checked import back for checking when anything changes', function () {
        $batch = ($this->upload)();
        $this->batches->preview($batch);
        $this->batches->saveOptions($batch->fresh(), ['date_format' => 'd/m/Y']);

        expect($batch->fresh()->status)->toBe(ImportBatchStatus::Uploaded);
    });

    it('finds the column names under a title by itself', function () {
        $batch = ($this->upload)('Clinic patient list

Name,Mobile
Rahim,01711000001
');

        expect($batch->header_row)->toBe(3)
            ->and($batch->headers)->toBe(['Name', 'Mobile'])
            ->and($batch->mapping)->toBe([0 => 'name', 1 => 'phone']);
        Volt::test('imports.show', ['batch' => $batch])->assertSee('The column names were found on row 3.');

        // A one-column list keeps its first row.
        expect(($this->upload)('Name
Rahim
Karima
')->header_row)->toBe(1);
    });

    it('reads another header row and suggests the mapping again', function () {
        $batch = ($this->upload)('Clinic patient list

Name,Mobile
Rahim,01711000001
');

        $this->batches->chooseSheet($batch, 0, 1);
        expect($batch->fresh()->headers)->toBe(['Clinic patient list'])->and($batch->fresh()->mapping)->toBe([]);

        $this->batches->chooseSheet($batch, 0, 3);
        expect($batch->fresh()->headers)->toBe(['Name', 'Mobile'])
            ->and($batch->fresh()->mapping)->toBe([0 => 'name', 1 => 'phone'])
            ->and(fn () => $this->batches->chooseSheet($batch, 0, 2))->toThrow(ValidationException::class);
    });

    it('saves a mapping and lays it over the next file by column name', function () {
        $first = ($this->upload)();
        $this->batches->saveMapping($first, [2 => 'name', 3 => 'phone', 0 => 'code']);
        $this->batches->saveValueMap($first->fresh(), ['gender' => []]);
        $template = $this->batches->saveTemplate($first->fresh(), 'Monthly list');

        $second = ($this->upload)("MOBILE ,Doctor,PATIENT NAME\n01711000001,Dr. Rahman,Rahim\n");
        $this->batches->applyTemplate($second, $template);

        expect($second->fresh()->mapping)->toBe([0 => 'phone', 1 => 'code', 2 => 'name'])
            ->and(ImportTemplate::query()->count())->toBe(1);
    });

    it('can\'t be changed once it has run', function () {
        $batch = ($this->upload)();
        $batch->forceFill(['status' => ImportBatchStatus::Done])->save();

        $this->batches->saveMapping($batch, [2 => 'name']);
    })->throws(ValidationException::class, 'already run');

    it('is only for those who may run that import', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());   // imports.run but not patients.create

        ($this->upload)();
    })->throws(AuthorizationException::class);
});

describe('the screens', function () {
    it('lists what can be imported and past imports', function () {
        $batch = ($this->upload)();

        $this->get(route('imports.index'))->assertOk()->assertSee('Fake records')->assertSee('patients.csv')->assertSee('Uploaded');
        $this->get(route('imports.show', $batch))->assertOk()->assertSee('PATIENT NAME')->assertSee('Rahim Uddin');
    });

    it('takes an upload and opens the wizard', function () {
        $component = Volt::test('imports.index')->call('start', 'fake')
            ->set('file', UploadedFile::fake()->createWithContent('list.csv', PATIENT_CSV))->call('upload');

        $batch = ImportBatch::query()->sole();
        $component->assertRedirect(route('imports.show', $batch));
    });

    it('walks through columns, values and options to the check', function () {
        $batch = ($this->upload)();

        $component = Volt::test('imports.show', ['batch' => $batch])
            ->set('mapping.4', '')->call('saveColumns')
            ->assertSet('step', 'values')
            ->assertSee('Green');
        $green = collect($component->get('values')['colour'])->search(fn ($v) => $v['key'] === 'green');

        $component->set("values.colour.$green.choice", ValueParser::SKIP)->call('saveValues')
            ->assertSet('step', 'options')
            ->call('addSkip')->set('skip.0.column', '2')->set('skip.0.op', 'equals')->set('skip.0.value', 'No patient')
            ->call('saveOptions')
            ->assertSet('step', 'check')
            ->assertSee('Will be added')->assertSee('"Amount" is not an amount: "lots".')
            ->assertSee('Nothing has been saved yet.');

        expect($component->get('preview'))->toMatchArray(['new' => 2, 'skipped' => 2, 'failed' => 1, 'repeated' => 1]);
    });

    it('shows an import to someone who may only look at it', function () {
        $batch = ($this->upload)();
        $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());

        $this->get(route('imports.show', $batch))->assertOk()->assertSee('You may look at this import but not change it.')->assertDontSee('Goes to');
    });

    it('is closed to those who may not see imports', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('imports.index'))->assertForbidden();
    });
});
