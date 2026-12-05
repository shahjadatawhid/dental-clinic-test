<?php

use App\Actions\Imports\ImportBatches;
use App\Imports\ValueParser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Imports\DemoClinics;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * M14-10: a clinic with a few years of records must be able to import them in one sitting.
 * A made-up clinic with 3,000 patients and a year of daily income goes through check and
 * import; each step must finish well within a minute on an ordinary PC.
 */

const IMPORT_SPEED_PATIENTS = 3000;
const IMPORT_SPEED_DAYS = 365;
const IMPORT_SPEED_LIMIT_S = 60;

it('imports 3,000 patients and a year of daily income in reasonable time', function () {
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $user = User::factory()->create();
    $user->givePermissionTo(['imports.run', 'patients.create', 'staff.manage', 'invoices.opening_balance']);
    $this->actingAs($user);
    $dir = sys_get_temp_dir().'/import-speed-'.uniqid();
    mkdir($dir);
    $m = DemoClinics::smileCare($dir, IMPORT_SPEED_PATIENTS, IMPORT_SPEED_DAYS);
    $batches = app(ImportBatches::class);

    $timed = function (string $importer, int $sheet, int $header = 1, array $columns = [], array $values = []) use ($batches, $m): array {
        $batch = $batches->upload($importer, new UploadedFile($m['file'], 'records.xlsx', null, null, true));
        $batches->chooseSheet($batch, $sheet, $header);
        $batches->saveMapping($batch->fresh(), array_replace($batch->fresh()->mapping ?? [], $columns));
        $batches->saveValueMap($batch->fresh(), $values);
        $start = microtime(true);
        $batches->preview($batch->fresh());
        $checked = microtime(true) - $start;
        $batches->start($batch->fresh());

        return [$batch->fresh(), $checked, microtime(true) - $start - $checked];
    };

    $timed('doctors', $m['sheets']['Doctors']);
    [$patients, $checkP, $runP] = $timed('patients', $m['sheets']['Patient List'], 3);
    [$income, $checkI, $runI] = $timed('income-history', $m['sheets']['Daily Register'], 1, [5 => '', 6 => ''], ['doctor_id' => ['clinic' => ValueParser::NONE]]);

    fwrite(STDERR, sprintf("\n  patients: %d rows, check %.1fs, import %.1fs\n  income:   %d rows, check %.1fs, import %.1fs\n",
        $patients->processed_rows, $checkP, $runP, $income->processed_rows, $checkI, $runI));

    expect($patients->created_count)->toBe(IMPORT_SPEED_PATIENTS)
        ->and($income->failed_count)->toBe(0)
        ->and(max($checkP, $runP, $checkI, $runI))->toBeLessThan(IMPORT_SPEED_LIMIT_S);
});
