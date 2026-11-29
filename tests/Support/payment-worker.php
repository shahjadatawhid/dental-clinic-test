<?php

/*
 * Helper for tests/Concurrency: one desk taking a cash payment for a patient (no bill
 * chosen: oldest-first), starting at <go-at>. Prints the voucher number.
 *
 *   php tests/Support/payment-worker.php <patient_id> <amount> <go-at>
 */

use App\Actions\Billing\RecordPayment;
use App\Models\Patient;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $patientId, $amount, $goAt] = $argv;

DB::connection()->getPdo();
while (microtime(true) < (float) $goAt) {
    usleep(500);
}

try {
    $receipt = $app->make(RecordPayment::class)->handle(Patient::findOrFail((int) $patientId), [
        'methods' => [['method' => 'cash', 'amount' => $amount]],
    ]);
    echo $receipt->voucher_no, PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
