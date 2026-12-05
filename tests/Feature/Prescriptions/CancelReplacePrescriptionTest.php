<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Prescriptions\Prescriptions;
use App\Actions\Visits\CloseVisit;
use App\Enums\PrescriptionStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Staff;
use App\Models\User;
use App\Services\PatientTimeline;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// Dr. Farhana issued RX-2026-000001 (Amoxicillin 500 mg, 1+1+1, 5 days) to Nusrat.
beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:05');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-11-30 17:00')->create();
    $this->visit = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;

    $this->amox = Medicine::create(['generic_name' => 'Amoxicillin', 'strength' => '500 mg', 'form' => 'capsule', 'route' => 'oral']);
    $this->amox250 = Medicine::create(['generic_name' => 'Amoxicillin', 'strength' => '250 mg', 'form' => 'capsule', 'route' => 'oral']);
    $this->rx = app(Prescriptions::class);

    $draft = $this->rx->draftFor($this->visit);
    $this->line = $this->rx->addItem($draft, ['medicine_id' => $this->amox->id, 'dose' => '1 capsule', 'frequency' => '1+1+1', 'duration' => '5 days']);
    $this->rx->updateDetails($draft, ['advice' => 'Warm salt-water rinses', 'follow_up_on' => '2026-12-07']);
    $this->original = $this->rx->issue($draft);
});

afterEach(fn () => Carbon::setTestNow());

describe('cancelling', function () {
    it('keeps the prescription in the history, marked cancelled with the reason', function () {
        expect(fn () => $this->rx->cancel($this->original, ''))->toThrow(ValidationException::class);

        $this->rx->cancel($this->original, 'Written for the wrong patient');

        expect($this->original->fresh())
            ->status->toBe(PrescriptionStatus::Cancelled)
            ->cancel_reason->toBe('Written for the wrong patient')
            ->cancelled_by->toBe($this->doctorUser->id)
            ->and(Prescription::inHistory()->count())->toBe(1)
            ->and(Activity::where('event', 'cancelled')->where('log_name', 'prescriptions')->exists())->toBeTrue()
            ->and(fn () => $this->rx->cancel($this->original->fresh(), 'Again'))->toThrow(ValidationException::class, 'Only an issued');
    });

    it('works after the visit is closed', function () {
        app(CloseVisit::class)->handle($this->visit);

        expect($this->rx->cancel($this->original, 'Patient allergic, found out later')->status)->toBe(PrescriptionStatus::Cancelled);
    });

    it('is for the prescribing doctor only', function () {
        $other = User::factory()->withRole(RoleName::Doctor)->create();
        Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $other->id]))->create();
        $this->actingAs($other);

        expect(fn () => $this->rx->cancel($this->original, 'Not mine'))->toThrow(AuthorizationException::class);
    });
});

describe('replacing', function () {
    it('starts a corrected copy; the original stays valid until the copy is issued', function () {
        $copy = $this->rx->replace($this->original, 'Dose corrected');

        expect($copy->isDraft())->toBeTrue()
            ->and($copy->replaces_id)->toBe($this->original->id)
            ->and($copy->replace_reason)->toBe('Dose corrected')
            ->and($copy->advice)->toBe('Warm salt-water rinses')
            ->and($copy->follow_up_on->toDateString())->toBe('2026-12-07')
            ->and($copy->items->map->medicineLabel()->all())->toBe(['Cap. Amoxicillin 500 mg'])
            ->and($this->original->fresh()->status)->toBe(PrescriptionStatus::Issued)
            // Asking again returns the same copy.
            ->and($this->rx->replace($this->original, 'Dose corrected')->id)->toBe($copy->id);
    });

    it('🧪 shows both in the history with a clear status once the copy is issued', function () {
        $copy = $this->rx->replace($this->original, 'Dose corrected');
        $this->rx->updateItem($copy->items[0], ['medicine_id' => $this->amox250->id, 'dose' => '1 capsule', 'frequency' => '1+1+1', 'duration' => '5 days']);
        $new = $this->rx->issue($copy);

        $old = $this->original->fresh();
        expect($new->prescription_no)->toBe('RX-2026-000002')
            ->and($new->status)->toBe(PrescriptionStatus::Issued)
            ->and($old->status)->toBe(PrescriptionStatus::Replaced)
            ->and($old->replacement->id)->toBe($new->id)
            ->and($old->items[0]->medicineLabel())->toBe('Cap. Amoxicillin 500 mg') // what was given first is unchanged
            ->and($new->items[0]->medicineLabel())->toBe('Cap. Amoxicillin 250 mg')
            ->and(Activity::where('event', 'replaced')->sole()->properties['reason'])->toBe('Dose corrected');

        $titles = app(PatientTimeline::class)->for($this->patient, $this->doctorUser)->where('kind', 'prescription')->pluck('title')->all();
        expect($titles)->toBe(['Prescription RX-2026-000002', 'Prescription RX-2026-000001 — Replaced']);

        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->assertSeeInOrder(['RX-2026-000002', 'Issued', 'replaces RX-2026-000001', 'RX-2026-000001', 'Replaced', 'replaced by RX-2026-000002']);
    });

    it('can be written after the visit is closed', function () {
        app(CloseVisit::class)->handle($this->visit);

        $copy = $this->rx->replace($this->original, 'Wrong strength');
        $this->rx->addItem($copy, ['medicine_id' => $this->amox250->id]);

        expect($this->rx->issue($copy)->status)->toBe(PrescriptionStatus::Issued)
            ->and(fn () => $this->rx->draftFor($this->visit->fresh()))->toThrow(ValidationException::class, 'closed');
    });

    it('waits for a draft already being written, and blocks cancelling while a copy is open', function () {
        $this->rx->addItem($this->rx->draftFor($this->visit), ['medicine_id' => $this->amox250->id]);
        expect(fn () => $this->rx->replace($this->original, 'Dose corrected'))->toThrow(ValidationException::class, 'Issue or discard');

        $this->rx->discard($this->visit->prescriptions()->where('status', 'draft')->sole());
        $this->rx->replace($this->original, 'Dose corrected');
        expect(fn () => $this->rx->cancel($this->original, 'Changed my mind'))->toThrow(ValidationException::class, 'replacement is being written');
    });

    it('does not replace something already cancelled', function () {
        $this->rx->cancel($this->original, 'Wrong patient');

        expect(fn () => $this->rx->replace($this->original->fresh(), 'Fix'))->toThrow(ValidationException::class, 'Only an issued');
    });
});

describe('discarding a draft', function () {
    it('removes a draft that was never issued, leaving a note in the audit log', function () {
        $draft = $this->rx->draftFor($this->visit);
        $this->rx->addItem($draft, ['medicine_id' => $this->amox250->id]);

        $this->rx->discard($draft);

        expect(Prescription::find($draft->id))->toBeNull()
            ->and(Activity::where('event', 'discarded')->sole()->properties['items'])->toBe(['Cap. Amoxicillin 250 mg'])
            ->and(fn () => $this->rx->discard($this->original))->toThrow(ValidationException::class);
    });
});

describe('the panel', function () {
    it('cancels with a reason', function () {
        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->call('ask', 'cancel', $this->original->id)
            ->call('confirm')->assertHasErrors('reason')
            ->set('reason', 'Wrong patient')->call('confirm')
            ->assertSee('Prescription RX-2026-000001 cancelled.')
            ->assertSee('Cancelled: Wrong patient');
    });

    it('replaces through a corrected copy', function () {
        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->call('ask', 'replace', $this->original->id)
            ->set('reason', 'Dose corrected')->call('confirm')
            ->assertSee('Corrected copy of RX-2026-000001')
            ->assertSet('details.advice', 'Warm salt-water rinses')
            ->assertSee('Issue corrected prescription')
            ->call('issue')
            ->assertSee('Prescription RX-2026-000002 issued.')
            ->assertSee('replaced by RX-2026-000002');
    });

    it('offers replace and cancel only to the prescribing doctor', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertSee('RX-2026-000001')->assertDontSee('Replace');
    });

    it('discards the draft', function () {
        $this->rx->addItem($this->rx->draftFor($this->visit), ['medicine_id' => $this->amox250->id]);

        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->assertSee('Discard draft')
            ->call('discard')
            ->assertDontSee('Discard draft');

        expect(Prescription::where('status', 'draft')->count())->toBe(0);
    });
});
