<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\RegisterWalkIn;
use App\Actions\Appointments\UndoCheckIn;
use App\Actions\Schedules\SaveDoctorSchedule;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

const Q_DAY = '2026-11-30'; // Monday; Dr. Farhana works 10:00–20:00

beforeEach(function () {
    Carbon::setTestNow(Q_DAY.' 10:05');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create();
    app(SaveDoctorSchedule::class)->handle($this->doctor, '2026-11-01', [['weekday' => CarbonInterface::MONDAY, 'start_time' => '10:00', 'end_time' => '20:00']]);
    $this->type = AppointmentType::factory()->create(['default_minutes' => 30, 'sort_order' => 1]);
    $this->checkIn = app(CheckInAppointment::class);
});

afterEach(fn () => Carbon::setTestNow());

function booked(string $at, array $attrs = [], AppointmentStatus $status = AppointmentStatus::Confirmed): Appointment
{
    return Appointment::factory()->for(test()->doctor)->at(Q_DAY.' '.$at)->status($status)
        ->create(['appointment_type_id' => test()->type->id, ...$attrs]);
}

describe('checking in', function () {
    it('gives today\'s next queue number, starting again tomorrow', function () {
        $first = $this->checkIn->handle(booked('10:00'));
        $second = $this->checkIn->handle(booked('11:00'));

        expect([$first->queue_no, $second->queue_no])->toBe([1, 2])
            ->and($first->status)->toBe(AppointmentStatus::Arrived)
            ->and($first->checked_in_at->format('H:i'))->toBe('10:05')
            ->and(Activity::where('event', 'checked_in')->count())->toBe(2);

        Carbon::setTestNow('2026-12-01 09:00');
        $tomorrow = Appointment::factory()->for($this->doctor)->at('2026-12-01 09:30')->create(['appointment_type_id' => $this->type->id]);
        expect($this->checkIn->handle($tomorrow)->queue_no)->toBe(1);
    });

    it('confirms a requested booking when the patient turns up', function () {
        expect($this->checkIn->handle(booked('10:30', status: AppointmentStatus::Requested))->status)->toBe(AppointmentStatus::Arrived);
    });

    it('needs a patient record for a phone request, and links it', function () {
        $request = booked('10:30', ['patient_id' => null, 'requested_name' => 'Caller', 'requested_phone' => '01711000000'], AppointmentStatus::Requested);

        expect(fn () => $this->checkIn->handle($request))->toThrow(ValidationException::class, 'Register or choose the patient');

        $patient = Patient::factory()->create();
        expect($this->checkIn->handle($request, $patient->id)->patient_id)->toBe($patient->id);
    });

    it('only checks in today\'s appointments that are still expected', function () {
        $tomorrow = Appointment::factory()->for($this->doctor)->at('2026-12-01 10:00')->create();
        expect(fn () => $this->checkIn->handle($tomorrow))->toThrow(ValidationException::class, 'Only today');

        expect(fn () => $this->checkIn->handle(booked('10:00', status: AppointmentStatus::Completed)))->toThrow(ValidationException::class);
    });

    it('can be undone without ever reusing the number', function () {
        $a = $this->checkIn->handle(booked('10:00'));
        $this->checkIn->handle(booked('10:30'));

        app(UndoCheckIn::class)->handle($a);
        expect($a->fresh()->status)->toBe(AppointmentStatus::Confirmed)
            ->and($a->fresh()->checked_in_at)->toBeNull()
            ->and($this->checkIn->handle(booked('11:00'))->queue_no)->toBe(3)
            ->and($this->checkIn->handle($a->fresh())->queue_no)->toBe(4);
    });
});

describe('walk-ins', function () {
    it('books from now and checks in a registered patient', function () {
        $patient = Patient::factory()->create();

        $a = app(RegisterWalkIn::class)->handle(['patient_id' => $patient->id, 'doctor_id' => $this->doctor->id, 'appointment_type_id' => $this->type->id]);

        expect($a->starts_at->format('H:i'))->toBe('10:05')
            ->and($a->source)->toBe(AppointmentSource::WalkIn)
            ->and($a->status)->toBe(AppointmentStatus::Arrived)
            ->and($a->queue_no)->toBe(1);
    });

    it('waits for the doctor\'s next free time when they are busy now', function () {
        booked('10:00'); // doctor busy until 10:30
        booked('10:30');

        $a = app(RegisterWalkIn::class)->handle(['patient_id' => Patient::factory()->create()->id, 'doctor_id' => $this->doctor->id, 'appointment_type_id' => $this->type->id]);

        expect($a->starts_at->format('H:i'))->toBe('11:00')
            ->and($a->status)->toBe(AppointmentStatus::Arrived)
            ->and($a->queue_no)->toBe(1);
    });

    it('registers a new patient on the way, and keeps nothing if the doctor has no time left today', function () {
        $input = ['new_patient' => ['full_name' => 'Rahim Uddin', 'phone' => '01811000000'], 'doctor_id' => $this->doctor->id, 'appointment_type_id' => $this->type->id];

        Carbon::setTestNow(Q_DAY.' 19:05');
        booked('19:00');
        booked('19:30'); // busy until 20:00, when the doctor stops
        $before = Patient::count();
        expect(fn () => app(RegisterWalkIn::class)->handle($input))->toThrow(ValidationException::class, 'no free time left today');
        expect(Patient::count())->toBe($before);

        Carbon::setTestNow(Q_DAY.' 10:31');
        $a = app(RegisterWalkIn::class)->handle($input);
        expect($a->patient->full_name)->toBe('Rahim Uddin');
    });
});

describe('the queue page', function () {
    it('shows who is expected, waiting, with the doctor and done', function () {
        booked('10:00', ['patient_id' => Patient::factory()->create(['full_name' => 'Late Lateef'])->id]);
        booked('12:00', ['patient_id' => Patient::factory()->create(['full_name' => 'Later Lima'])->id]);
        $this->checkIn->handle(booked('10:30', ['patient_id' => Patient::factory()->create(['full_name' => 'Waiting Wasim'])->id]));
        booked('09:00', ['patient_id' => Patient::factory()->create(['full_name' => 'With Doctor'])->id], AppointmentStatus::InTreatment);
        booked('08:00', status: AppointmentStatus::Completed);
        Appointment::factory()->for($this->doctor)->at('2026-12-01 10:00')->create(['patient_id' => Patient::factory()->create(['full_name' => 'Tomorrow Tania'])->id]);

        $this->get(route('appointments.queue'))
            ->assertOk()
            ->assertSeeInOrder(['Waiting', 'Waiting Wasim', 'Expected today', 'late', 'Late Lateef', 'Later Lima', 'With the doctor', 'With Doctor'])
            ->assertSee('Completed: 1')
            ->assertDontSee('Tomorrow Tania');
    });

    it('checks a patient in with a button and shows the number', function () {
        $a = booked('10:00', ['patient_id' => Patient::factory()->create(['full_name' => 'Nusrat Jahan'])->id]);

        Volt::test('appointments.queue')->call('checkIn', $a->id)->assertSee('Nusrat Jahan checked in — queue no. 1');
    });

    it('registers a phone caller and checks them in', function () {
        $a = booked('10:00', ['patient_id' => null, 'requested_name' => 'Caller Person', 'requested_phone' => '01711000000'], AppointmentStatus::Requested);

        Volt::test('appointments.queue')
            ->assertSee('Register &amp; check in', false)
            ->call('registerAndCheckIn', $a->id)
            ->assertSee('Caller Person registered as');

        expect($a->fresh()->patient->phone)->toBe('01711000000')
            ->and($a->fresh()->status)->toBe(AppointmentStatus::Arrived);
    });

    it('shows an action\'s error instead of failing', function () {
        $a = booked('10:00', status: AppointmentStatus::Completed);

        Volt::test('appointments.queue')->call('checkIn', $a->id)->assertHasErrors('queue');
    });

    it('marks a late patient as no-show', function () {
        $a = booked('10:00');

        Volt::test('appointments.queue')->call('noShow', $a->id)->assertHasNoErrors();
        expect($a->fresh()->status)->toBe(AppointmentStatus::NoShow);
    });

    it('checks in a walk-in from the modal, asking first outside working hours', function () {
        $patient = Patient::factory()->create(['full_name' => 'Walk Inn']);
        Carbon::setTestNow(Q_DAY.' 20:10'); // after hours

        Volt::test('appointments.queue')
            ->call('openWalkIn')
            ->set('walkIn.patient_id', $patient->id)
            ->set('walkIn.doctor_id', $this->doctor->id)
            ->call('saveWalkIn')
            ->assertSee('Book anyway?')
            ->call('walkInAnyway')
            ->assertHasNoErrors()
            ->assertSee('Walk Inn checked in as a walk-in — queue no. 1');
    });

    it('is for the front desk, not for doctors', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

        $this->get(route('appointments.queue'))->assertForbidden();
    });
});
