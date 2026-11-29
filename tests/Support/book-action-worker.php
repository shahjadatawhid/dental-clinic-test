<?php

/*
 * Helper for tests/Concurrency: books through the real BookAppointment action in its own
 * PHP process. Waits until <go-at> so all workers start together, then prints
 * "booked <id>" or "refused <field>".
 *
 *   php tests/Support/book-action-worker.php <doctor_id> <patient_id> <type_id> "<starts_at>" <go-at>
 */

use App\Actions\Appointments\BookAppointment;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $doctorId, $patientId, $typeId, $startsAt, $goAt] = $argv;

DB::connection()->getPdo();
while (microtime(true) < (float) $goAt) {
    usleep(500);
}

try {
    $appointment = $app->make(BookAppointment::class)->handle([
        'patient_id' => (int) $patientId,
        'doctor_id' => (int) $doctorId,
        'appointment_type_id' => (int) $typeId,
        'starts_at' => $startsAt,
        'outside_hours_ok' => true, // the test doctors have no routine
    ]);
    echo "booked {$appointment->id}", PHP_EOL;
} catch (ValidationException $e) {
    echo 'refused '.array_key_first($e->errors()), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
