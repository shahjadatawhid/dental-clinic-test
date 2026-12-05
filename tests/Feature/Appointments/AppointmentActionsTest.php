<?php

use App\Actions\Appointments\BookAppointment;
use App\Actions\Appointments\CancelAppointment;
use App\Actions\Appointments\MarkNoShow;
use App\Actions\Appointments\RescheduleAppointment;
use App\Actions\Appointments\SlotTaken;
use App\Actions\Schedules\SaveDoctorSchedule;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Chair;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

const MON = '2026-11-30'; // Monday; the doctor works 17:00–21:00

beforeEach(function () {
    Carbon::setTestNow(MON.' 09:00');
    $this->actingAs($this->user = User::factory()->create());

    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create();
    $this->other = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create();
    foreach ([$this->doctor, $this->other] as $d) {
        app(SaveDoctorSchedule::class)->handle($d, '2026-11-01', [
            ['weekday' => CarbonInterface::MONDAY, 'start_time' => '17:00', 'end_time' => '21:00'],
        ]);
    }
    $this->type = AppointmentType::factory()->create(['default_minutes' => 30]);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);

    $this->book = fn (array $input = []) => app(BookAppointment::class)->handle([
        'patient_id' => $this->patient->id,
        'doctor_id' => $this->doctor->id,
        'appointment_type_id' => $this->type->id,
        'starts_at' => MON.' 17:00',
        ...$input,
    ]);
});

afterEach(fn () => Carbon::setTestNow());

/** The validation errors a call throws, keyed by field. */
function errorsOf(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_map(fn ($m) => $m[0], $e->errors());
    }

    return [];
}

describe('booking', function () {
    it('books a confirmed appointment for the type\'s usual length', function () {
        $a = ($this->book)(['reason' => 'Toothache']);

        expect($a->status)->toBe(AppointmentStatus::Confirmed)
            ->and($a->starts_at->format('H:i'))->toBe('17:00')
            ->and($a->ends_at->format('H:i'))->toBe('17:30')
            ->and($a->source)->toBe(AppointmentSource::Phone)
            ->and($a->chair_id)->toBeNull() // no chairs set up
            ->and($a->created_by)->toBe($this->user->id);
    });

    it('can take a longer or shorter time than usual', function () {
        expect(($this->book)(['minutes' => 60])->ends_at->format('H:i'))->toBe('18:00');
    });

    it('takes a phone request from someone not registered yet', function () {
        $a = ($this->book)(['patient_id' => null, 'requested_name' => ' Rahim  Uddin ', 'requested_phone' => '+880 1711-000000', 'status' => 'requested']);

        expect($a->patient_id)->toBeNull()
            ->and($a->requested_name)->toBe('Rahim Uddin')
            ->and($a->requested_phone)->toBe('01711000000')
            ->and($a->status)->toBe(AppointmentStatus::Requested);
    });

    it('needs a patient or a caller\'s name and phone', function () {
        expect(errorsOf(fn () => ($this->book)(['patient_id' => null])))
            ->toHaveKeys(['requested_name', 'requested_phone']);
    });

    it('puts the patient in a free chair', function () {
        $first = Chair::factory()->create(['sort_order' => 1]);
        $second = Chair::factory()->create(['sort_order' => 2]);
        Appointment::factory()->for($this->other)->at(MON.' 17:00')->create(['chair_id' => $first->id]);

        expect(($this->book)()->chair_id)->toBe($second->id);
    });

    it('refuses when every chair is taken', function () {
        $only = Chair::factory()->create();
        Appointment::factory()->for($this->other)->at(MON.' 17:00')->create(['chair_id' => $only->id]);

        expect(errorsOf(fn () => ($this->book)()))->toBe(['chair_id' => 'No chair is free at this time.']);
    });

    it('refuses a doctor who is already booked', function () {
        ($this->book)();

        $call = fn () => ($this->book)(['patient_id' => Patient::factory()->create()->id, 'starts_at' => MON.' 17:15']);
        expect($call)->toThrow(SlotTaken::class, 'Dr. Farhana Islam is already booked 17:00–17:30.');
    });

    it('refuses to book the same patient twice at once, even with another doctor', function () {
        ($this->book)();

        expect(errorsOf(fn () => ($this->book)(['doctor_id' => $this->other->id, 'starts_at' => MON.' 17:15'])))
            ->toBe(['patient_id' => 'Nusrat Jahan already has an appointment 17:00–17:30 with Dr. Farhana Islam.']);
    });

    it('asks before booking outside the doctor\'s working hours', function () {
        expect(errorsOf(fn () => ($this->book)(['starts_at' => MON.' 21:00'])))
            ->toBe(['outside_hours' => 'Dr. Farhana Islam is not working at 21:00–21:30 (day off, leave, holiday or outside their hours). Book anyway?']);

        expect(($this->book)(['starts_at' => MON.' 21:00', 'outside_hours_ok' => true])->exists)->toBeTrue();
    });

    it('refuses times that have passed, allowing a few minutes of typing', function () {
        Carbon::setTestNow(MON.' 17:40');

        expect(errorsOf(fn () => ($this->book)(['starts_at' => MON.' 17:00'])))->toBe(['starts_at' => 'This time has already passed.'])
            ->and(($this->book)(['starts_at' => MON.' 17:30', 'source' => 'walk_in'])->source)->toBe(AppointmentSource::WalkIn);
    });

    it('refuses merged records, doctors not taking appointments and inactive types', function () {
        $merged = Patient::factory()->create(['patient_code' => 'FD-11-26-000009']);
        $merged->forceFill(['merged_into_id' => $this->patient->id])->save();
        $this->patient->forceFill(['patient_code' => 'FD-11-26-000001'])->save();
        $this->other->update(['is_bookable' => false]);
        $inactive = AppointmentType::factory()->inactive()->create();

        expect(errorsOf(fn () => ($this->book)(['patient_id' => $merged->id])))->toBe(['patient_id' => 'This record was merged into FD-11-26-000001. Book for that patient instead.'])
            ->and(errorsOf(fn () => ($this->book)(['doctor_id' => $this->other->id])))->toHaveKey('doctor_id')
            ->and(errorsOf(fn () => ($this->book)(['appointment_type_id' => $inactive->id])))->toHaveKey('appointment_type_id')
            ->and(Appointment::count())->toBe(0);
    });
});

describe('rescheduling', function () {
    it('moves the appointment and keeps the old time in the history', function () {
        $a = ($this->book)();

        app(RescheduleAppointment::class)->handle($a, ['starts_at' => MON.' 19:00', 'reason' => 'Patient asked']);

        $log = Activity::where('event', 'rescheduled')->sole();
        expect($a->fresh()->starts_at->format('H:i'))->toBe('19:00')
            ->and($a->fresh()->ends_at->format('H:i'))->toBe('19:30')
            ->and($log->properties['old']['starts_at'])->toBe(MON.' 17:00')
            ->and($log->properties['new']['starts_at'])->toBe(MON.' 19:00')
            ->and($log->properties['reason'])->toBe('Patient asked');
    });

    it('does not clash with its own old time', function () {
        $a = ($this->book)();

        expect(app(RescheduleAppointment::class)->handle($a, ['starts_at' => MON.' 17:15'])->starts_at->format('H:i'))->toBe('17:15');
    });

    it('refuses a time someone else already has', function () {
        $a = ($this->book)();
        ($this->book)(['patient_id' => Patient::factory()->create()->id, 'starts_at' => MON.' 18:00']);

        expect(fn () => app(RescheduleAppointment::class)->handle($a, ['starts_at' => MON.' 18:15']))->toThrow(SlotTaken::class);
    });

    it('can move to another doctor', function () {
        $a = ($this->book)();

        expect(app(RescheduleAppointment::class)->handle($a, ['starts_at' => MON.' 17:00', 'doctor_id' => $this->other->id])->doctor_id)
            ->toBe($this->other->id);
    });

    it('keeps the chair when it is still free, otherwise picks another', function () {
        $first = Chair::factory()->create(['sort_order' => 1]);
        $second = Chair::factory()->create(['sort_order' => 2]);
        $a = ($this->book)(['chair_id' => $second->id]);
        Appointment::factory()->for($this->other)->at(MON.' 20:00')->create(['chair_id' => $second->id]);

        expect(app(RescheduleAppointment::class)->handle($a, ['starts_at' => MON.' 18:00'])->chair_id)->toBe($second->id)
            ->and(app(RescheduleAppointment::class)->handle($a->fresh(), ['starts_at' => MON.' 20:00'])->chair_id)->toBe($first->id);
    });

    it('no longer moves an appointment once the patient has arrived', function () {
        $a = ($this->book)();
        $a->forceFill(['status' => AppointmentStatus::Arrived])->save();

        expect(errorsOf(fn () => app(RescheduleAppointment::class)->handle($a, ['starts_at' => MON.' 19:00'])))
            ->toBe(['starts_at' => 'A arrived appointment can no longer be moved.']);
    });
});

describe('cancelling and no-shows', function () {
    it('cancels with a reason and frees the slot', function () {
        $a = ($this->book)();

        app(CancelAppointment::class)->handle($a, 'Patient is travelling');

        expect($a->fresh()->status)->toBe(AppointmentStatus::Cancelled)
            ->and($a->fresh()->cancelled_reason)->toBe('Patient is travelling')
            ->and($a->fresh()->cancelled_at)->not->toBeNull()
            ->and(Activity::where('event', 'cancelled')->sole()->properties['reason'])->toBe('Patient is travelling')
            ->and(($this->book)(['patient_id' => Patient::factory()->create()->id])->exists)->toBeTrue();
    });

    it('needs a reason to cancel', function () {
        expect(errorsOf(fn () => app(CancelAppointment::class)->handle(($this->book)(), ' ')))->toHaveKey('cancelled_reason');
    });

    it('cannot cancel a completed appointment', function () {
        $a = ($this->book)();
        $a->forceFill(['status' => AppointmentStatus::Completed])->save();

        expect(errorsOf(fn () => app(CancelAppointment::class)->handle($a, 'Too late')))
            ->toBe(['status' => 'A completed appointment cannot be marked cancelled.']);
    });

    it('marks a no-show only once the time has started', function () {
        $a = ($this->book)();

        expect(errorsOf(fn () => app(MarkNoShow::class)->handle($a)))->toBe(['status' => 'The appointment has not started yet.']);

        Carbon::setTestNow(MON.' 17:20');
        app(MarkNoShow::class)->handle($a);

        expect($a->fresh()->status)->toBe(AppointmentStatus::NoShow)
            ->and(Activity::where('event', 'no_show')->count())->toBe(1);
    });
});
