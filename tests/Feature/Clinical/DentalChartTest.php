<?php

use App\Actions\Clinical\DentalChart;
use App\Enums\RoleName;
use App\Enums\ToothCondition;
use App\Enums\TreatmentStatus;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\ToothRecord;
use App\Models\Treatment;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:00');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Dr. Farhana']);
    $this->actingAs($this->doctorUser);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'date_of_birth' => '1990-05-01', 'age_years' => null]);
    $this->chart = app(DentalChart::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('recording findings', function () {
    it('records a finding with tidied surfaces', function () {
        $r = $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'caries', 'surfaces' => ' m o ', 'notes' => 'Deep']);

        expect($r->condition)->toBe(ToothCondition::Caries)
            ->and($r->surfaces)->toBe('MO')
            ->and($r->recorded_on->toDateString())->toBe('2026-11-30')
            ->and($r->created_by)->toBe($this->doctorUser->id);
    });

    it('accepts milk teeth and refuses numbers that are not FDI teeth', function () {
        expect($this->chart->record($this->patient, ['tooth_number' => '55', 'condition' => 'caries'])->tooth_number)->toBe('55');

        foreach (['19', '56', '91', '7', 'ab'] as $bad) {
            expect(fn () => $this->chart->record($this->patient, ['tooth_number' => $bad, 'condition' => 'caries']))
                ->toThrow(ValidationException::class);
        }
    });

    it('refuses bad surfaces, unknown conditions and future dates', function () {
        expect(fn () => $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'caries', 'surfaces' => 'MM']))->toThrow(ValidationException::class, 'surface letters')
            ->and(fn () => $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'decay']))->toThrow(ValidationException::class)
            ->and(fn () => $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'caries', 'recorded_on' => '2026-12-01']))->toThrow(ValidationException::class);
    });

    it('links the finding to a visit and takes its date', function () {
        $visit = Visit::factory()->for($this->patient)->create(['visit_date' => '2026-11-28']);

        $r = $this->chart->record($this->patient, ['tooth_number' => '11', 'condition' => 'filled'], $visit);

        expect($r->visit_id)->toBe($visit->id)->and($r->recorded_on->toDateString())->toBe('2026-11-28')
            ->and(fn () => $this->chart->record(Patient::factory()->create(), ['tooth_number' => '11', 'condition' => 'filled'], $visit))
            ->toThrow(ValidationException::class, 'another patient');
    });

    it('does not chart a merged-away record', function () {
        $this->patient->forceFill(['merged_into_id' => Patient::factory()->create()->id])->save();

        expect(fn () => $this->chart->record($this->patient, ['tooth_number' => '11', 'condition' => 'filled']))->toThrow(ValidationException::class, 'merged');
    });
});

describe('current state and history', function () {
    it('shows the latest valid finding per tooth', function () {
        $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'caries', 'recorded_on' => '2026-10-01']);
        $filled = $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'filled', 'surfaces' => 'MO']);
        $this->chart->record($this->patient, ['tooth_number' => '46', 'condition' => 'missing']);

        $current = $this->chart->current($this->patient);
        expect($current->keys()->map(fn ($k) => (string) $k)->sort()->values()->all())->toBe(['36', '46'])
            ->and($current['36']->id)->toBe($filled->id);

        // Removing the filling (entered by mistake) brings the caries back.
        $this->chart->void($filled, 'Wrong tooth');
        expect($this->chart->current($this->patient)['36']->condition)->toBe(ToothCondition::Caries)
            ->and($this->chart->history($this->patient, '36'))->toHaveCount(2);
    });

    it('needs a reason to remove a finding, once, and audits it', function () {
        $r = $this->chart->record($this->patient, ['tooth_number' => '21', 'condition' => 'crown']);

        expect(fn () => $this->chart->void($r, ''))->toThrow(ValidationException::class);
        $this->chart->void($r, 'Entered for wrong patient');

        expect($r->fresh()->void_reason)->toBe('Entered for wrong patient')
            ->and(Activity::where('event', 'voided')->where('subject_type', $r->getMorphClass())->exists())->toBeTrue()
            ->and(fn () => $this->chart->void($r->fresh(), 'Again'))->toThrow(ValidationException::class, 'already removed');
    });

    it('keeps one patient\'s chart apart from another\'s', function () {
        $this->chart->record(Patient::factory()->create(), ['tooth_number' => '36', 'condition' => 'caries']);

        expect($this->chart->current($this->patient))->toBeEmpty();
    });
});

describe('the chart screen', function () {
    it('picks permanent or milk teeth by age', function () {
        $child = Patient::factory()->create(['date_of_birth' => '2023-01-01', 'age_years' => null]);
        $mixed = Patient::factory()->create(['date_of_birth' => '2018-01-01', 'age_years' => null]);

        $teeth = fn ($p) => collect(Volt::test('clinical.dental-chart', ['patient' => $p])->viewData('rows'))->flatten();

        expect($teeth($this->patient))->toHaveCount(32)->toContain('18')->not->toContain('55')
            ->and($teeth($child))->toHaveCount(20)->toContain('55')->not->toContain('18')
            ->and($teeth($mixed))->toHaveCount(52);
        Volt::test('clinical.dental-chart', ['patient' => $child])->set('dentition', 'adult')->assertViewHas('rows', fn ($r) => count($r[0]) === 16);
    });

    it('records a finding on the clicked tooth and lists its history', function () {
        Volt::test('clinical.dental-chart', ['patient' => $this->patient])
            ->call('select', '36')
            ->assertSee('Tooth 36')
            ->assertSee('Nothing recorded for this tooth.')
            ->set('form.condition', 'caries')
            ->set('form.surfaces', 'do')
            ->call('record')
            ->assertHasNoErrors()
            ->assertSee('(DO)')
            ->assertSee('Dr. Farhana');

        expect(ToothRecord::sole())->tooth_number->toBe('36')->surfaces->toBe('DO');
    });

    it('shows validation errors on the form', function () {
        Volt::test('clinical.dental-chart', ['patient' => $this->patient])
            ->call('select', '36')->set('form.surfaces', 'XYZ')->call('record')
            ->assertHasErrors('form.surfaces');
    });

    it('removes a finding with a reason', function () {
        $r = $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'caries']);

        Volt::test('clinical.dental-chart', ['patient' => $this->patient])
            ->call('select', '36')->call('askVoid', $r->id)
            ->call('void')->assertHasErrors('voidReason')
            ->set('voidReason', 'Wrong tooth')->call('void')->assertHasNoErrors()
            ->assertSee('removed: Wrong tooth');
    });

    it('records against the visit it was opened from', function () {
        $visit = Visit::factory()->for($this->patient)->create();

        Volt::test('clinical.dental-chart', ['patient' => $this->patient, 'visitId' => $visit->id])
            ->call('select', '11')->set('form.condition', 'crown')->call('record');

        expect(ToothRecord::sole()->visit_id)->toBe($visit->id);
    });

    it('appears as a tab on the patient profile', function () {
        Volt::test('patients.show', ['patient' => $this->patient])
            ->set('tab', 'chart')
            ->assertSee('Dental chart')
            ->assertSee('Permanent');
    });

    it('lets the manager look but not record', function () {
        $r = $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'caries']);
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('clinical.dental-chart', ['patient' => $this->patient])
            ->call('select', '36')->assertSee('Caries')->assertDontSee('Record')
            ->call('record')->assertForbidden();
        Volt::test('clinical.dental-chart', ['patient' => $this->patient])->call('askVoid', $r->id)->assertForbidden();
    });

    it('is hidden from the front desk', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        Volt::test('clinical.dental-chart', ['patient' => $this->patient])->assertForbidden();
        expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->instance()->tabs()))->not->toContain('chart');
    });
});

describe('one tooth\'s story (M05-10)', function () {
    beforeEach(function () {
        $this->visit = Visit::factory()->for($this->patient)->create(['visit_date' => '2026-11-20']);
        $this->rct = Treatment::factory()->for($this->visit)->for(Procedure::factory()->state(['name' => 'Root canal treatment']))
            ->create(['tooth_number' => '36', 'notes' => 'Two canals', 'created_at' => '2026-11-20 17:30']);
    });

    it('puts findings and treatments on the tooth together, newest first', function () {
        $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'caries', 'surfaces' => 'O', 'recorded_on' => '2026-11-10']);
        $this->chart->record($this->patient, ['tooth_number' => '36', 'condition' => 'root_canal'], $this->visit);
        Treatment::factory()->for($this->visit)->create(['tooth_number' => '11']);

        $story = $this->chart->story($this->patient, '36');

        expect($story->pluck('title')->all())->toBe(['Root canal', 'Root canal treatment', 'Caries (O)'])
            ->and($story->pluck('kind')->all())->toBe(['finding', 'treatment', 'finding'])
            ->and($story[1]['detail'])->toBe('Two canals')
            ->and($story[1]['visit_id'])->toBe($this->visit->id);
    });

    it('marks removed treatments and leaves them off the treated teeth', function () {
        $this->rct->forceFill(['status' => TreatmentStatus::Voided, 'void_reason' => 'Wrong tooth', 'voided_at' => now()])->save();
        Treatment::factory()->for($this->visit)->create(['tooth_number' => '11']);

        expect($this->chart->story($this->patient, '36')->sole()['removed'])->toBe('Wrong tooth')
            ->and($this->chart->treatedTeeth($this->patient))->toBe(['11']);
    });

    it('opens as a popup with the visit link and a dot on treated teeth', function () {
        Volt::test('clinical.dental-chart', ['patient' => $this->patient])
            ->assertViewHas('treated', ['36'])
            ->assertSee('Treated here')
            ->call('select', '36')
            ->assertDispatched('modal-show', name: 'tooth')
            ->assertSee('Root canal treatment')
            ->assertSee('Two canals')
            ->assertSee(route('visits.show', $this->visit), false);
    });
});
