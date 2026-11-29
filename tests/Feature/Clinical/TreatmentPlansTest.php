<?php

use App\Actions\Clinical\TreatmentPlans;
use App\Actions\Patients\MergePatients;
use App\Enums\PlanItemStatus;
use App\Enums\RoleName;
use App\Enums\TreatmentPlanStatus;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Services\PatientTimeline;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:00');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $this->rct = Procedure::factory()->toothSpecific()->create(['name' => 'Root canal treatment', 'default_price' => '8000']);
    $this->crown = Procedure::factory()->toothSpecific()->create(['name' => 'Ceramic crown', 'default_price' => '12000']);
    $this->scaling = Procedure::factory()->create(['name' => 'Scaling & polishing', 'default_price' => '2000']);
    $this->plans = app(TreatmentPlans::class);
});

afterEach(fn () => Carbon::setTestNow());

function rctPlan(): TreatmentPlan
{
    $plan = test()->plans->create(test()->patient, ['title' => 'Lower left RCT and crown']);
    test()->plans->addItem($plan, ['procedure_id' => test()->rct->id, 'tooth_number' => '36']);
    test()->plans->addItem($plan, ['procedure_id' => test()->crown->id, 'tooth_number' => '36', 'estimated_price' => '10,000']);
    test()->plans->addItem($plan, ['procedure_id' => test()->scaling->id]);

    return $plan->fresh();
}

describe('writing a plan', function () {
    it('builds the estimate from catalog prices, with changes allowed', function () {
        $plan = rctPlan();

        expect($plan->status)->toBe(TreatmentPlanStatus::Proposed)
            ->and($plan->doctor_id)->toBe($this->doctor->id)
            ->and($plan->estimated_total)->toBe('20000.00')
            ->and($plan->items->pluck('sequence')->all())->toBe([1, 2, 3])
            ->and($plan->items[1]->describe())->toBe('Ceramic crown · 36');
    });

    it('checks the items like treatments', function () {
        $plan = $this->plans->create($this->patient, ['title' => 'Plan']);

        expect(fn () => $this->plans->addItem($plan, ['procedure_id' => $this->rct->id]))->toThrow(ValidationException::class, 'per tooth')
            ->and(fn () => $this->plans->addItem($plan, ['procedure_id' => $this->rct->id, 'tooth_number' => '19']))->toThrow(ValidationException::class)
            ->and(fn () => $this->plans->addItem($plan, ['procedure_id' => $this->scaling->id, 'estimated_price' => 'abc']))->toThrow(ValidationException::class)
            ->and(fn () => $this->plans->create($this->patient, ['title' => ' ']))->toThrow(ValidationException::class);
    });

    it('lets items be changed and removed while it is a proposal', function () {
        $plan = rctPlan();
        $scaling = $plan->items[2];

        $this->plans->updateItem($plan->items[1], ['procedure_id' => $this->crown->id, 'tooth_number' => '36', 'estimated_price' => '11000']);
        $this->plans->removeItem($scaling);

        expect($plan->fresh()->estimated_total)->toBe('19000.00')->and($plan->fresh()->items)->toHaveCount(2);
    });

    it('is written by doctors only, and changed only by the plan\'s doctor', function () {
        $plan = rctPlan();

        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
        expect(fn () => $this->plans->create($this->patient, ['title' => 'X']))->toThrow(AuthorizationException::class);

        $other = User::factory()->withRole(RoleName::Doctor)->create();
        Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $other->id]))->create();
        $this->actingAs($other);
        expect(fn () => $this->plans->addItem($plan, ['procedure_id' => $this->scaling->id]))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->plans->accept($plan))->toThrow(AuthorizationException::class);
    });

    it('asks for a doctor profile', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

        expect(fn () => $this->plans->create($this->patient, ['title' => 'X']))->toThrow(ValidationException::class, 'not linked to a doctor');
    });
});

describe('the patient\'s decision', function () {
    it('records acceptance with who agreed, once', function () {
        $plan = $this->plans->accept(rctPlan(), 'Mother, by phone');

        expect($plan->status)->toBe(TreatmentPlanStatus::Accepted)
            ->and($plan->decision_note)->toBe('Mother, by phone')
            ->and($plan->decided_by)->toBe($this->doctorUser->id)
            ->and(Activity::where('event', 'accepted')->exists())->toBeTrue()
            ->and(fn () => $this->plans->reject($plan, 'Too costly'))->toThrow(ValidationException::class, 'already decided');
    });

    it('needs items to accept and a reason to reject', function () {
        $empty = $this->plans->create($this->patient, ['title' => 'Empty']);

        expect(fn () => $this->plans->accept($empty))->toThrow(ValidationException::class, 'at least one item')
            ->and(fn () => $this->plans->reject($empty, ''))->toThrow(ValidationException::class);

        expect($this->plans->reject($empty, 'Wants a second opinion')->status)->toBe(TreatmentPlanStatus::Rejected);
    });

    it('cancels items with a reason after the decision, never deletes them', function () {
        $plan = $this->plans->accept(rctPlan());
        $scaling = $plan->items[2];

        expect(fn () => $this->plans->removeItem($scaling))->toThrow(ValidationException::class, 'cancel the item')
            ->and(fn () => $this->plans->cancelItem($scaling, ''))->toThrow(ValidationException::class);

        $plan = $this->plans->cancelItem($scaling, 'Done at another clinic');
        expect($plan->estimated_total)->toBe('18000.00')
            ->and($scaling->fresh()->status)->toBe(PlanItemStatus::Cancelled)
            ->and($plan->items)->toHaveCount(3);
    });

    it('still takes new items on an agreed plan, audited', function () {
        $plan = $this->plans->accept(rctPlan());

        $this->plans->addItem($plan, ['procedure_id' => $this->scaling->id, 'estimated_price' => '1500']);

        expect($plan->fresh()->estimated_total)->toBe('21500.00')
            ->and(Activity::where('event', 'item_added')->sole()->description)->toContain('Scaling & polishing');
    });

    it('cancels the whole plan with a reason and then freezes it', function () {
        $plan = $this->plans->cancel(rctPlan(), 'Patient moved away');

        expect($plan->status)->toBe(TreatmentPlanStatus::Cancelled)
            ->and(fn () => $this->plans->addItem($plan, ['procedure_id' => $this->scaling->id]))->toThrow(ValidationException::class, 'no longer be changed')
            ->and(fn () => $this->plans->cancel($plan, 'Again'))->toThrow(ValidationException::class);
    });
});

describe('progress', function () {
    it('follows the items: in progress, then done', function () {
        $plan = $this->plans->accept(rctPlan());
        [$rct, $crown, $scaling] = $plan->items->all();

        expect(fn () => $this->plans->completeItem($rct))->not->toThrow(Throwable::class);
        $plan = $plan->fresh();
        expect($plan->status)->toBe(TreatmentPlanStatus::InProgress)
            ->and($plan->progress())->toBe(['done' => 1, 'total' => 3, 'percent' => 33, 'done_amount' => '8000.00']);

        $this->plans->cancelItem($scaling, 'Not needed now');
        $plan = $this->plans->completeItem($crown);

        expect($plan->status)->toBe(TreatmentPlanStatus::Done)
            ->and($plan->completed_at)->not->toBeNull()
            ->and($plan->fresh()->progress()['percent'])->toBe(100);
    });

    it('does not count work on a plan the patient has not accepted', function () {
        $plan = rctPlan();

        expect(fn () => $this->plans->completeItem($plan->items[0]))->toThrow(ValidationException::class, 'not accepted');
    });
});

it('moves with the patient when records are merged', function () {
    $plan = rctPlan();
    $keep = Patient::factory()->create();
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    app(MergePatients::class)->handle($this->patient, $keep, 'Same person registered twice');

    expect($plan->fresh()->patient_id)->toBe($keep->id);
});

describe('the plans screen', function () {
    it('creates a plan, adds items with the catalog price, and records acceptance', function () {
        Volt::test('clinical.treatment-plans', ['patient' => $this->patient])
            ->assertSee('No treatment plans yet.')
            ->call('startPlan')
            ->set('plan.title', 'Lower left RCT and crown')
            ->call('createPlan')
            ->assertHasNoErrors()
            ->assertSee('Plan created')
            ->set('item.procedure_id', $this->rct->id)
            ->assertSet('item.estimated_price', '8000.00')
            ->set('item.tooth_number', '36')
            ->call('addItem')
            ->assertHasNoErrors()
            ->assertSee('Root canal treatment · 36')
            ->assertSee('৳8,000')
            ->call('ask', 'accept', TreatmentPlan::sole()->id)
            ->set('note', 'Patient herself')
            ->call('confirm')
            ->assertSee('Plan accepted.')
            ->assertSee('0 of 1 done');

        expect(TreatmentPlan::sole()->status)->toBe(TreatmentPlanStatus::Accepted);
    });

    it('shows errors where they belong', function () {
        $plan = $this->plans->accept(rctPlan());

        Volt::test('clinical.treatment-plans', ['patient' => $this->patient])
            ->call('openItem', $plan->id)->set('item.procedure_id', $this->rct->id)->set('item.tooth_number', '')->call('addItem')
            ->assertHasErrors('item.tooth_number')
            ->call('ask', 'cancelItem', $plan->items[0]->id)->call('confirm')
            ->assertHasErrors('note');
    });

    it('is read-only for others who may see visits', function () {
        rctPlan();
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('clinical.treatment-plans', ['patient' => $this->patient])
            ->assertSee('Lower left RCT and crown')
            ->assertSee('৳20,000')
            ->assertDontSee('New plan')
            ->assertDontSee('Patient accepted');
    });

    it('cannot reach another patient\'s plan', function () {
        $plan = rctPlan();
        $other = Patient::factory()->create();

        Volt::test('clinical.treatment-plans', ['patient' => $other])->call('ask', 'cancel', $plan->id)->call('confirm')->assertNotFound();
    });

    it('is a tab on the profile, hidden from the front desk', function () {
        Volt::test('patients.show', ['patient' => $this->patient])->set('tab', 'plans')->assertSee('Treatment plans');

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->instance()->tabs()))->not->toContain('plans');
    });
});

it('shows on the patient timeline', function () {
    $plan = rctPlan();
    Carbon::setTestNow('2026-11-30 17:20');
    $this->plans->accept($plan, 'Patient herself');

    $titles = collect(app(PatientTimeline::class)->for($this->patient, $this->doctorUser))->pluck('title')->all();

    expect($titles)->toBe(['Plan accepted: Lower left RCT and crown', 'Treatment plan: Lower left RCT and crown (৳20,000)']);
});
