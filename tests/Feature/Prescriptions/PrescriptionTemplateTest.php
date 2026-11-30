<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Prescriptions\Prescriptions;
use App\Actions\Prescriptions\PrescriptionTemplates;
use App\Enums\PrescriptionStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\PrescriptionTemplate;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:05');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->visit = openVisitFor($this->doctor, Patient::factory()->create(['full_name' => 'Nusrat Jahan']));
    $this->amox = Medicine::create(['generic_name' => 'Amoxicillin', 'strength' => '500 mg', 'form' => 'capsule']);
    $this->para = Medicine::create(['generic_name' => 'Paracetamol', 'strength' => '500 mg', 'form' => 'tablet']);
    $this->chx = Medicine::create(['generic_name' => 'Chlorhexidine gluconate', 'strength' => '0.2%', 'form' => 'mouthwash']);
    $this->rx = app(Prescriptions::class);
    $this->templates = app(PrescriptionTemplates::class);
});

afterEach(fn () => Carbon::setTestNow());

function openVisitFor(Doctor $doctor, Patient $patient, string $at = '2026-11-30 17:00'): Visit
{
    $a = Appointment::factory()->for($doctor)->for($patient)->at($at)->create();

    return app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;
}

function extractionDraft(): Prescription
{
    $draft = test()->rx->draftFor(test()->visit);
    test()->rx->addItem($draft, ['medicine_id' => test()->amox->id, 'dose' => '1 capsule', 'frequency' => '1+1+1', 'duration' => '5 days']);
    test()->rx->addItem($draft, ['medicine_id' => test()->para->id, 'frequency' => '1+0+1', 'instructions' => 'খাবারের পরে']);
    test()->rx->updateDetails($draft, ['advice' => 'Do not rinse for 24 hours']);

    return $draft->fresh();
}

it('saves a draft\'s lines and advice as a named template', function () {
    $t = $this->templates->saveFrom(extractionDraft(), ' Extraction aftercare ');

    expect($t->name)->toBe('Extraction aftercare')
        ->and($t->doctor_id)->toBe($this->doctor->id)
        ->and($t->advice)->toBe('Do not rinse for 24 hours')
        ->and(collect($t->lines)->pluck('medicine_id')->all())->toBe([$this->amox->id, $this->para->id])
        ->and($t->lines[0]['frequency'])->toBe('1+1+1')
        ->and(fn () => $this->templates->saveFrom(extractionDraft(), 'Extraction aftercare'))->toThrow(ValidationException::class, 'already have')
        ->and(fn () => $this->templates->saveFrom(extractionDraft(), ''))->toThrow(ValidationException::class);
});

it('fills a draft from the template; nothing is issued', function () {
    $t = $this->templates->saveFrom($this->rx->issue(extractionDraft()), 'Extraction aftercare');
    $draft = $this->rx->draftFor($this->visit);

    $result = $this->templates->apply($t, $draft);

    $draft = $draft->fresh();
    expect($result)->toBe(['added' => 2, 'skipped' => []])
        ->and($draft->status)->toBe(PrescriptionStatus::Draft)
        ->and($draft->items->map->directions()->all())->toBe(['1 capsule · 1+1+1 · 5 days', '1+0+1 · খাবারের পরে'])
        ->and($draft->advice)->toBe('Do not rinse for 24 hours')
        ->and($t->fresh()->times_used)->toBe(1);
});

it('leaves out medicines no longer in use, and keeps advice already written', function () {
    $t = $this->templates->saveFrom($this->rx->issue(extractionDraft()), 'Extraction aftercare');
    $this->amox->update(['is_active' => false]);
    $draft = $this->rx->draftFor($this->visit);
    $this->rx->updateDetails($draft, ['advice' => 'Soft food today']);

    $result = $this->templates->apply($t, $draft);

    expect($result)->toBe(['added' => 1, 'skipped' => ['Cap. Amoxicillin 500 mg']])
        ->and($draft->fresh()->advice)->toBe('Soft food today');
});

it('keeps each doctor\'s templates to themselves', function () {
    $t = $this->templates->saveFrom(extractionDraft(), 'Extraction aftercare');

    $other = User::factory()->withRole(RoleName::Doctor)->create();
    Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $other->id]))->create();
    $this->actingAs($other);

    expect($this->templates->mine())->toBeEmpty()
        ->and(fn () => $this->templates->delete($t))->toThrow(AuthorizationException::class);

    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    expect(fn () => $this->templates->saveFrom(extractionDraft(), 'X'))->toThrow(AuthorizationException::class);
});

it('renames and deletes', function () {
    $t = $this->templates->saveFrom(extractionDraft(), 'Extraction aftercare');

    $this->templates->rename($t, 'After extraction');
    expect($t->fresh()->name)->toBe('After extraction');

    $this->templates->delete($t);
    expect(PrescriptionTemplate::count())->toBe(0);
});

describe('in the panel', function () {
    it('saves the draft as a template and applies one', function () {
        extractionDraft();

        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->call('$set', 'savingTemplate', true)
            ->set('templateName', 'Extraction aftercare')
            ->call('saveTemplate')
            ->assertSee('Saved as template "Extraction aftercare".')
            ->call('discard')
            ->set('templateId', (string) PrescriptionTemplate::sole()->id)
            ->call('applyTemplate')
            ->assertSee('2 lines added from "Extraction aftercare"')
            ->assertSee('1 capsule · 1+1+1 · 5 days')
            ->assertSet('details.advice', 'Do not rinse for 24 hours');

        expect(Prescription::where('status', 'draft')->sole()->items)->toHaveCount(2);
    });

    it('lists and deletes templates', function () {
        $this->templates->saveFrom(extractionDraft(), 'Extraction aftercare');

        Volt::test('prescriptions.panel', ['visit' => $this->visit])
            ->set('managingTemplates', true)
            ->assertSee('2 medicines · used 0 times')
            ->call('deleteTemplate', PrescriptionTemplate::sole()->id);

        expect(PrescriptionTemplate::count())->toBe(0);
    });

    it('asks for a template to be chosen', function () {
        $this->templates->saveFrom(extractionDraft(), 'Extraction aftercare');

        Volt::test('prescriptions.panel', ['visit' => $this->visit])->call('applyTemplate')->assertHasErrors('template');
    });
});
