<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Clinical\TreatmentPlans;
use App\Actions\Patients\MedicalRecords;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\PlanItemStatus;
use App\Enums\RoleName;
use App\Enums\TreatmentPlanStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\ToothRecord;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// Dr. Farhana planned an RCT (estimate ৳7,000, catalog ৳8,000) and a crown on 36 for
// Nusrat; the patient accepted. Today Nusrat is in the chair.
beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:05');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $this->rct = Procedure::factory()->toothSpecific()->create(['name' => 'Root canal treatment', 'default_price' => '8000']);
    $this->crown = Procedure::factory()->toothSpecific()->create(['name' => 'Ceramic crown', 'default_price' => '12000']);

    $plans = app(TreatmentPlans::class);
    $this->plan = $plans->create($this->patient, ['title' => 'Lower left RCT and crown']);
    $this->rctItem = $plans->addItem($this->plan, ['procedure_id' => $this->rct->id, 'tooth_number' => '36', 'estimated_price' => '7000']);
    $this->crownItem = $plans->addItem($this->plan, ['procedure_id' => $this->crown->id, 'tooth_number' => '36']);
    $plans->accept($this->plan);

    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-11-30 17:00')->create();
    $this->visit = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;
    $this->record = app(RecordTreatment::class);
});

afterEach(fn () => Carbon::setTestNow());

it('marks the plan item done and charges the agreed estimate', function () {
    $t = $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id]);

    expect($t->treatment_plan_item_id)->toBe($this->rctItem->id)
        ->and($t->procedure_id)->toBe($this->rct->id)
        ->and($t->tooth_number)->toBe('36')
        ->and($t->price)->toBe('7000.00')
        ->and($t->catalog_price)->toBe('8000.00')
        ->and(Activity::where('event', 'price_overridden')->sole()->properties['reason'])->toBe('Price agreed in treatment plan "Lower left RCT and crown"')
        ->and($this->rctItem->fresh()->status)->toBe(PlanItemStatus::Done)
        ->and($this->rctItem->fresh()->treatment->id)->toBe($t->id)
        ->and($this->plan->fresh()->status)->toBe(TreatmentPlanStatus::InProgress);
});

it('still asks for a reason when the price differs from the estimate', function () {
    expect(fn () => $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id, 'price' => '7500']))
        ->toThrow(ValidationException::class, 'price differs')
        ->and($this->rctItem->fresh()->status)->toBe(PlanItemStatus::Planned);

    expect($this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id, 'price' => '7500', 'price_reason' => 'Extra canal found'])->price)->toBe('7500.00');
});

it('finishes the plan when the last item is done', function () {
    $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id]);
    $this->record->add($this->visit, ['treatment_plan_item_id' => $this->crownItem->id]);

    expect($this->plan->fresh()->status)->toBe(TreatmentPlanStatus::Done);
});

it('puts the item back when the treatment is removed', function () {
    $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id]);
    $crown = $this->record->add($this->visit, ['treatment_plan_item_id' => $this->crownItem->id]);

    $this->record->void($crown, 'Entered by mistake');

    expect($this->crownItem->fresh()->status)->toBe(PlanItemStatus::Planned)
        ->and($this->crownItem->fresh()->treatment)->toBeNull()
        ->and($this->plan->fresh()->status)->toBe(TreatmentPlanStatus::InProgress)
        ->and($this->plan->fresh()->completed_at)->toBeNull();

    // …and it can be done again.
    expect($this->record->add($this->visit, ['treatment_plan_item_id' => $this->crownItem->id])->treatment_plan_item_id)->toBe($this->crownItem->id);
});

it('refuses items that are done, of another patient, of a plan not accepted, or for another procedure', function () {
    $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id]);
    expect(fn () => $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id]))->toThrow(ValidationException::class, 'already done');

    $plans = app(TreatmentPlans::class);
    $proposal = $plans->create($this->patient, ['title' => 'Not decided']);
    $pending = $plans->addItem($proposal, ['procedure_id' => $this->crown->id, 'tooth_number' => '46']);
    expect(fn () => $this->record->add($this->visit, ['treatment_plan_item_id' => $pending->id]))->toThrow(ValidationException::class, 'not accepted');

    $otherPlan = $plans->create(Patient::factory()->create(), ['title' => 'Someone else']);
    $theirs = $plans->addItem($otherPlan, ['procedure_id' => $this->crown->id, 'tooth_number' => '11']);
    $plans->accept($otherPlan);
    expect(fn () => $this->record->add($this->visit, ['treatment_plan_item_id' => $theirs->id]))->toThrow(ValidationException::class, 'not in this patient');

    expect(fn () => $this->record->add($this->visit, ['treatment_plan_item_id' => $this->crownItem->id, 'procedure_id' => $this->rct->id]))
        ->toThrow(ValidationException::class, 'is for Ceramic crown');
});

it('bills the linked treatment like any other', function () {
    $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id]);
    $visit = app(CloseVisit::class)->handle($this->visit);

    expect($visit->billing_status->value)->toBe('ready');
});

describe('on the visit screen', function () {
    it('offers the open plan items and fills the form from one', function () {
        Volt::test('visits.show', ['visit' => $this->visit])
            ->assertSee('From treatment plan')
            ->assertSee('Lower left RCT and crown: 1. Root canal treatment · 36 (৳7,000)')
            ->set('treatment.treatment_plan_item_id', (string) $this->rctItem->id)
            ->assertSet('treatment.procedure_id', (string) $this->rct->id)
            ->assertSet('treatment.tooth_number', '36')
            ->assertSet('treatment.price', '7000.00')
            ->assertViewHas('priceDiffers', false)
            ->call('addTreatment')
            ->assertHasNoErrors()
            ->assertSee('plan: Lower left RCT and crown')
            ->assertDontSee('1. Root canal treatment · 36 (৳7,000)');

        expect($this->rctItem->fresh()->status)->toBe(PlanItemStatus::Done);
    });

    it('hides the plan list when there is nothing planned', function () {
        TreatmentPlan::query()->update(['status' => TreatmentPlanStatus::Cancelled->value]);

        Volt::test('visits.show', ['visit' => $this->visit])->assertDontSee('From treatment plan');
    });
});

it('shows on the plan where and when each item was done', function () {
    $this->record->add($this->visit, ['treatment_plan_item_id' => $this->rctItem->id]);

    Volt::test('clinical.treatment-plans', ['patient' => $this->patient])
        ->assertSee('done 30 Nov 2026')
        ->assertSee(route('visits.show', $this->visit), false)
        ->assertSee('1 of 2 done (50%)');
});

it('lets another doctor carry out the plan in their own visit', function () {
    $otherUser = User::factory()->withRole(RoleName::Doctor)->create();
    $other = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $otherUser->id]))->create();
    $visit = Visit::factory()->for($this->patient)->for($other)->create();
    $this->actingAs($otherUser);

    $this->record->add($visit, ['treatment_plan_item_id' => $this->rctItem->id]);

    expect($this->rctItem->fresh()->status)->toBe(PlanItemStatus::Done);
});

describe('the visit workspace (M05-13)', function () {
    it('shows background on the left, the visit in the middle, and the chart', function () {
        app(MedicalRecords::class)->addHistory($this->patient, ['condition' => 'Diabetes (type 2)', 'since' => '2019', 'source' => 'patient']);
        $earlier = Visit::factory()->for($this->patient)->for($this->doctor)->create(['visit_date' => '2026-10-01', 'diagnosis' => 'Deep caries 36']);

        Volt::test('visits.show', ['visit' => $this->visit])
            ->assertSeeInOrder(['Medical history', 'Diabetes (type 2)', 'Planned treatment', 'Root canal treatment · 36', 'Earlier visits', 'Deep caries 36'])
            ->assertSee('Do now')
            ->assertSeeLivewire('clinical.dental-chart');
    });

    it('starts a treatment from a planned item with one click', function () {
        Volt::test('visits.show', ['visit' => $this->visit])
            ->call('usePlanItem', $this->crownItem->id)
            ->assertSet('treatment.procedure_id', (string) $this->crown->id)
            ->assertSet('treatment.price', '12000.00')
            ->call('addTreatment')
            ->assertHasNoErrors();

        expect($this->crownItem->fresh()->status)->toBe(PlanItemStatus::Done);
    });

    it('fills the tooth from the chart, unless a plan item chose it', function () {
        Volt::test('visits.show', ['visit' => $this->visit])
            ->dispatch('tooth-selected', tooth: '46')
            ->assertSet('treatment.tooth_number', '46')
            ->call('usePlanItem', $this->rctItem->id)
            ->dispatch('tooth-selected', tooth: '47')
            ->assertSet('treatment.tooth_number', '36');
    });

    it('records chart findings against the open visit', function () {
        Volt::test('clinical.dental-chart', ['patient' => $this->patient, 'visitId' => $this->visit->id, 'compact' => true])
            ->call('select', '36')
            ->assertDispatched('tooth-selected', tooth: '36')
            ->set('form.condition', 'caries')->call('record');

        expect(ToothRecord::sole()->visit_id)->toBe($this->visit->id);
    });

});
