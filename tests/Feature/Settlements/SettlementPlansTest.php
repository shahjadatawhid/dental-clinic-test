<?php

use App\Actions\Settlements\SavePlan;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Procedure;
use App\Models\Settlement;
use App\Models\SettlementPlan;
use App\Models\User;
use App\Settlements\Presets;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->doctor = Doctor::factory()->create();
    $this->save = app(SavePlan::class);
    $this->preset = fn (string $key, array $more = []) => [...Presets::all()[$key]['form'], 'preset' => $key, 'effective_from' => '2025-01-01', ...$more];
});

it('saves a plan from a preset with its rules', function () {
    $plan = $this->save->handle($this->doctor, ($this->preset)('half_after_costs'));

    expect($plan->rules)->toHaveCount(1)
        ->and($plan->rules[0]->only(['type', 'rate']))->toBe(['type' => 'percent', 'rate' => '50.00'])
        ->and($plan->only(['basis', 'lab_cost', 'materials', 'payment_charges', 'shared_costs']))
        ->toBe(['basis' => 'collected', 'lab_cost' => 'shared', 'materials' => 'shared', 'payment_charges' => 'clinic', 'shared_costs' => 'shared'])
        ->and($plan->summary())->toBe('50% after lab work, materials used, shared clinic costs');
});

it('keeps every kind of rule', function () {
    $ortho = Procedure::factory()->create(['name' => 'Braces fitting']);
    $extraction = Procedure::factory()->create(['name' => 'Extraction']);

    $plan = $this->save->handle($this->doctor, ($this->preset)('commission', [
        'percent' => '35',
        'overrides' => [['category' => 'orthodontic', 'procedure_id' => '', 'rate' => '25'], ['category' => '', 'procedure_id' => (string) $ortho->id, 'rate' => '20']],
        'per_visit' => '100',
        'per_procedure' => [['procedure_id' => (string) $extraction->id, 'amount' => '500']],
        'salary' => '10,000', 'salary_per' => 'month',
        'minimum_amount' => '20000', 'minimum_per' => 'month',
        'scope' => 'except', 'scope_categories' => ['consultation'],
    ]));

    expect($plan->rules->map(fn ($r) => [$r->type, $r->category, $r->procedure_id, $r->rate, $r->amount, $r->per])->all())->toBe([
        ['percent', null, null, '35.00', null, null],
        ['percent', 'orthodontic', null, '25.00', null, null],
        ['percent', null, $ortho->id, '20.00', null, null],
        ['per_visit', null, null, null, '100.00', null],
        ['per_procedure', null, $extraction->id, null, '500.00', null],
        ['per_period', null, null, null, '10000.00', 'month'],
    ])
        ->and($plan->minimum_amount)->toBe('20000.00')
        ->and($plan->covers('consultation'))->toBeFalse()
        ->and($plan->covers('surgery'))->toBeTrue();
});

it('starts a new version from a later date and leaves the old one as it was', function () {
    $first = $this->save->handle($this->doctor, ($this->preset)('commission'));
    $second = $this->save->handle($this->doctor, ($this->preset)('commission', ['percent' => '40', 'effective_from' => '2025-03-01']));

    expect($first->fresh()->effective_to->toDateString())->toBe('2025-02-28')
        ->and($first->fresh()->rules[0]->rate)->toBe('30.00')
        ->and(SettlementPlan::for($this->doctor->id, Carbon::parse('2025-02-15'))->id)->toBe($first->id)
        ->and(SettlementPlan::for($this->doctor->id, Carbon::parse('2025-03-01'))->id)->toBe($second->id)
        ->and(SettlementPlan::for($this->doctor->id, Carbon::parse('2024-12-31')))->toBeNull();
});

it('corrects the latest version in place when saved from the same date', function () {
    $this->save->handle($this->doctor, ($this->preset)('commission'));
    $this->save->handle($this->doctor, ($this->preset)('commission', ['percent' => '32']));

    expect(SettlementPlan::query()->count())->toBe(1)
        ->and(SettlementPlan::query()->sole()->rules()->sole()->rate)->toBe('32.00');
});

it('refuses a change dated before the latest version', function () {
    $this->save->handle($this->doctor, ($this->preset)('commission', ['effective_from' => '2025-03-01']));

    $this->save->handle($this->doctor, ($this->preset)('commission', ['effective_from' => '2025-02-01']));
})->throws(ValidationException::class, 'A plan from 1 Mar 2025 already exists');

it('refuses a change inside a period that is already approved or paid', function () {
    $this->save->handle($this->doctor, ($this->preset)('commission'));
    $statement = Settlement::query()->forceCreate([
        'settlement_no' => 'ST-2025-000001', 'doctor_id' => $this->doctor->id, 'period_start' => '2025-03-01', 'period_end' => '2025-03-31',
        'status' => 'approved', 'income' => '0.00', 'deductions_shared' => '0.00', 'deductions_doctor' => '0.00', 'share' => '0.00',
        'adjustments' => '0.00', 'payable' => '0.00', 'clinic_part' => '0.00',
    ]);

    expect(fn () => $this->save->handle($this->doctor, ($this->preset)('commission', ['effective_from' => '2025-03-15'])))
        ->toThrow(ValidationException::class, 'Statements up to 31 Mar 2025 are approved or paid');
    expect($this->save->handle($this->doctor, ($this->preset)('commission', ['effective_from' => '2025-04-01']))->effective_from->toDateString())->toBe('2025-04-01');

    // A draft or a voided statement can still be worked out again, so it doesn't block.
    $statement->forceFill(['status' => 'void'])->save();
    expect($this->save->handle($this->doctor, ($this->preset)('commission', ['effective_from' => '2025-04-10']))->effective_from->toDateString())->toBe('2025-04-10');
});

it('refuses plans that make no sense', function (array $more, string $message) {
    expect(fn () => $this->save->handle($this->doctor, ($this->preset)('commission', $more)))->toThrow(ValidationException::class, $message);
})->with([
    'nothing for the doctor' => [['percent' => null], 'gives the doctor nothing'],
    'over 100%' => [['percent' => '120'], 'percent'],
    'exceptions without a usual rate' => [['percent' => null, 'salary' => '1000', 'overrides' => [['category' => 'surgery', 'procedure_id' => '', 'rate' => '20']]], 'usual percentage'],
    'the same exception twice' => [['overrides' => [['category' => 'surgery', 'procedure_id' => '', 'rate' => '20'], ['category' => 'surgery', 'procedure_id' => '', 'rate' => '25']]], 'listed twice'],
    'a scope with no categories' => [['scope' => 'only', 'scope_categories' => []], 'at least one category'],
]);

it('is for those who prepare settlements', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    $this->save->handle($this->doctor, ($this->preset)('commission'));
})->throws(AuthorizationException::class);

describe('the screens', function () {
    it('lists every doctor with today\'s plan', function () {
        $other = Doctor::factory()->create();
        $this->save->handle($this->doctor, ($this->preset)('salary'));

        $this->get(route('settlements.plans'))->assertOk()
            ->assertSee($this->doctor->name)->assertSee('৳40,000 a month')
            ->assertSee($other->name)->assertSee('No plan');
    });

    it('fills the form from a preset and saves', function () {
        Volt::test('settlements.plan', ['doctor' => $this->doctor])
            ->call('applyPreset', 'salary_or_commission')
            ->assertSet('form.percent', '30')->assertSet('form.minimum_amount', '40000')
            ->set('form.effective_from', '2025-01-01')
            ->call('save')
            ->assertSee('Plan saved, in force from 1 Jan 2025.')
            ->assertSee('30% · at least ৳40,000 a month');
    });

    it('shows errors next to the form', function () {
        Volt::test('settlements.plan', ['doctor' => $this->doctor])
            ->call('applyPreset', 'per_procedure')->call('save')
            ->assertHasErrors('form.percent');   // an empty procedure row is dropped, leaving nothing for the doctor
    });

    it('lets the manager look but not change', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('settlements.plan', $this->doctor))->assertOk()->assertDontSee('Save plan');
    });
});
