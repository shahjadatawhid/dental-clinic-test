<?php

use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use App\Models\WaitlistEntry;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-29 09:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->farhana = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->kamal = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create();
    $this->type = AppointmentType::factory()->create(['name' => 'Scaling']);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);

    $make = fn (Doctor $d, string $at, AppointmentStatus $s, array $extra = []) => Appointment::factory()
        ->for($d)->for($this->patient)->at($at)->status($s)->create(['appointment_type_id' => $this->type->id, ...$extra]);

    $this->next = $make($this->farhana, '2026-12-02 17:00', AppointmentStatus::Confirmed, ['reason' => 'Bleeding gums']);
    $this->later = $make($this->kamal, '2026-12-10 10:00', AppointmentStatus::Requested);
    $this->done = $make($this->farhana, '2026-11-01 17:00', AppointmentStatus::Completed);
    $this->missed = $make($this->kamal, '2026-11-10 10:00', AppointmentStatus::NoShow);
    $this->cancelled = $make($this->farhana, '2026-12-05 17:00', AppointmentStatus::Cancelled, ['cancelled_reason' => 'Travelling']);
    Appointment::factory()->for($this->farhana)->at('2026-12-02 18:00')->create(['appointment_type_id' => $this->type->id]); // someone else
});

afterEach(fn () => Carbon::setTestNow());

function tab()
{
    return Volt::test('patients.show', ['patient' => test()->patient])->set('tab', 'appointments');
}

it('lists upcoming appointments first, then the history with outcomes', function () {
    tab()
        ->assertSeeInOrder(['Upcoming', 'Wed 2 Dec 2026, 17:00', 'Bleeding gums', 'Thu 10 Dec 2026, 10:00', 'History'])
        ->assertSeeInOrder(['History', '5 Dec 2026', 'Travelling', '10 Nov 2026', '1 Nov 2026'])
        ->assertSee('Completed: 1')
        ->assertSee('No-show: 1')
        ->assertSee('Cancelled: 1');
});

it('shows only this patient\'s appointments', function () {
    tab()->assertDontSee('18:00');
});

it('mentions a waitlist entry', function () {
    WaitlistEntry::factory()->for($this->patient)->create(['doctor_id' => $this->kamal->id, 'appointment_type_id' => $this->type->id]);

    tab()->assertSee('On the waitlist')->assertSee('Dr. Kamal Hossain');
});

it('books for this patient from the profile', function () {
    tab()
        ->assertSee(__('Book appointment'))
        ->call('bookForPatient')
        ->assertDispatchedTo('appointments.book', 'open-booking', patientId: $this->patient->id);

    Volt::test('appointments.book')->call('open', patientId: $this->patient->id)
        ->assertSet('patientId', $this->patient->id)
        ->assertSee('Nusrat Jahan');
});

it('shows a doctor only the appointments with them, without booking', function () {
    $this->actingAs($this->doctorUser);

    tab()
        ->assertSee('Wed 2 Dec 2026, 17:00')
        ->assertDontSee('Thu 10 Dec 2026')
        ->assertDontSee('10 Nov 2026')
        ->assertDontSee(__('Book appointment'));
});
