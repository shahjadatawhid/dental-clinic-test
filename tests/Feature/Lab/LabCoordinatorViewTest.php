<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Actions\Patients\MedicalRecords;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

/*
 * 🧪 M11-05: the lab coordinator sees only what is needed to match work to the right
 * person — name and patient code — and nothing else about the patient.
 */
beforeEach(function () {
    Carbon::setTestNow('2026-12-08 17:05');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->coordinator = User::factory()->withRole(RoleName::LabCoordinator)->create();
    $this->actingAs($this->coordinator);
    $lab = app(SaveLab::class)->handle(null, ['name' => 'Smile Dental Lab']);

    $doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $doctorUser->id]))->create();
    $this->patient = Patient::factory()->create([
        'full_name' => 'Nusrat Jahan', 'gender' => 'female', 'date_of_birth' => '1990-05-01', 'age_years' => null,
        'phone' => '01711000111', 'address' => 'House 9, Road 4, Dhanmondi',
    ]);
    $this->actingAs($doctorUser);
    app(MedicalRecords::class)->addAlert($this->patient, ['type' => 'allergy', 'title' => 'Penicillin', 'severity' => 'high', 'source' => 'patient']);
    $a = Appointment::factory()->for($doctor)->for($this->patient)->at('2026-12-08 17:00')->create();
    $this->visit = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;
    $this->order = app(LabOrders::class)->create($this->patient, ['lab_id' => $lab->id, 'work_type' => 'crown', 'tooth_numbers' => '36', 'shade' => 'A2'], $this->visit);

    $this->actingAs($this->coordinator);
});

afterEach(fn () => Carbon::setTestNow());

it('shows lab orders with the patient\'s name and code only', function () {
    Volt::test('lab.orders')
        ->assertSee('Nusrat Jahan')
        ->assertSee($this->patient->patient_code)
        ->assertSee('Crown · 36 · shade A2')
        ->assertDontSee('01711000111')
        ->assertDontSee('Dhanmondi')
        ->assertDontSee('36y')
        ->assertDontSee('Penicillin');
});

it('finds patients by name or code, never by phone, and shows no more than that', function () {
    Volt::test('patients.index')
        ->set('search', 'nusrat')
        ->assertSee('Nusrat Jahan')
        ->assertSee($this->patient->patient_code)
        ->assertDontSee('01711000111')
        ->assertDontSee('· F ·')
        ->assertDontSee(route('patients.show', $this->patient), false);

    Volt::test('patients.index')->set('search', '01711000111')->assertDontSee('Nusrat Jahan');
    Volt::test('lab.order-form')->call('open')->set('patientSearch', '0171100')->assertDontSee('Nusrat Jahan');
});

it('keeps the profile and every clinical or money page closed', function () {
    foreach ([
        route('patients.show', $this->patient),
        route('patients.edit', $this->patient),
        route('visits.show', $this->visit),
        route('billing.invoices'),
        route('billing.dues'),
        route('reports.follow-ups'),
        route('appointments.calendar'),
        route('expenses.vouchers'),
        route('lab.bills'),
        route('admin.audit.index'),
    ] as $url) {
        $this->get($url)->assertForbidden();
    }
});

it('shows no lab costs', function () {
    app(LabOrders::class)->send($this->order);

    Volt::test('lab.orders')->assertDontSee('Lab charge');
});

it('still lets the coordinator do the lab work', function () {
    $this->get(route('lab.orders'))->assertOk();
    $this->get(route('lab.labs'))->assertOk();

    expect(app(LabOrders::class)->send($this->order)->status->value)->toBe('sent');
});

it('shows full details to staff who may see patients', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    Volt::test('patients.index')->set('search', '01711000111')->assertSee('Nusrat Jahan')->assertSee('01711000111');
});
