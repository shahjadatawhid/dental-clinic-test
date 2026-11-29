<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\AppointmentStatus;
use App\Enums\BillingStatus;
use App\Enums\RoleName;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:05');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $a = Appointment::factory()->for($this->doctor)->for(Patient::factory()->state(['full_name' => 'Nusrat Jahan']))->at('2026-11-30 17:00')->create();
    $this->appointment = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a));
    $this->visit = $this->appointment->fresh()->visit;
    $this->scaling = Procedure::factory()->create(['name' => 'Scaling & polishing', 'default_price' => '2000']);
    Carbon::setTestNow('2026-11-30 17:30');
});

afterEach(fn () => Carbon::setTestNow());

it('closes the visit, completes the appointment and flags it for billing', function () {
    app(RecordTreatment::class)->add($this->visit, ['procedure_id' => $this->scaling->id]);

    app(CloseVisit::class)->handle($this->visit);

    $visit = $this->visit->fresh();
    expect($visit->status)->toBe(VisitStatus::Closed)
        ->and($visit->closed_at->format('H:i'))->toBe('17:30')
        ->and($visit->closed_by)->toBe($this->doctorUser->id)
        ->and($visit->billing_status)->toBe(BillingStatus::Ready)
        ->and($this->appointment->fresh()->status)->toBe(AppointmentStatus::Completed)
        ->and(Visit::readyForBilling()->pluck('id')->all())->toBe([$visit->id])
        ->and(Activity::where('event', 'closed')->sole()->description)->toBe('Visit closed, ready for billing')
        ->and(Activity::where('event', 'completed')->sole()->properties['minutes_with_doctor'])->toBe(25);
});

it('marks a visit without treatments as nothing to bill', function () {
    $t = app(RecordTreatment::class)->add($this->visit, ['procedure_id' => $this->scaling->id]);
    app(RecordTreatment::class)->void($t, 'Not done after all');

    app(CloseVisit::class)->handle($this->visit);

    expect($this->visit->fresh()->billing_status)->toBe(BillingStatus::None)
        ->and(Visit::readyForBilling()->count())->toBe(0);
});

it('closes only once', function () {
    app(CloseVisit::class)->handle($this->visit);

    app(CloseVisit::class)->handle($this->visit->fresh());
})->throws(ValidationException::class, 'already closed');

it('closes a visit without an appointment', function () {
    $visit = Visit::factory()->for($this->doctor)->create();

    expect(app(CloseVisit::class)->handle($visit)->status)->toBe(VisitStatus::Closed);
});

describe('screens', function () {
    it('closes from the visit screen and returns to My queue', function () {
        app(RecordTreatment::class)->add($this->visit, ['procedure_id' => $this->scaling->id]);

        Volt::test('visits.show', ['visit' => $this->visit])
            ->assertSee('1 treatment (৳2,000) will go to reception for billing.')
            ->call('closeVisit')
            ->assertHasNoErrors()
            ->assertRedirect(route('appointments.my-queue'));

        Volt::test('visits.show', ['visit' => $this->visit->fresh()])
            ->assertSee('Ready for billing')
            ->assertDontSee(__('Close visit'))
            ->assertDontSee(__('Add treatment'));
    });

    it('closes the visit too when the doctor presses Done in My queue', function () {
        Volt::test('appointments.my-queue')->call('complete', $this->appointment->id)->assertSee('Nusrat Jahan is done.');

        expect($this->visit->fresh()->status)->toBe(VisitStatus::Closed)
            ->and($this->appointment->fresh()->status)->toBe(AppointmentStatus::Completed);
    });

    it('shows reception what is waiting to be billed, with the amount', function () {
        app(RecordTreatment::class)->add($this->visit, ['procedure_id' => $this->scaling->id]);
        app(CloseVisit::class)->handle($this->visit);
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('appointments.queue'))
            ->assertSee('Ready for billing')
            ->assertSee('Nusrat Jahan')
            ->assertSee('৳2,000')
            ->assertDontSee('Scaling &amp; polishing', false); // no clinical detail for the desk
    });
});
