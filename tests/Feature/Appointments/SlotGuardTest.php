<?php

use App\Actions\Appointments\SlotGuard;
use App\Actions\Appointments\SlotTaken;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Chair;
use App\Models\Doctor;
use App\Models\Room;
use App\Models\Staff;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-11-29 09:00');
    $this->guard = app(SlotGuard::class);
    $this->doctor = Doctor::factory()->for(Staff::factory()->state(['full_name' => 'Dr. Farhana Islam']))->create();
    $this->chair = Chair::factory()->for(Room::factory()->state(['name' => 'Room 1']))->create(['name' => 'Chair A']);

    // Booked: Dr. Farhana in Chair A, 10:00–10:30
    $this->booked = Appointment::factory()->for($this->doctor)->at('2026-11-29 10:00', 30)->create(['chair_id' => $this->chair->id]);
});

afterEach(fn () => Carbon::setTestNow());

/** Try to claim a slot inside a transaction; returns the error message, or null if free. */
function claim(?int $doctorId, ?int $chairId, string $from, string $to, ?int $ignore = null): ?string
{
    try {
        DB::transaction(fn () => test()->guard->claim(
            $doctorId ?? Doctor::factory()->create()->id,
            $chairId,
            Carbon::parse("2026-11-29 {$from}"),
            Carbon::parse("2026-11-29 {$to}"),
            $ignore,
        ));
    } catch (ValidationException $e) {
        return collect($e->errors())->flatten()->first();
    }

    return null;
}

it('refuses a time that overlaps the doctor\'s booking, naming the clash', function () {
    expect(claim($this->doctor->id, null, '10:15', '10:45'))->toBe('Dr. Farhana Islam is already booked 10:00–10:30.')
        ->and(claim($this->doctor->id, null, '09:30', '11:00'))->not->toBeNull();
});

it('refuses another doctor in the same chair at the same time', function () {
    expect(claim(null, $this->chair->id, '10:20', '10:40'))->toBe('Room 1 · Chair A is already in use 10:00–10:30.');
});

it('allows back-to-back bookings and other doctors in other chairs', function () {
    $otherChair = Chair::factory()->create();

    expect(claim($this->doctor->id, $this->chair->id, '10:30', '11:00'))->toBeNull()
        ->and(claim($this->doctor->id, $this->chair->id, '09:30', '10:00'))->toBeNull()
        ->and(claim(null, $otherChair->id, '10:00', '10:30'))->toBeNull()
        ->and(claim(null, null, '10:00', '10:30'))->toBeNull();
});

it('treats a cancelled or no-show booking as free', function (AppointmentStatus $status) {
    $this->booked->forceFill(['status' => $status])->save();

    expect(claim($this->doctor->id, $this->chair->id, '10:00', '10:30'))->toBeNull();
})->with([AppointmentStatus::Cancelled, AppointmentStatus::NoShow]);

it('lets an appointment be moved within its own time', function () {
    expect(claim($this->doctor->id, $this->chair->id, '10:15', '10:45', $this->booked->id))->toBeNull();
});

it('gives the clashing appointment to the caller', function () {
    try {
        DB::transaction(fn () => $this->guard->claim($this->doctor->id, null, Carbon::parse('2026-11-29 10:00'), Carbon::parse('2026-11-29 10:15')));
    } catch (SlotTaken $e) {
        expect($e->clash->is($this->booked))->toBeTrue();

        return;
    }
    $this->fail('Expected SlotTaken');
});

it('refuses an end time that is not after the start', function () {
    expect(claim($this->doctor->id, null, '11:00', '11:00'))->toBe('The appointment must end after it starts.');
});

// "Must run inside a transaction" is tested in tests/Concurrency (no wrapping test transaction there).
