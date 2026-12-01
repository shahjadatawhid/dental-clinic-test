<?php

use App\Actions\Imports\ImportBatches;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\ImportReconciliation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

// Income over two months: a placeholder row, a row left out by a rule, a bad date, and
// good rows — one of them imported once already by an earlier file.
const RECON_CSV = "Date,Doctor,Patient,Earnings\n"
    ."16-Jan-2024,Dr. Rahman,NO PATIENT,0\n"
    ."16-Jan-2024,Dr. Rahman,Rahim Uddin,1200\n"
    ."17-Jan-2024,Dr. Rahman,TEST ROW,999\n"
    ."31-Jan-2024,Dr. Rahman,Karima Begum,500\n"
    ."02-Feb-2024,Dr. Rahman,Nasir Ahmed,800\n"
    ."31-02-2024,Dr. Rahman,Shila Akter,300\n";

beforeEach(function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->batches = app(ImportBatches::class);
    Doctor::factory()->create()->staff->forceFill(['full_name' => 'Dr. Rahman'])->save();

    $this->import = function (string $csv): ImportBatch {
        $batch = $this->batches->upload('income-history', UploadedFile::fake()->createWithContent('income.csv', $csv));
        $this->batches->saveOptions($batch, ['skip' => [['column' => 2, 'op' => 'equals', 'value' => 'TEST ROW']]]);
        $this->batches->preview($batch->fresh());
        $this->batches->start($batch->fresh());

        return $batch->fresh();
    };
});

it('accounts for every row and splits the file\'s money by month', function () {
    ($this->import)("Date,Doctor,Patient,Earnings\n31-Jan-2024,Dr. Rahman,Karima Begum,500\n");
    $batch = ($this->import)(RECON_CSV);

    $r = app(ImportReconciliation::class)->check($batch);

    expect($r['rows'])->toMatchArray(['read' => 6, 'created' => 2, 'skipped' => 3, 'failed' => 1, 'accounted' => true, 'still_in' => 2])
        ->and($r['money']['months'])->toBe([
            ['month' => '2024-01', 'file' => '2699.00', 'left_out' => '999.00', 'errors' => '0.00', 'good' => '1700.00', 'added' => '1200.00', 'earlier' => '500.00'],
            // "31-02-2024" is not a date: its 300 counts in the month of the check, as an error.
            ['month' => '2024-02', 'file' => '800.00', 'left_out' => '0.00', 'errors' => '0.00', 'good' => '800.00', 'added' => '800.00', 'earlier' => '0.00'],
            ['month' => today()->format('Y-m'), 'file' => '300.00', 'left_out' => '0.00', 'errors' => '300.00', 'good' => '0.00', 'added' => '0.00', 'earlier' => '0.00'],
        ])
        ->and($r['money']['totals'])->toMatchArray(['file' => '3799.00', 'added' => '2000.00']);
});

it('leaves undone rows out of what was added', function () {
    $batch = ($this->import)(RECON_CSV);
    $this->batches->revert($batch, 'Wrong month');

    $r = app(ImportReconciliation::class)->check($batch->fresh());

    expect($r['rows'])->toMatchArray(['still_in' => 0, 'undone' => 3])
        ->and($r['money']['totals']['added'])->toBe('0.00');
});

it('checks only rows when the import has no money', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $batch = $this->batches->upload('labs', UploadedFile::fake()->createWithContent('labs.csv', "Lab\nPearl Lab\n"));
    $this->batches->preview($batch);
    $this->batches->start($batch->fresh());

    $r = app(ImportReconciliation::class)->check($batch->fresh());

    expect($r['rows'])->toMatchArray(['read' => 1, 'created' => 1, 'accounted' => true])
        ->and($r['money'])->toBeNull();
});

it('says when the file is no longer kept', function () {
    $batch = ($this->import)(RECON_CSV);
    $this->travel(31)->days();
    $this->artisan('app:prune-import-files');

    $r = app(ImportReconciliation::class)->check($batch->fresh());

    expect($r['file_kept'])->toBeFalse()->and($r['money'])->toBeNull()->and($r['rows']['accounted'])->toBeTrue();
});

it('shows the check on the import page, also to the owner', function () {
    $batch = ($this->import)(RECON_CSV);
    $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());

    Volt::test('imports.show', ['batch' => $batch])->call('reconcile')
        ->assertSee('All 6 rows are accounted for.')->assertSee('Already in the app')->assertSee('৳3,799');
});
