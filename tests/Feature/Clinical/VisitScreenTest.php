<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Visits\UpdateVisitNotes;
use App\Enums\RoleName;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:10');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'patient_code' => 'FD-11-26-000001', 'gender' => 'female', 'date_of_birth' => '1992-01-15']);
    $this->visit = Visit::factory()->for($this->patient)->for($this->doctor)->create(['chief_complaint' => 'Toothache']);
    $this->actingAs($this->doctorUser);
});

afterEach(fn () => Carbon::setTestNow());

it('shows who the patient is and the notes so far', function () {
    $this->get(route('visits.show', $this->visit))
        ->assertOk()
        ->assertSee('Nusrat Jahan · F · 34y')
        ->assertSee('FD-11-26-000001')
        ->assertSee('Dr. Farhana Islam')
        ->assertSee('Toothache');
});

it('lets the doctor write and save the notes, keeping every change in the audit log', function () {
    Volt::test('visits.show', ['visit' => $this->visit])
        ->set('form.chief_complaint', 'Pain in lower left tooth for 3 days')
        ->set('form.examination', 'Deep caries 36, tender on percussion')
        ->set('form.diagnosis', 'Irreversible pulpitis 36')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Saved at 17:10');

    expect($this->visit->fresh())
        ->examination->toBe('Deep caries 36, tender on percussion')
        ->diagnosis->toBe('Irreversible pulpitis 36')
        ->and(Activity::where('log_name', 'visits')->where('event', 'updated')->sole()->attribute_changes['attributes'])
        ->toHaveKeys(['chief_complaint', 'examination', 'diagnosis']);
});

it('does not change a closed visit here', function () {
    $this->visit->forceFill(['status' => VisitStatus::Closed])->save();

    expect(fn () => app(UpdateVisitNotes::class)->handle($this->visit, ['diagnosis' => 'Changed']))->toThrow(ValidationException::class);

    Volt::test('visits.show', ['visit' => $this->visit])->assertDontSee(__('Save notes'));
});

it('lists the patient\'s earlier visits', function () {
    Visit::factory()->for($this->patient)->for($this->doctor)->create(['visit_date' => '2026-10-01', 'diagnosis' => 'Gingivitis']);
    Visit::factory()->for(Patient::factory())->for($this->doctor)->create(['visit_date' => '2026-10-02', 'diagnosis' => 'Someone else']);

    $this->get(route('visits.show', $this->visit))->assertSee('1 Oct 2026')->assertSee('Gingivitis')->assertDontSee('Someone else');
});

it('is opened from My queue after calling the patient in', function () {
    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-11-30 17:00')->create();
    app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a));

    Volt::test('appointments.my-queue')->assertSee(__('Open visit'))->assertSee(route('visits.show', $a->fresh()->visit));
});

it('is listed on the patient profile', function () {
    $this->visit->update(['diagnosis' => 'Irreversible pulpitis 36']);

    Volt::test('patients.show', ['patient' => $this->patient])->set('tab', 'visits')
        ->assertSee('30 Nov 2026')->assertSee('Irreversible pulpitis 36')->assertSee(route('visits.show', $this->visit));
});

it('keeps clinical notes away from reception', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    $this->get(route('visits.show', $this->visit))->assertForbidden();
});

it('lets a manager read but not edit', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    Volt::test('visits.show', ['visit' => $this->visit])->assertSee('Toothache')->assertDontSee(__('Save notes'))
        ->call('save')->assertForbidden();
});
