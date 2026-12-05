<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\CompleteAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

const MQ_DAY = '2026-11-30';

beforeEach(function () {
    Carbon::setTestNow(MQ_DAY.' 17:10');
    $this->artisan('app:sync-permissions');

    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->other = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create();
    $this->type = AppointmentType::factory()->create(['name' => 'Consultation']);
});

afterEach(fn () => Carbon::setTestNow());

function arrivedFor(Doctor $doctor, string $name, string $at): Appointment
{
    $a = Appointment::factory()->for($doctor)->for(Patient::factory()->state(['full_name' => $name]))
        ->at(MQ_DAY.' '.$at)->create(['appointment_type_id' => test()->type->id]);

    return app(CheckInAppointment::class)->handle($a);
}

describe('starting and finishing', function () {
    it('calls a waiting patient in and finishes them', function () {
        $a = arrivedFor($this->doctor, 'Nusrat Jahan', '17:00');

        app(StartTreatment::class)->handle($a);
        expect($a->fresh()->status)->toBe(AppointmentStatus::InTreatment)
            ->and($a->fresh()->started_at->format('H:i'))->toBe('17:10');

        Carbon::setTestNow(MQ_DAY.' 17:35');
        app(CompleteAppointment::class)->handle($a);
        expect($a->fresh()->status)->toBe(AppointmentStatus::Completed)
            ->and(Activity::where('event', 'completed')->sole()->properties['minutes_with_doctor'])->toBe(25);
    });

    it('lets a doctor see one patient at a time', function () {
        $first = arrivedFor($this->doctor, 'First Patient', '17:00');
        $second = arrivedFor($this->doctor, 'Second Patient', '17:15');
        app(StartTreatment::class)->handle($first);

        expect(fn () => app(StartTreatment::class)->handle($second))->toThrow(ValidationException::class, 'Finish First Patient first.');

        // Another doctor is not held up.
        expect(app(StartTreatment::class)->handle(arrivedFor($this->other, 'Other Patient', '17:00'))->status)->toBe(AppointmentStatus::InTreatment);
    });

    it('only starts patients who have checked in, and only finishes those in treatment', function () {
        $notArrived = Appointment::factory()->for($this->doctor)->at(MQ_DAY.' 18:00')->create();

        expect(fn () => app(StartTreatment::class)->handle($notArrived))->toThrow(ValidationException::class)
            ->and(fn () => app(CompleteAppointment::class)->handle(arrivedFor($this->doctor, 'Waiting', '17:00')))->toThrow(ValidationException::class);
    });
});

describe('the my-queue page', function () {
    it('shows the doctor only their own day', function () {
        arrivedFor($this->doctor, 'Nusrat Jahan', '17:00');
        arrivedFor($this->other, 'Not Mine', '17:00');
        Appointment::factory()->for($this->doctor)->for(Patient::factory()->state(['full_name' => 'Later Lima']))->at(MQ_DAY.' 19:00')->create(['appointment_type_id' => $this->type->id]);
        $this->actingAs($this->doctorUser);

        $this->get(route('appointments.my-queue'))
            ->assertOk()
            ->assertSeeInOrder(['Now', 'Nobody is with you.', 'Waiting', 'Nusrat Jahan', 'Call in', 'Later today', '19:00', 'Later Lima'])
            ->assertDontSee('Not Mine');
    });

    it('calls in, shows who is with the doctor, and finishes', function () {
        $a = arrivedFor($this->doctor, 'Nusrat Jahan', '17:00');
        $this->actingAs($this->doctorUser);

        Volt::test('appointments.my-queue')
            ->call('start', $a->id)
            ->assertSee('Now with Nusrat Jahan.')
            ->assertSee(__('Done'))
            ->call('complete', $a->id)
            ->assertSee('Nusrat Jahan is done.')
            ->assertSee('1 patient seen');
    });

    it('shows the one-at-a-time rule as a message', function () {
        $first = arrivedFor($this->doctor, 'First Patient', '17:00');
        $second = arrivedFor($this->doctor, 'Second Patient', '17:15');
        $this->actingAs($this->doctorUser);

        Volt::test('appointments.my-queue')->call('start', $first->id)->call('start', $second->id)
            ->assertHasErrors('queue')->assertSee('Finish First Patient first.');
    });

    it('does not let a doctor act on another doctor\'s patient', function () {
        $theirs = arrivedFor($this->other, 'Not Mine', '17:00');
        $this->actingAs($this->doctorUser);

        Volt::test('appointments.my-queue')->call('start', $theirs->id)->assertNotFound();
    });

    it('lets front-desk staff pick a doctor', function () {
        arrivedFor($this->other, 'Kamal Patient', '17:00');
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        Volt::test('appointments.my-queue')
            ->assertSee('Choose a doctor to see their queue.')
            ->set('doctor', $this->other->id)
            ->assertSee('Kamal Patient');
    });

    it('explains an unlinked doctor login', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

        $this->get(route('appointments.my-queue'))->assertSee('not linked to a doctor profile');
    });

    it('is not for roles without appointments', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

        $this->get(route('appointments.my-queue'))->assertForbidden();
    });
});

it('shows the queue number of the patient with the doctor', function () {
    $a = arrivedFor($this->doctor, 'Nusrat Jahan', '17:00');
    $this->actingAs($this->doctorUser);

    Volt::test('appointments.my-queue')->call('start', $a->id)->assertSee('#1');
});
