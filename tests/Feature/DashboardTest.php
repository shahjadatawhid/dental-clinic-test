<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Closing\CloseDay;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:20');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');

    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Farhana']);
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->doctorUser->id]))->create();
    $this->reception = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Dipa']);
    $this->actingAs($this->reception);

    $appt = fn (string $at, string $name, AppointmentStatus $s = AppointmentStatus::Confirmed) => Appointment::factory()
        ->for($this->doctor)->for(Patient::factory()->state(['full_name' => $name, 'gender' => 'female', 'date_of_birth' => '1990-01-01']))
        ->at('2026-11-30 '.$at)->status($s)->create();

    $appt('17:00', 'Late Lima');                                    // expected and late
    $appt('19:00', 'Later Lubna');                                  // expected
    $this->waiting = app(CheckInAppointment::class)->handle($appt('17:30', 'Waiting Wafa'));
    $appt('10:00', 'Done Dina', AppointmentStatus::Completed);
    $appt('11:00', 'Missed Mitu', AppointmentStatus::NoShow);
});

afterEach(fn () => Carbon::setTestNow());

it('shows the front desk today\'s numbers and the money', function () {
    $patient = Patient::factory()->create();
    $drafts = app(InvoiceDrafts::class);
    $bill = $drafts->standalone($patient);
    $drafts->addItem($bill, ['description' => 'Scaling', 'unit_price' => '3000']);
    $drafts->issue($bill);
    app(RecordPayment::class)->handle($patient, ['methods' => [['method' => 'cash', 'amount' => '1000']]]);

    Volt::test('dashboard.home')
        ->assertSee('Good evening, Dipa')
        ->assertViewHas('frontDesk', ['expected' => 2, 'late' => 1, 'waiting' => 1, 'withDoctor' => 0, 'done' => 1, 'noShow' => 1])
        ->assertSee('Collected today')->assertSee('Cash ৳1,000')
        ->assertSee('Still owed by patients')->assertSee('৳2,000')->assertSee('1 unpaid bill')
        ->assertDontSee('Your patients today');
});

it('shows a doctor their own day, next patient first', function () {
    $this->actingAs($this->doctorUser);
    app(StartTreatment::class)->handle($this->waiting);

    Volt::test('dashboard.home')
        ->assertSee('Your patients today')
        ->assertSee('Waiting Wafa · F · 36y')   // with the doctor now
        ->assertSee('Open my queue')
        ->assertDontSee('Today at the front desk')
        ->assertDontSee('Collected today');
});

it('reminds billing staff when yesterday\'s money was not closed', function () {
    app(RecordPayment::class)->handle(Patient::factory()->create(), ['methods' => [['method' => 'cash', 'amount' => '500']], 'receipt_date' => '2026-11-29']);

    Volt::test('dashboard.home')->assertSee('Yesterday’s money has not been counted and closed yet.');

    app(CloseDay::class)->handle('2026-11-29', ['cash' => '500']);
    Volt::test('dashboard.home')->assertDontSee('has not been counted');
});

it('points everyone else to the menu', function () {
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());

    $this->get(route('dashboard'))->assertOk()->assertSee('Use the menu on the left');
});

// Kept from the starter kit's dashboard test.
it('sends guests to the login page', function () {
    auth()->logout();

    $this->get('/dashboard')->assertRedirect('/login');
});

it('opens for any signed-in user, even without a role', function () {
    $this->actingAs(User::factory()->create());

    $this->get('/dashboard')->assertOk();
});
