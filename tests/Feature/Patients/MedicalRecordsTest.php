<?php

use App\Actions\Patients\MedicalRecords;
use App\Enums\AlertSeverity;
use App\Enums\InfoSource;
use App\Enums\RoleName;
use App\Models\MedicalHistoryEntry;
use App\Models\Patient;
use App\Models\PatientAlert;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs($this->doctor = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Dr. Farhana']));
    $this->patient = Patient::factory()->create();
    $this->records = app(MedicalRecords::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('alerts', function () {
    it('records what, how serious, where it came from, when and who', function () {
        $alert = $this->records->addAlert($this->patient, [
            'type' => 'allergy', 'title' => ' Penicillin ', 'severity' => 'high', 'source' => 'patient', 'notes' => 'Rash in 2019',
        ]);

        expect($alert->title)->toBe('Penicillin')
            ->and($alert->severity)->toBe(AlertSeverity::High)
            ->and($alert->source)->toBe(InfoSource::Patient)
            ->and($alert->recorded_on->toDateString())->toBe('2026-12-01')
            ->and($alert->created_by)->toBe($this->doctor->id)
            ->and($alert->isActive())->toBeTrue();
    });

    it('rejects alerts without a title, or with a future date or unknown type', function (array $input, string $field) {
        try {
            $this->records->addAlert($this->patient, [...['type' => 'allergy', 'title' => 'X ray dye', 'severity' => 'low', 'source' => 'doctor'], ...$input]);
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey($field);
        }
    })->with([
        [['title' => ''], 'title'],
        [['recorded_on' => '2026-12-05'], 'recorded_on'],
        [['type' => 'mood'], 'type'],
        [['severity' => 'extreme'], 'severity'],
    ]);

    it('resolves an alert with a reason instead of deleting it', function () {
        $alert = $this->records->addAlert($this->patient, ['type' => 'pregnancy', 'title' => 'Pregnant (2nd trimester)', 'severity' => 'medium', 'source' => 'patient']);

        expect(fn () => $this->records->resolveAlert($alert, ''))->toThrow(ValidationException::class);
        $this->records->resolveAlert($alert, 'Baby born');

        $alert = $alert->fresh();
        expect($alert->isActive())->toBeFalse()
            ->and($alert->resolve_reason)->toBe('Baby born')
            ->and($alert->resolved_by)->toBe($this->doctor->id)
            ->and(PatientAlert::active()->count())->toBe(0)
            ->and(PatientAlert::count())->toBe(1)
            ->and(Activity::where('event', 'resolved')->sole()->properties['reason'])->toBe('Baby born')
            ->and(fn () => $this->records->resolveAlert($alert, 'Again'))->toThrow(ValidationException::class);
    });
});

describe('medical history', function () {
    it('adds, corrects and removes entries, keeping a trail', function () {
        $entry = $this->records->addHistory($this->patient, ['condition' => 'Hypertension', 'since' => '2018', 'source' => 'patient', 'details' => 'On amlodipine']);

        $this->records->updateHistory($entry, ['condition' => 'Hypertension', 'since' => '2016', 'source' => 'document', 'is_current' => true]);
        expect($entry->fresh()->since)->toBe('2016')
            ->and(Activity::where('log_name', 'patient_medical_history')->where('event', 'updated')->exists())->toBeTrue();

        $this->records->removeHistory($entry, 'Entered for the wrong patient');
        expect(MedicalHistoryEntry::listed()->count())->toBe(0)
            ->and(MedicalHistoryEntry::count())->toBe(1)
            ->and(fn () => $this->records->updateHistory($entry->fresh(), ['condition' => 'X', 'source' => 'patient']))->toThrow(ValidationException::class);
    });
});

describe('the Medical tab', function () {
    it('lets the doctor add an alert and history, most serious alerts first', function () {
        $this->records->addAlert($this->patient, ['type' => 'condition', 'title' => 'Mild asthma', 'severity' => 'low', 'source' => 'patient']);

        Volt::test('patients.medical', ['patient' => $this->patient])
            ->set('alert.title', 'Penicillin')->set('alert.severity', 'high')
            ->call('addAlert')->assertHasNoErrors()
            ->assertDispatched('alerts-changed')
            ->assertSeeInOrder(['Penicillin', 'Mild asthma'])
            ->assertSee('recorded by Dr. Farhana')
            ->set('history.condition', 'Diabetes (type 2)')->set('history.since', '2020')
            ->call('saveHistory')->assertHasNoErrors()
            ->assertSee('Diabetes (type 2)')->assertSee('since 2020');
    });

    it('resolves and removes with a reason from the tab', function () {
        $alert = $this->records->addAlert($this->patient, ['type' => 'allergy', 'title' => 'Latex', 'severity' => 'medium', 'source' => 'patient']);

        Volt::test('patients.medical', ['patient' => $this->patient])
            ->call('askClose', 'alert:'.$alert->id)
            ->call('confirmClose')->assertHasErrors('reason')
            ->set('reason', 'Tested negative')
            ->call('confirmClose')->assertHasNoErrors()
            ->assertSee('No known allergies or alerts.')
            ->set('showResolved', true)
            ->assertSee('Tested negative');
    });

    it('shows reception the alerts (for safety) but not the medical history, and lets them change nothing', function () {
        $this->records->addAlert($this->patient, ['type' => 'allergy', 'title' => 'Penicillin', 'severity' => 'high', 'source' => 'patient']);
        $this->records->addHistory($this->patient, ['condition' => 'Hepatitis B', 'source' => 'document']);
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        Volt::test('patients.medical', ['patient' => $this->patient])
            ->assertSee('Penicillin')
            ->assertDontSee('Hepatitis B')
            ->assertDontSee(__('Add alert'))
            ->call('addAlert')->assertForbidden();
    });

    it('is a tab on the profile for those who may see it', function () {
        expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->viewData('tabs')))->toContain('medical');

        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
        expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->viewData('tabs')))->not->toContain('medical');
    });
});
