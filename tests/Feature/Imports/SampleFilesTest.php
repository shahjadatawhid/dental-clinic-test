<?php

use App\Actions\Imports\ImportBatches;
use App\Enums\RoleName;
use App\Imports\ImporterRegistry;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    // Someone who may run every import.
    $this->user = User::factory()->create();
    $this->user->givePermissionTo(['imports.view', 'imports.run', 'patients.create', 'staff.manage', 'procedures.manage', 'medicines.manage',
        'lab.update', 'expenses.create', 'inventory.manage', 'inventory.adjust', 'invoices.opening_balance']);
    $this->actingAs($this->user);
});

function sampleFor(string $key): string
{
    $response = test()->get(route('imports.sample', $key))->assertOk();

    return $response->streamedContent();
}

it('offers a sample for every import, with a column for each field', function () {
    foreach (app(ImporterRegistry::class)->all() as $key => $importer) {
        $csv = sampleFor($key);
        $lines = array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $csv))));

        expect($importer->examples())->not->toBeEmpty()
            ->and(str_getcsv($lines[0], ',', '"', ''))->toBe(array_map(fn ($f) => $f->label, $importer->fields()))
            ->and(count($lines))->toBe(1 + count($importer->examples()));
    }
});

it('maps every column of its own sample by itself', function () {
    foreach (app(ImporterRegistry::class)->all() as $key => $importer) {
        $batch = app(ImportBatches::class)->upload($key, UploadedFile::fake()->createWithContent("$key.csv", sampleFor($key)));

        expect(count($batch->mapping))->toBe(count($importer->fields()), "Not every column of the $key sample was matched");
    }
});

it('checks the simple samples without a single error', function () {
    foreach (['patients', 'doctors', 'staff', 'procedures', 'medicines', 'labs', 'payees', 'stock-items'] as $key) {
        $batch = app(ImportBatches::class)->upload($key, UploadedFile::fake()->createWithContent("$key.csv", sampleFor($key)));
        $report = app(ImportBatches::class)->preview($batch);

        expect($report['errors'])->toBe([], "The $key sample has errors")
            ->and($report['new'])->toBe(count(app(ImporterRegistry::class)->get($key)->examples()));
    }
});

it('only gives samples to those who may run that import', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());   // may not add patients

    $this->get(route('imports.sample', 'patients'))->assertForbidden();
    $this->get(route('imports.sample', 'patient-dues'))->assertOk();
});
