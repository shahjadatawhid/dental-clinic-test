<?php

/*
 * Helper for tests/Concurrency: one receptionist trying to book one slot, in its own
 * PHP process. Waits until <go-at> (unix time, float) so all workers start together,
 * then prints "booked <id>" or "taken".
 *
 *   php tests/Support/booking-worker.php <doctor_id> <chair_id|-> <patient_id> <type_id> "<starts_at>" <minutes> <go-at>
 */

use App\Actions\Appointments\SlotGuard;
use App\Actions\Appointments\SlotTaken;
use App\Models\Appointment;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $doctorId, $chairId, $patientId, $typeId, $startsAt, $minutes, $goAt] = $argv;
$start = Carbon::parse($startsAt);
$end = $start->copy()->addMinutes((int) $minutes);
$chairId = $chairId === '-' ? null : (int) $chairId;

DB::connection()->getPdo(); // connect before the start line, so all workers race fairly
while (microtime(true) < (float) $goAt) {
    usleep(500);
}

try {
    $id = DB::transaction(function () use ($app, $doctorId, $chairId, $patientId, $typeId, $start, $end) {
        $app->make(SlotGuard::class)->claim((int) $doctorId, $chairId, $start, $end);
        usleep(random_int(5000, 20000)); // a real save takes a moment; others must wait, not slip in

        return Appointment::create([
            'doctor_id' => $doctorId, 'chair_id' => $chairId, 'patient_id' => $patientId,
            'appointment_type_id' => $typeId, 'starts_at' => $start, 'ends_at' => $end,
        ])->id;
    });
    echo "booked {$id}", PHP_EOL;
} catch (SlotTaken) {
    echo 'taken', PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
