<?php

use App\Actions\Schedules\SaveDoctorSchedule;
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
use Livewire\Volt\Volt;

const BOOK_DAY = '2026-11-30'; // Monday; Dr. Farhana works 17:00–18:00, Dr. Kamal 17:00–19:00

beforeEach(function () {
    Carbon::setTestNow(BOOK_DAY.' 09:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    $this->farhana = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create(['default_slot_minutes' => 30]);
    $this->kamal = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create(['default_slot_minutes' => 30]);
    app(SaveDoctorSchedule::class)->handle($this->farhana, '2026-11-01', [['weekday' => CarbonInterface::MONDAY, 'start_time' => '17:00', 'end_time' => '18:00']]);
    app(SaveDoctorSchedule::class)->handle($this->kamal, '2026-11-01', [['weekday' => CarbonInterface::MONDAY, 'start_time' => '17:00', 'end_time' => '19:00']]);

    $this->type = AppointmentType::factory()->create(['name' => 'Consultation', 'default_minutes' => 30, 'sort_order' => 1]);
    $this->nusrat = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'patient_code' => 'TEST-NUSRAT', 'phone' => '01711000000']);
});

afterEach(fn () => Carbon::setTestNow());

function bookingFor(Doctor $doctor)
{
    return Volt::test('appointments.book')->call('open', doctorId: $doctor->id, date: BOOK_DAY);
}

it('shows the doctor\'s free times and books the chosen one for a found patient', function () {
    bookingFor($this->farhana)
        ->assertSee('17:00')->assertSee('17:30')
        ->set('patientSearch', 'nusrat')
        ->assertSee('TEST-NUSRAT')
        ->call('choosePatient', $this->nusrat->id)
        ->call('pickSlot', '17:30')
        ->set('reason', 'Toothache')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('appointment-saved', date: BOOK_DAY);

    $a = Appointment::sole();
    expect($a->patient_id)->toBe($this->nusrat->id)
        ->and($a->starts_at->format('H:i'))->toBe('17:30')
        ->and($a->status)->toBe(AppointmentStatus::Confirmed)
        ->and($a->reason)->toBe('Toothache');
});

it('asks for a time and a patient', function () {
    bookingFor($this->farhana)->call('save')->assertHasErrors('time')
        ->call('pickSlot', '17:00')->call('save')->assertHasErrors('patientId');

    expect(Appointment::count())->toBe(0);
});

it('registers a new patient and books in one go', function () {
    bookingFor($this->farhana)
        ->set('patientMode', 'new')->set('name', 'Rahim Uddin')->set('phone', '01811000000')->set('gender', 'male')
        ->call('pickSlot', '17:00')->call('save')->assertHasNoErrors();

    $patient = Patient::where('full_name', 'Rahim Uddin')->sole();
    expect($patient->patient_code)->toStartWith('FD-')
        ->and(Appointment::sole()->patient_id)->toBe($patient->id);
});

it('does not keep the new patient when the booking fails', function () {
    Appointment::factory()->for($this->farhana)->at(BOOK_DAY.' 17:00')->create(['appointment_type_id' => $this->type->id]);
    $before = Patient::count();

    bookingFor($this->farhana)
        ->set('patientMode', 'new')->set('name', 'Rahim Uddin')->set('phone', '01811000000')
        ->set('time', '17:00')->call('save')
        ->assertHasErrors('time');

    expect(Patient::count())->toBe($before);
});

it('takes a phone request with just a name and number', function () {
    bookingFor($this->farhana)
        ->set('patientMode', 'request')->set('name', 'Caller Person')->set('phone', '01911 000000')
        ->call('pickSlot', '17:00')->call('save')->assertHasNoErrors();

    expect(Appointment::sole())
        ->patient_id->toBeNull()
        ->requested_phone->toBe('01911000000')
        ->status->toBe(AppointmentStatus::Requested);
});

it('suggests other doctors when the chosen one is full', function () {
    Appointment::factory()->for($this->farhana)->at(BOOK_DAY.' 17:00', 60)->create(['appointment_type_id' => $this->type->id]);

    bookingFor($this->farhana)
        ->assertSee('No free time with this doctor on this day.')
        ->assertSee('Dr. Kamal Hossain')
        ->call('pickSlot', '18:00', $this->kamal->id)
        ->assertSet('doctorId', $this->kamal->id)
        ->assertSet('time', '18:00');
});

it('asks before booking outside working hours, then books on "yes"', function () {
    bookingFor($this->farhana)
        ->call('choosePatient', $this->nusrat->id)
        ->set('time', '20:00')
        ->call('save')
        ->assertSee('is not working at 20:00–20:30')
        ->assertSee('Yes, book anyway')
        ->call('bookAnyway')
        ->assertHasNoErrors();

    expect(Appointment::sole()->starts_at->format('H:i'))->toBe('20:00');
});

it('shows a slot clash as an error under the time', function () {
    Appointment::factory()->for($this->farhana)->at(BOOK_DAY.' 17:00')->create(['appointment_type_id' => $this->type->id]);

    bookingFor($this->farhana)->call('choosePatient', $this->nusrat->id)
        ->set('time', '17:15')->call('save')
        ->assertHasErrors('time');
});

it('moves an existing appointment, offering its own time too', function () {
    $a = Appointment::factory()->for($this->kamal)->for($this->nusrat)->at(BOOK_DAY.' 17:00')->create(['appointment_type_id' => $this->type->id]);

    Volt::test('appointments.book')
        ->call('open', appointmentId: $a->id)
        ->assertSee('Move appointment')
        ->assertSee('17:00') // its own slot is free for itself
        ->call('pickSlot', '18:30')
        ->set('reason', 'Patient asked')
        ->call('save')
        ->assertHasNoErrors();

    expect($a->fresh()->starts_at->format('H:i'))->toBe('18:30');
});

it('is only for those who may book', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

    Volt::test('appointments.book')->call('open', doctorId: $this->farhana->id)->assertForbidden();
});

describe('on the calendar', function () {
    it('offers "New appointment" to reception but not to doctors', function () {
        $this->get(route('appointments.calendar', ['date' => BOOK_DAY]))->assertSee("dispatch('open-booking', { date", false);

        $doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
        $this->farhana->staff->update(['user_id' => $doctorUser->id]);
        $this->actingAs($doctorUser);
        $this->get(route('appointments.calendar', ['date' => BOOK_DAY]))->assertDontSee("dispatch('open-booking', { date", false);
    });

    it('opens the booking modal to move the selected appointment', function () {
        $a = Appointment::factory()->for($this->farhana)->at(BOOK_DAY.' 17:00')->create();

        Volt::test('appointments.calendar')
            ->call('select', $a->id)
            ->assertSee(__('Move'))
            ->call('moveSelected')
            ->assertDispatchedTo('appointments.book', 'open-booking', appointmentId: $a->id);
    });

    it('jumps to the booked day after saving', function () {
        Volt::test('appointments.calendar')->dispatch('appointment-saved', date: '2026-12-05')->assertSet('date', '2026-12-05');
    });
});
