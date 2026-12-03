<?php

use App\Actions\Imports\ImportBatches;
use App\Enums\ImportBatchStatus;
use App\Enums\RoleName;
use App\Imports\SpreadsheetReader;
use App\Imports\ValueParser;
use App\Models\ImportBatch;
use App\Models\ImportRecord;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\Imports\FakeImporter;

// Rows: a placeholder, a new patient, one already in (no phone yet), the new one again,
// a bad amount, one the app refuses, and two with a colour the clinic wants created.
const RUN_CSV = "Code,Name,Mobile,Colour,Amount\n"
    ."FD-00-00-0000,NO PATIENT,,,\n"
    ."P-1,Rahim Uddin,1711000001,Red,100\n"
    ."P-2,Karima Begum,1711000002,Blue,200\n"
    ."P-1,Rahim Uddin,1711000001,Red,100\n"
    ."P-3,Nasir Ahmed,1711000003,Red,lots\n"
    ."P-4,Refused,1711000004,Red,50\n"
    ."P-5,Shila Akter,1711000005,Green,70\n"
    ."P-6,Jamal Hossain,1711000006,green,80\n";

beforeEach(function () {
    config(['imports.importers' => [FakeImporter::class], 'imports.chunk' => 3]);
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->actingAs($this->manager = User::factory()->withRole(RoleName::Manager)->create());
    $this->batches = app(ImportBatches::class);
    Setting::query()->create(['key' => 'fake.P-2', 'value' => ['name' => 'Karima Begum', 'phone' => null]]);

    // Upload, match Green to "create new", leave out placeholders, fill in blanks, check.
    $this->prepare = function (string $csv = RUN_CSV, string $onExisting = 'update'): ImportBatch {
        $batch = $this->batches->upload('fake', UploadedFile::fake()->createWithContent('patients.csv', $csv));
        $this->batches->saveValueMap($batch, ['colour' => ['green' => ValueParser::CREATE]]);
        $this->batches->saveOptions($batch->fresh(), ['on_existing' => $onExisting, 'skip' => [['column' => 0, 'op' => 'starts', 'value' => 'FD-00-00']]]);
        $this->batches->preview($batch->fresh());

        return $batch->fresh();
    };
});

it('imports every good row, fills in blanks and lists the rest', function () {
    $batch = ($this->prepare)();
    $this->batches->start($batch);   // the test queue runs it at once
    $batch->refresh();

    expect($batch->status)->toBe(ImportBatchStatus::Done)
        ->and($batch->only(['processed_rows', 'created_count', 'updated_count', 'skipped_count', 'failed_count']))
        ->toBe(['processed_rows' => 8, 'created_count' => 3, 'updated_count' => 1, 'skipped_count' => 2, 'failed_count' => 2])
        ->and(Setting::query()->where('key', 'fake.P-2')->sole()->value['phone'])->toBe('01711000002')
        ->and($batch->records()->orderBy('row_number')->pluck('action', 'row_number')->all())->toBe([3 => 'created', 4 => 'updated', 8 => 'created', 9 => 'created'])
        ->and($batch->records()->first()->record)->toBeInstanceOf(Setting::class)
        ->and(Activity::query()->where('log_name', 'import_batches')->where('event', 'imported')->exists())->toBeTrue();
});

it('creates a new lookup record once for all rows that asked for it', function () {
    $this->batches->start(($this->prepare)());

    $green = Setting::query()->where('key', 'colour.green')->sole();
    expect(Setting::query()->where('key', 'fake.P-5')->sole()->value['colour'])->toBe($green->id)
        ->and(Setting::query()->where('key', 'fake.P-6')->sole()->value['colour'])->toBe($green->id);
});

it('writes the failed rows and their reasons to an error file', function () {
    $batch = ($this->prepare)();
    $this->batches->start($batch);
    $batch->refresh();

    $rows = iterator_to_array((new SpreadsheetReader(Storage::disk('local')->path($batch->error_file_path)))->rows());

    expect(array_values($rows))->toBe([
        ['Row', 'Code', 'Name', 'Mobile', 'Colour', 'Amount', 'Error'],
        [6, 'P-3', 'Nasir Ahmed', '1711000003', 'Red', 'lots', '"Amount" is not an amount: "lots".'],
        [7, 'P-4', 'Refused', '1711000004', 'Red', '50', 'The app refused this one.'],
    ]);

    $this->get(route('imports.errors', $batch))->assertOk()->assertDownload('patients-errors.xlsx');
    expect(Activity::query()->where('event', 'exported')->where('subject_id', $batch->id)->exists())->toBeTrue();
});

it('adds nothing twice when the same file is imported again', function () {
    $this->batches->start(($this->prepare)());
    $again = ($this->prepare)();
    $this->batches->start($again);

    expect($again->fresh()->created_count)->toBe(0)
        ->and($again->fresh()->skipped_count)->toBe(6)
        ->and(Setting::query()->where('key', 'like', 'fake.%')->count())->toBe(4);
});

it('only starts an import whose check is up to date', function () {
    $batch = ($this->prepare)();
    $this->batches->saveOptions($batch, ['date_format' => 'd/m/Y']);

    $this->batches->start($batch->fresh());
})->throws(ValidationException::class, 'Check the file first');

it('keeps finished chunks and says why when an import stops part way', function () {
    $batch = ($this->prepare)("Code,Name\nP-7,Ayesha\nP-8,Babul\nP-9,Chandra\nP-10,Dalia\nP-11,Crash\nP-12,Faruk\n");
    $this->batches->start($batch);
    $batch->refresh();

    expect($batch->status)->toBe(ImportBatchStatus::Failed)
        ->and($batch->failure)->toBe('The database went away.')
        ->and($batch->created_count)->toBe(3)    // the first chunk of three
        ->and(Setting::query()->where('key', 'like', 'fake.P-%')->count())->toBe(4);   // P-2 + three
});

describe('undo', function () {
    it('cancels what the import added, except records in use, and keeps filled-in values', function () {
        $batch = ($this->prepare)("Code,Name,Mobile\nP-2,Karima Begum,1711000002\nP-7,Ayesha,1711000007\nP-8,In use,1711000008\n");
        $this->batches->start($batch);

        $result = $this->batches->revert($batch->fresh(), 'Wrong file uploaded');

        expect($result)->toBe(['undone' => 1, 'kept' => 1, 'updated' => 1])
            ->and($batch->fresh()->status)->toBe(ImportBatchStatus::Reverted)
            ->and(Setting::query()->where('key', 'fake.P-7')->sole()->value['void'])->toBe('Wrong file uploaded')
            ->and(ImportRecord::query()->whereNotNull('kept_reason')->sole()->kept_reason)->toBe('Has visits since.')
            ->and(Setting::query()->where('key', 'fake.P-2')->sole()->value['phone'])->toBe('01711000002');
    });

    it('needs a reason and happens once', function () {
        $batch = ($this->prepare)();
        $this->batches->start($batch);

        expect(fn () => $this->batches->revert($batch->fresh(), 'no'))->toThrow(ValidationException::class, 'at least 5');
        $this->batches->revert($batch->fresh(), 'Wrong file uploaded');
        expect(fn () => $this->batches->revert($batch->fresh(), 'Wrong file again'))->toThrow(ValidationException::class, 'finished import');
    });
});

it('removes old files but keeps what the import did', function () {
    $batch = ($this->prepare)();
    $this->batches->start($batch);
    $batch->refresh();
    $files = [$batch->file_path, $batch->error_file_path];

    $this->travel(31)->days();
    $this->artisan('app:prune-import-files')->assertSuccessful();

    $batch->refresh();
    expect($batch->file_path)->toBeNull()->and($batch->error_file_path)->toBeNull()
        ->and($batch->files_removed_at)->not->toBeNull()
        ->and($batch->created_count)->toBe(3);
    Storage::disk('local')->assertMissing($files);
});

describe('the screen', function () {
    it('starts the import from the check and shows the result', function () {
        $batch = ($this->prepare)();

        Volt::test('imports.show', ['batch' => $batch])->call('go', 'check')
            ->call('check')->assertSee('Start import')
            ->call('start')
            ->assertSee('Added')->assertSee('Download the rows with errors')->assertSee('Undo this import');
    });

    it('undoes from the screen and shows what stayed', function () {
        $batch = ($this->prepare)("Code,Name\nP-7,Ayesha\nP-8,In use\n");
        $this->batches->start($batch);

        Volt::test('imports.show', ['batch' => $batch->fresh()])
            ->set('revertReason', 'no')->call('revert')->assertHasErrors('revertReason')
            ->set('revertReason', 'Wrong file uploaded')->call('revert')
            ->assertSee('This import was undone')->assertSee('One record was kept because it is in use')->assertSee('Has visits since.');
    });

    it('shows progress while the import waits or runs', function () {
        $batch = ($this->prepare)();
        $batch->forceFill(['status' => ImportBatchStatus::Running, 'processed_rows' => 4])->save();

        Volt::test('imports.show', ['batch' => $batch])->assertSee('Importing…')->assertSee('4 of 8 rows');
    });

    it('lets those who may only look download nothing', function () {
        $batch = ($this->prepare)();
        $this->batches->start($batch);
        $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());

        $this->get(route('imports.show', $batch))->assertOk()->assertSee('Added')->assertDontSee('Undo this import');
        $this->get(route('imports.errors', $batch))->assertForbidden();
    });
});
