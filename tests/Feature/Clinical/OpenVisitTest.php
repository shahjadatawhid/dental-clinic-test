<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Visits\OpenVisit;
use App\Enums\AppointmentStatus;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:10');
    $this->actingAs($this->user = User::factory()->create());
});

afterEach(fn () => Carbon::setTestNow());

function arrived(array $attrs = []): Appointment
{
    return app(CheckInAppointment::class)->handle(
        Appointment::factory()->at('2026-11-30 17:00')->create(['reason' => 'Pain in lower left tooth', ...$attrs]),
    );
}

it('opens the visit when the doctor calls the patient in', function () {
    $a = arrived();

    app(StartTreatment::class)->handle($a);

    $visit = $a->fresh()->visit;
    expect($visit)->not->toBeNull()
        ->and($visit->status)->toBe(VisitStatus::Open)
        ->and($visit->patient_id)->toBe($a->patient_id)
        ->and($visit->doctor_id)->toBe($a->doctor_id)
        ->and($visit->visit_date->toDateString())->toBe('2026-11-30')
        ->and($visit->chief_complaint)->toBe('Pain in lower left tooth')
        ->and($visit->created_by)->toBe($this->user->id);
});

it('never opens a second visit for the same appointment', function () {
    $a = arrived();
    $first = app(OpenVisit::class)->forAppointment($a);

    expect(app(OpenVisit::class)->forAppointment($a)->id)->toBe($first->id)
        ->and(Visit::count())->toBe(1);
});

it('opens nothing when the patient cannot be called in', function () {
    $a = Appointment::factory()->at('2026-11-30 17:00')->create(); // confirmed, not arrived

    expect(fn () => app(StartTreatment::class)->handle($a))->toThrow(ValidationException::class);
    expect(Visit::count())->toBe(0)->and($a->fresh()->status)->toBe(AppointmentStatus::Confirmed);
});

it('needs a registered patient', function () {
    $request = Appointment::factory()->requestFromNewPerson()->at('2026-11-30 17:00')->create();

    app(OpenVisit::class)->forAppointment($request);
})->throws(ValidationException::class, 'Register the patient');

it('can open a visit without an appointment', function () {
    $visit = app(OpenVisit::class)->direct(Patient::factory()->create(), Doctor::factory()->create(), 'Swelling');

    expect($visit->appointment_id)->toBeNull()->and($visit->chief_complaint)->toBe('Swelling');
});

it('refuses a merged patient record', function () {
    $kept = Patient::factory()->create();
    $merged = Patient::factory()->create();
    $merged->forceFill(['merged_into_id' => $kept->id])->save();

    app(OpenVisit::class)->direct($merged->fresh(), Doctor::factory()->create());
})->throws(ValidationException::class);
