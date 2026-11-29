<?php

/*
 * M04 acceptance: several receptionists (separate PHP processes) book at the same
 * moment → no doctor or chair is ever double-booked; the others get "slot taken".
 *
 * No RefreshDatabase here (workers can't see an open test transaction), so the test
 * creates committed rows and removes everything it made afterwards.
 */

use App\Actions\Appointments\SlotGuard;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Chair;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Room;
use App\Models\Staff;
use Illuminate\Process\Pool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

uses(TestCase::class);

const BOOKING_DAY = '2031-03-10'; // far away from any real data

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    $this->activityBefore = (int) Activity::max('id');

    $this->doctors = Doctor::factory()->count(6)->create();
    $this->chair = Chair::factory()->create();
    $this->patient = Patient::factory()->create();
    $this->type = AppointmentType::factory()->create();
});

afterEach(function () {
    $doctorIds = $this->doctors->pluck('id');
    Appointment::whereIn('doctor_id', $doctorIds)->delete();
    $staffIds = Doctor::whereIn('id', $doctorIds)->pluck('staff_id');
    Doctor::whereIn('id', $doctorIds)->delete();
    Staff::whereIn('id', $staffIds)->delete();
    $roomId = $this->chair->room_id;
    $this->chair->delete();
    Room::whereKey($roomId)->delete();
    $this->patient->delete();
    $this->type->delete();
    Activity::where('id', '>', $this->activityBefore)->delete();
});

/**
 * Start one worker per booking attempt, all released at the same instant.
 *
 * @param  list<array{doctor: int, chair: int|null, at: string, minutes: int}>  $attempts
 * @return list<string> each worker's answer: "booked <id>" or "taken"
 */
function race(array $attempts, int $patientId, int $typeId): array
{
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => config('database.default'),
        'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
    ];
    $goAt = (string) (microtime(true) + 3); // time for every process to boot

    $results = Process::pool(function (Pool $pool) use ($attempts, $patientId, $typeId, $env, $goAt) {
        foreach ($attempts as $a) {
            $pool->path(base_path())->env($env)->timeout(120)->command([
                PHP_BINARY, 'tests/Support/booking-worker.php',
                (string) $a['doctor'], $a['chair'] === null ? '-' : (string) $a['chair'],
                (string) $patientId, (string) $typeId,
                BOOKING_DAY.' '.$a['at'], (string) $a['minutes'], $goAt,
            ]);
        }
    })->start()->wait();

    $answers = [];
    foreach ($results->collect() as $result) {
        expect($result->successful())->toBeTrue($result->errorOutput());
        $answers[] = trim($result->output());
    }

    return $answers;
}

/** No two slot-holding appointments of the same doctor, or in the same chair, overlap. */
function assertNoDoubleBooking(): void
{
    $booked = Appointment::holdingSlot()->where('starts_at', 'like', BOOKING_DAY.'%')->orderBy('starts_at')->get();

    foreach ($booked as $a) {
        foreach ($booked as $b) {
            if ($a->id >= $b->id) {
                continue;
            }
            $overlap = $a->starts_at < $b->ends_at && $b->starts_at < $a->ends_at;
            $shared = $a->doctor_id === $b->doctor_id || ($a->chair_id !== null && $a->chair_id === $b->chair_id);
            expect($overlap && $shared)->toBeFalse("Appointments {$a->id} and {$b->id} overlap");
        }
    }
}

it('lets only one of six receptionists book the same doctor at the same time', function () {
    $doctor = $this->doctors->first()->id;
    $answers = race(array_fill(0, 6, ['doctor' => $doctor, 'chair' => null, 'at' => '10:00', 'minutes' => 30]), $this->patient->id, $this->type->id);

    expect(collect($answers)->filter(fn ($a) => str_starts_with($a, 'booked')))->toHaveCount(1)
        ->and(collect($answers)->filter(fn ($a) => $a === 'taken'))->toHaveCount(5)
        ->and(Appointment::where('doctor_id', $doctor)->count())->toBe(1);
})->group('concurrency');

it('lets only one of six doctors take the same chair at the same time', function () {
    $attempts = $this->doctors->map(fn (Doctor $d) => ['doctor' => $d->id, 'chair' => $this->chair->id, 'at' => '11:00', 'minutes' => 30])->all();

    $answers = race($attempts, $this->patient->id, $this->type->id);

    expect(collect($answers)->filter(fn ($a) => str_starts_with($a, 'booked')))->toHaveCount(1)
        ->and(Appointment::where('chair_id', $this->chair->id)->count())->toBe(1);
})->group('concurrency');

it('never lets partly overlapping bookings both through', function () {
    $doctor = $this->doctors->first()->id;
    // 10:00, 10:10, 10:20 … each 30 minutes long: many overlap their neighbours.
    $attempts = collect(range(0, 5))->map(fn ($i) => [
        'doctor' => $doctor, 'chair' => $this->chair->id, 'at' => sprintf('10:%02d', $i * 10), 'minutes' => 30,
    ])->all();

    $answers = race($attempts, $this->patient->id, $this->type->id);

    expect(collect($answers)->filter(fn ($a) => str_starts_with($a, 'booked')))->not->toBeEmpty();
    assertNoDoubleBooking();
})->group('concurrency');

it('books every slot when the times do not clash', function () {
    $doctor = $this->doctors->first()->id;
    $attempts = collect(['09:00', '09:30', '10:00', '10:30'])->map(fn ($at) => ['doctor' => $doctor, 'chair' => null, 'at' => $at, 'minutes' => 30])->all();

    $answers = race($attempts, $this->patient->id, $this->type->id);

    expect(collect($answers)->every(fn ($a) => str_starts_with($a, 'booked')))->toBeTrue()
        ->and(Appointment::where('doctor_id', $doctor)->count())->toBe(4);
})->group('concurrency');

it('never books one patient with two doctors at the same time', function () {
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => config('database.default'),
        'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
    ];
    $this->chair->update(['is_active' => false]); // no chairs in play: only the patient can clash
    $goAt = (string) (microtime(true) + 3);

    $results = Process::pool(function (Pool $pool) use ($env, $goAt) {
        foreach ($this->doctors as $doctor) { // six desks, six doctors, one patient
            $pool->path(base_path())->env($env)->timeout(120)->command([
                PHP_BINARY, 'tests/Support/book-action-worker.php',
                (string) $doctor->id, (string) $this->patient->id, (string) $this->type->id, BOOKING_DAY.' 15:00', $goAt,
            ]);
        }
    })->start()->wait();

    $answers = collect($results->collect())->map(function ($r) {
        expect($r->successful())->toBeTrue($r->errorOutput());

        return trim($r->output());
    });

    expect($answers->filter(fn ($a) => str_starts_with($a, 'booked')))->toHaveCount(1)
        ->and($answers->filter(fn ($a) => $a === 'refused patient_id'))->toHaveCount(5)
        ->and(Appointment::where('patient_id', $this->patient->id)->count())->toBe(1);
})->group('concurrency');

it('books unrelated patients with different doctors at the same time without deadlocks', function () {
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => config('database.default'),
        'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
    ];
    $this->chair->update(['is_active' => false]);
    $patients = Patient::factory()->count(6)->create();
    $goAt = (string) (microtime(true) + 3);

    $results = Process::pool(function (Pool $pool) use ($env, $goAt, $patients) {
        foreach ($this->doctors->values() as $i => $doctor) {
            $pool->path(base_path())->env($env)->timeout(120)->command([
                PHP_BINARY, 'tests/Support/book-action-worker.php',
                (string) $doctor->id, (string) $patients[$i]->id, (string) $this->type->id, BOOKING_DAY.' 16:00', $goAt,
            ]);
        }
    })->start()->wait();

    try {
        foreach ($results->collect() as $r) {
            expect($r->successful())->toBeTrue($r->errorOutput())
                ->and(trim($r->output()))->toStartWith('booked');
        }
    } finally {
        Appointment::whereIn('patient_id', $patients->pluck('id'))->delete();
        Patient::whereIn('id', $patients->pluck('id'))->delete();
    }
})->group('concurrency');

it('refuses to check a slot outside the saving transaction', function () {
    expect(DB::transactionLevel())->toBe(0);

    app(SlotGuard::class)->claim($this->doctors->first()->id, null, Carbon::parse(BOOKING_DAY.' 12:00'), Carbon::parse(BOOKING_DAY.' 12:30'));
})->throws(LogicException::class);
