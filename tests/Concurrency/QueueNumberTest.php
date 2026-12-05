<?php

/*
 * M04 acceptance: "Check-in assigns the next queue number for the day" — also when six
 * desks check patients in at the same moment. No RefreshDatabase (see DoubleBookingTest).
 */

use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    $this->activityBefore = (int) Activity::max('id');
    $this->type = AppointmentType::factory()->create();
    $this->doctors = Doctor::factory()->count(6)->create();
    $this->appointments = $this->doctors->values()->map(fn (Doctor $d, $i) => Appointment::factory()
        ->for($d)->for(Patient::factory())
        ->at(today()->setTime(23, 0)->toDateTimeString())
        ->create(['appointment_type_id' => $this->type->id]));
});

afterEach(function () {
    $patients = $this->appointments->pluck('patient_id');
    Appointment::whereIn('id', $this->appointments->pluck('id'))->delete();
    $staff = Doctor::whereIn('id', $this->doctors->pluck('id'))->pluck('staff_id');
    Doctor::whereIn('id', $this->doctors->pluck('id'))->delete();
    Staff::whereIn('id', $staff)->delete();
    Patient::whereIn('id', $patients)->delete();
    $this->type->delete();
    Activity::where('id', '>', $this->activityBefore)->delete();
});

it('gives six simultaneous check-ins six different queue numbers', function () {
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => config('database.default'),
        'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
    ];
    $goAt = (string) (microtime(true) + 3);
    $before = (int) DB::table('queue_counters')->where('queue_date', today()->toDateString())->value('last_no');

    $results = Process::pool(function (Pool $pool) use ($env, $goAt) {
        foreach ($this->appointments as $a) {
            $pool->path(base_path())->env($env)->timeout(120)
                ->command([PHP_BINARY, 'tests/Support/checkin-worker.php', (string) $a->id, $goAt]);
        }
    })->start()->wait();

    $numbers = collect($results->collect())->map(function ($r) {
        expect($r->successful())->toBeTrue($r->errorOutput());

        return (int) trim($r->output());
    })->sort()->values()->all();

    expect($numbers)->toBe(range($before + 1, $before + 6));
})->group('concurrency');
