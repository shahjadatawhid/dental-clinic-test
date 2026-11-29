<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Patients\MedicalRecords;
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
    $this->para = Medicine::create(['generic_name' => 'Paracetamol', 'strength' => '500 mg', 'form' => 'tablet', 'route' => 'oral']);
    $this->chx = Medicine::create(['generic_name' => 'Chlorhexidine gluconate', 'strength' => '0.2%', 'form' => 'mouthwash', 'route' => 'rinse']);
    $this->rx = app(Prescriptions::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('writing', function () {
    it('keeps one draft per visit and adds lines in order', function () {
        $draft = $this->rx->draftFor($this->visit);
        expect($this->rx->draftFor($this->visit)->id)->toBe($draft->id);

        $this->rx->addItem($draft, ['medicine_id' => $this->amox->id, 'dose' => '1 capsule', 'frequency' => '1+1+1', 'duration' => '5 days', 'quantity' => '15 capsules', 'instructions' => 'After meals']);
        $this->rx->addItem($draft, ['medicine_id' => $this->para->id, 'frequency' => ' 1+0+1 ', 'instructions' => 'খাবারের পরে']);

        $items = $draft->fresh()->items;
        expect($items->map->medicineLabel()->all())->toBe(['Cap. Amoxicillin 500 mg', 'Tab. Paracetamol 500 mg'])
            ->and($items[0]->directions())->toBe('1 capsule · 1+1+1 · 5 days · After meals')
            ->and($items[1]->frequency)->toBe('1+0+1')
            ->and($draft->fresh()->status)->toBe(PrescriptionStatus::Draft);
    });

    it('changes, reorders and removes lines while a draft', function () {
        $draft = $this->rx->draftFor($this->visit);
        $a = $this->rx->addItem($draft, ['medicine_id' => $this->amox->id]);
        $b = $this->rx->addItem($draft, ['medicine_id' => $this->para->id]);
        $c = $this->rx->addItem($draft, ['medicine_id' => $this->chx->id]);

        $this->rx->moveItem($c, -1);
        expect($draft->fresh()->items->pluck('id')->all())->toBe([$a->id, $c->id, $b->id]);
        $this->rx->moveItem($a, -1); // already first
        expect($draft->fresh()->items->pluck('id')->all())->toBe([$a->id, $c->id, $b->id]);

        $this->rx->updateItem($b, ['medicine_id' => $this->amox->id, 'dose' => '2 capsules']);
        expect($b->fresh()->medicineLabel())->toBe('Cap. Amoxicillin 500 mg');

        $this->rx->removeItem($c);
        expect($draft->fresh()->items)->toHaveCount(2);
    });

    it('takes only medicines in use', function () {
        $this->para->update(['is_active' => false]);

        expect(fn () => $this->rx->addItem($this->rx->draftFor($this->visit), ['medicine_id' => $this->para->id]))->toThrow(ValidationException::class, 'in use')
            ->and(fn () => $this->rx->addItem($this->rx->draftFor($this->visit), []))->toThrow(ValidationException::class, 'Choose a medicine');
    });

    it('sets advice and a follow-up after the visit', function () {
        $draft = $this->rx->draftFor($this->visit);

        expect(fn () => $this->rx->updateDetails($draft, ['follow_up_on' => '2026-11-30']))->toThrow(ValidationException::class, 'after the visit');
        $this->rx->updateDetails($draft, ['advice' => "গরম লবণ পানি দিয়ে কুলি করবেন\nAvoid hard food", 'follow_up_on' => '2026-12-07', 'wants_print' => true]);

        expect($draft->fresh())->follow_up_on->toDateString()->toBe('2026-12-07')->wants_print->toBeTrue();
    });
});

describe('issuing', function () {
    it('numbers it, puts it in the history and freezes it', function () {
        $draft = $this->rx->draftFor($this->visit);
        $line = $this->rx->addItem($draft, ['medicine_id' => $this->amox->id]);

        $issued = $this->rx->issue($draft);

        expect($issued->status)->toBe(PrescriptionStatus::Issued)
            ->and($issued->prescription_no)->toBe('RX-2026-000001')
            ->and($issued->issued_at->format('H:i'))->toBe('17:05')
            ->and(Activity::where('event', 'issued')->sole()->description)->toBe('Prescription RX-2026-000001 issued')
            ->and(fn () => $this->rx->addItem($issued, ['medicine_id' => $this->para->id]))->toThrow(ValidationException::class, 'cancel or replace')
            ->and(fn () => $this->rx->removeItem($line))->toThrow(ValidationException::class, 'cancel or replace');

        // The next draft in the same visit is a new prescription.
        expect($this->rx->draftFor($this->visit)->id)->not->toBe($issued->id);
    });

    it('needs at least one medicine', function () {
        expect(fn () => $this->rx->issue($this->rx->draftFor($this->visit)))->toThrow(ValidationException::class, 'at least one medicine');
    });
});

describe('who may write', function () {
    it('is only the visit\'s doctor', function () {
        $other = User::factory()->withRole(RoleName::Doctor)->create();
        Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $other->id]))->create();
        $this->actingAs($other);

        expect(fn () => $this->rx->draftFor($this->visit))->toThrow(AuthorizationException::class);
    });

    it('is not after the visit is closed', function () {
        app(CloseVisit::class)->handle($this->visit);

        expect(fn () => $this->rx->draftFor($this->visit->fresh()))->toThrow(ValidationException::class, 'closed');
    });
});

describe('the panel', function () {
    it('searches, adds a line with quick choices, and issues', function () {
        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->set('search', 'amox')
            ->assertSee('Cap. Amoxicillin 500 mg')
            ->assertDontSee('Tab. Paracetamol')
            ->call('pick', $this->amox->id)
            ->set('line.dose', '1 capsule')
            ->call('quick', 'frequency', '1+1+1')
            ->call('quick', 'duration', '5 days')
            ->call('quick', 'instructions', 'খাবারের পরে')
            ->call('saveLine')
            ->assertHasNoErrors()
            ->assertSee('1 capsule · 1+1+1 · 5 days · খাবারের পরে')
            ->set('details.advice', 'Warm salt-water rinses')
            ->set('details.follow_up_on', '2026-12-07')
            ->call('issue')
            ->assertSee('Prescription RX-2026-000001 issued.')
            ->assertSee('Warm salt-water rinses')
            ->assertSee('Follow-up: Mon 7 Dec 2026');

        expect(Prescription::sole())->status->toBe(PrescriptionStatus::Issued)->advice->toBe('Warm salt-water rinses');
    });

    it('does not start a draft just by opening the visit', function () {
        Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertSee('Search medicine');

        expect(Prescription::count())->toBe(0);
    });

    it('edits and moves lines', function () {
        $draft = $this->rx->draftFor($this->visit);
        $a = $this->rx->addItem($draft, ['medicine_id' => $this->amox->id]);
        $b = $this->rx->addItem($draft, ['medicine_id' => $this->para->id]);

        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->call('editLine', $a->id)
            ->assertSet('line.medicine_id', $this->amox->id)
            ->set('line.duration', '7 days')
            ->call('saveLine')
            ->call('move', $b->id, -1)
            ->call('removeLine', $a->id)
            ->assertDontSee('Cap. Amoxicillin');

        expect($draft->fresh()->items->pluck('id')->all())->toBe([$b->id]);
    });

    it('shows the patient\'s allergies above the prescription', function () {
        app(MedicalRecords::class)->addAlert($this->patient, ['type' => 'allergy', 'title' => 'Penicillin', 'severity' => 'high', 'source' => 'patient']);

        Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertSee('Check before prescribing:')->assertSee('Allergy: Penicillin');
    });

    it('is read-only for others and absent for those without access', function () {
        $draft = $this->rx->draftFor($this->visit);
        $this->rx->addItem($draft, ['medicine_id' => $this->amox->id]);
        $this->rx->issue($draft);

        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->assertSee('RX-2026-000001')->assertDontSee('Search medicine')->assertDontSee('Issue prescription');

        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
        Volt::test('prescriptions.panel', ['visit' => $this->visit])->assertForbidden();
    });

    it('sits in the visit workspace', function () {
        Volt::test('visits.show', ['visit' => $this->visit])->assertSeeLivewire('prescriptions.panel');
    });
});

it('shows issued prescriptions on the patient timeline', function () {
    $draft = $this->rx->draftFor($this->visit);
    $this->rx->addItem($draft, ['medicine_id' => $this->amox->id]);
    $this->rx->addItem($draft, ['medicine_id' => $this->para->id]);
    $this->rx->issue($draft);

    $event = app(PatientTimeline::class)->for($this->patient, $this->doctorUser)->firstWhere('kind', 'prescription');

    expect($event['title'])->toBe('Prescription RX-2026-000001')
        ->and($event['detail'])->toBe('Cap. Amoxicillin 500 mg, Tab. Paracetamol 500 mg')
        ->and($event['url'])->toBe(route('visits.show', $this->visit));

    // Reception sees it, without the visit link.
    $reception = User::factory()->withRole(RoleName::Receptionist)->create();
    expect(app(PatientTimeline::class)->for($this->patient, $reception)->firstWhere('kind', 'prescription')['url'])->toBeNull();
});
