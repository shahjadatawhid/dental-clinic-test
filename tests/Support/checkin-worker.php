<?php

/*
 * Helper for tests/Concurrency: checks one appointment in from its own PHP process,
 * starting at <go-at>, and prints the queue number it got.
 *
 *   php tests/Support/checkin-worker.php <appointment_id> <go-at>
 */

use App\Actions\Appointments\CheckInAppointment;
use App\Models\Appointment;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $id, $goAt] = $argv;

DB::connection()->getPdo();
while (microtime(true) < (float) $goAt) {
    usleep(500);
}

try {
    echo $app->make(CheckInAppointment::class)->handle(Appointment::findOrFail((int) $id))->queue_no, PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
