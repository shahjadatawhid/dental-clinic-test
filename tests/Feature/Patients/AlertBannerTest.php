<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Patients\MedicalRecords;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 17:10');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $records = app(MedicalRecords::class);
    $records->addAlert($this->patient, ['type' => 'condition', 'title' => 'Asthma', 'severity' => 'low', 'source' => 'patient']);
    $records->addAlert($this->patient, ['type' => 'allergy', 'title' => 'Penicillin', 'severity' => 'high', 'source' => 'patient']);
    $gone = $records->addAlert($this->patient, ['type' => 'medication', 'title' => 'Warfarin', 'severity' => 'high', 'source' => 'document']);
    $records->resolveAlert($gone, 'Stopped by cardiologist');
});

afterEach(fn () => Carbon::setTestNow());

it('shows the active alerts, most serious first, and not the resolved ones', function () {
    Volt::test('patients.alert-banner', ['patientId' => $this->patient->id])
        ->assertSeeInOrder(['Allergy: Penicillin', 'Condition: Asthma'])
        ->assertDontSee('Warfarin');
});

it('shows nothing when there are no alerts', function () {
    Volt::test('patients.alert-banner', ['patientId' => Patient::factory()->create()->id])->assertDontSee('Alerts');
});

it('is on the profile and on the visit screen', function () {
    $this->get(route('patients.show', $this->patient))->assertSee('Allergy: Penicillin');

    $visit = Visit::factory()->for($this->doctor)->for($this->patient)->create();
    $this->get(route('visits.show', $visit))->assertSee('Allergy: Penicillin');
});

it('marks patients with alerts in the reception queue and the doctor\'s queue', function () {
    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-12-01 17:00')->create();
    app(CheckInAppointment::class)->handle($a);

    $this->get(route('appointments.my-queue'))->assertSee('⚠ Penicillin');

    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    $this->get(route('appointments.queue'))->assertSee('⚠ Penicillin')->assertSee('⚠ Asthma');
});

it('stays hidden from roles that may not see alerts', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

    Volt::test('patients.alert-banner', ['patientId' => $this->patient->id])->assertDontSee('Penicillin');
});
