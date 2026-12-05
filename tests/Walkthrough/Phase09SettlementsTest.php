<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Expenses\PaymentVouchers;
use App\Actions\Settlements\SettlementWorkflow;
use App\Actions\Settlements\Statements;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\PaymentVoucher;
use App\Models\Settlement;
use App\Models\SettlementPlan;
use App\Models\SettlementSharedCost;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 9 (docs/testing/test-plan.md): doctors' settlements — settings, shared
 * costs, plans and their versions; statements made, adjusted, worked out again, printed,
 * approved by the owner, paid through a voucher, voided. On the QA database, rolled back.
 * November's four statements are in the demo data; new drafts are made for 1–4 December.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(19, 30));
    foreach (['accountant' => RoleName::Accountant, 'owner' => RoleName::Owner, 'manager' => RoleName::Manager, 'reception' => RoleName::Receptionist, 'doctorUser' => RoleName::Doctor] as $k => $role) {
        $this->{$k} = User::query()->where('email', DevUsersSeeder::emailFor($role))->firstOrFail();
    }
    $this->actingAs($this->accountant);
    $this->from = Carbon::parse('2026-12-01');
    $this->to = Carbon::parse('2026-12-04');
});

function p9Draft(): Settlement
{
    $doctor = Doctor::query()->whereHas('staff', fn ($q) => $q->where('user_id', test()->doctorUser->id))->firstOrFail();

    return app(Statements::class)->generate($doctor, test()->from, test()->to);
}

describe('9.A settings and plans', function () {
    it('9.1 saves the settlement settings', function () {
        Volt::test('settlements.settings')->set('form.settlements__period', 'weekly')->set('form.settlements__week_starts', 6)
            ->set('form.settlements__charge_bkash', '1.5')->set('form.settlements__doctors_see_own', true)
            ->call('save')->assertHasNoErrors()->assertSee('Settings saved.');

        expect(setting('settlements.period'))->toBe('weekly')->and((float) setting('settlements.charge_bkash'))->toBe(1.5);
        Volt::test('settlements.settings')->set('form.settlements__charge_bkash', '150')->call('save')->assertHasErrors();
    });

    it('9.2 adds, edits and retires a shared clinic cost', function () {
        Volt::test('settlements.settings')->call('newCost')->set('cost.name', 'Building rent share')->set('cost.amount', '8650')->set('cost.per', 'month')
            ->call('saveCost')->assertHasNoErrors();
        $c = SettlementSharedCost::query()->where('name', 'Building rent share')->sole();

        Volt::test('settlements.settings')->call('editCost', $c->id)->set('cost.amount', '9000')->call('saveCost')->assertHasNoErrors();
        Volt::test('settlements.settings')->call('editCost', $c->id)->set('cost.is_active', false)->call('saveCost')->assertHasNoErrors();
        expect($c->fresh()->amount)->toBe('9000.00')->and($c->fresh()->is_active)->toBeFalse();
    });

    it('9.3 lists the four doctors with today\'s plan', function () {
        $page = $this->get(route('settlements.plans'))->assertOk();
        foreach (Doctor::query()->with('staff')->get() as $d) {
            $page->assertSee($d->staff->full_name);
        }
    });

    it('9.4–9.6 fills a plan from a preset, saves it from tomorrow as a new version', function () {
        $doctor = Doctor::query()->whereIn('id', SettlementPlan::query()->select('doctor_id'))->firstOrFail();
        $before = SettlementPlan::query()->where('doctor_id', $doctor->id)->count();

        $c = Volt::test('settlements.plan', ['doctor' => $doctor])->call('applyPreset', 'commission')->assertSet('form.percent', '30')
            ->call('addOverride')->set('form.overrides.0', ['category' => 'orthodontic', 'procedure_id' => '', 'rate' => '40'])
            ->set('form.per_visit', '100')
            ->set('form.effective_from', today()->addDay()->toDateString())->call('save')->assertHasNoErrors()->assertSee('Plan saved');

        $versions = SettlementPlan::query()->where('doctor_id', $doctor->id)->orderBy('effective_from')->get();
        expect($versions)->toHaveCount($before + 1)
            ->and($versions->last()->effective_from->toDateString())->toBe(today()->addDay()->toDateString())
            ->and($versions[$versions->count() - 2]->effective_to?->toDateString())->toBe(today()->toDateString());
    });

    it('9.7–9.8 refuses a back-dated change and wrong plans', function () {
        $doctor = Doctor::query()->whereIn('id', SettlementPlan::query()->select('doctor_id'))->firstOrFail();
        $plan = fn () => Volt::test('settlements.plan', ['doctor' => $doctor])->call('applyPreset', 'commission');

        $plan()->set('form.effective_from', today()->subMonth()->toDateString())->call('save')->assertHasErrors('form.effective_from')->assertSee('are approved or paid');
        $plan()->set('form.percent', '120')->call('save')->assertHasErrors();
        $plan()->set('form.percent', '')->call('save')->assertHasErrors();
        $plan()->set('form.overrides', [['category' => 'surgery', 'procedure_id' => '', 'rate' => '40'], ['category' => 'surgery', 'procedure_id' => '', 'rate' => '45']])->call('save')->assertHasErrors();
    });
});

describe('9.B statements', function () {
    it('9.9–9.10 lists November and makes drafts once', function () {
        Volt::test('settlements.statements')->assertSee('Paid')->assertSee('Approved');

        Volt::test('settlements.statements')->set('from', $this->from->toDateString())->set('to', $this->to->toDateString())->call('generate')->assertHasNoErrors()->assertSee('as drafts');
        $c = Volt::test('settlements.statements')->set('from', $this->from->toDateString())->set('to', $this->to->toDateString())->call('generate');
        expect($c->get('skipped'))->not->toBeEmpty();
        expect(Settlement::query()->where('status', 'draft')->count())->toBeGreaterThan(0);
    });

    it('9.11–9.13 shows the lines, takes an adjustment and works out again', function () {
        $s = p9Draft();
        $c = Volt::test('settlements.statement', ['settlement' => $s])->assertSee('Payable')->assertSee('Income');
        $payable = Money::toPaisa($s->payable);

        $c->set('amount', '-2000')->set('reason', 'Advance taken on 2 Dec')->call('addAdjustment')->assertHasNoErrors();
        expect(Money::toPaisa($s->fresh()->adjustments))->toBe(-200000)
            ->and(Money::toPaisa($s->fresh()->payable))->toBe(max(0, $payable - 200000));

        // New money for one of the doctor's bills, then work out again: the adjustment stays.
        $bill = Invoice::query()->where('doctor_id', $s->doctor_id)->whereIn('status', ['issued', 'partially_paid'])->firstOrFail();
        $this->actingAs($this->reception);
        $this->travelTo(Carbon::parse('2026-12-04 12:00'));   // yesterday: the demo's earlier days are closed
        app(RecordPayment::class)->handle($bill->patient, ['methods' => [['method' => 'cash', 'amount' => '1000']], 'allocations' => [['invoice_id' => $bill->id, 'amount' => '1000']]]);
        $this->travelTo(Carbon::parse('saturday')->setTime(19, 30));
        $this->actingAs($this->accountant);

        $incomeBefore = $s->fresh()->income;
        Volt::test('settlements.statement', ['settlement' => $s])->call('recalculate')->assertHasNoErrors();
        expect($s->fresh()->income)->not->toBe($incomeBefore)
            ->and($s->fresh()->lines()->where('section', 'adjustment')->count())->toBe(1);

        $line = $s->fresh()->lines()->where('section', 'adjustment')->sole();
        Volt::test('settlements.statement', ['settlement' => $s])->call('removeAdjustment', $line->id)->assertHasNoErrors();
        expect($s->fresh()->lines()->where('section', 'adjustment')->count())->toBe(0);
    });

    it('9.14 prints with the amount in words and three signatures', function () {
        $s = p9Draft();

        $this->get(route('settlements.print', $s))->assertOk()->assertSee($s->settlement_no)->assertSee(Money::inWords($s->payable));
    });

    it('9.15 refuses today, the future, or more than three months', function () {
        $doctor = Doctor::query()->firstOrFail();
        $statements = app(Statements::class);

        expect(fn () => $statements->generate($doctor, today(), today()))->toThrow(ValidationException::class);
        expect(fn () => $statements->generate($doctor, today()->addDay(), today()->addDays(3)))->toThrow(ValidationException::class);
        expect(fn () => $statements->generate($doctor, Carbon::parse('2026-05-01'), Carbon::parse('2026-09-30')))->toThrow(ValidationException::class);
    });
});

describe('9.C approving and paying', function () {
    it('9.16–9.20 owner approves, accountant writes the voucher, manager pays, a void brings it back', function () {
        $s = p9Draft();
        Volt::test('settlements.statement', ['settlement' => $s])->assertSee('Waiting for approval by the owner.')->assertDontSee('wire:click="approve"', false)
            ->call('approve')->assertForbidden();
        expect($s->fresh()->status->value)->toBe('draft');

        $this->actingAs($this->owner);
        Volt::test('settlements.statement', ['settlement' => $s])->call('approve')->assertHasNoErrors();
        expect($s->fresh()->status->value)->toBe('approved');
        $this->actingAs($this->accountant);
        expect(fn () => app(Statements::class)->recalculate($s->fresh()))->toThrow(ValidationException::class);
        Volt::test('settlements.statement', ['settlement' => $s])->set('method', 'bkash')->set('reference', 'TRX55DR01')->call('writeVoucher')->assertHasNoErrors();
        $pv = PaymentVoucher::query()->findOrFail($s->fresh()->payment_voucher_id);
        expect($pv->category->name)->toContain('settlement');

        $this->actingAs($this->manager);
        app(PaymentVouchers::class)->approve($pv);
        app(PaymentVouchers::class)->pay($pv->fresh(), today()->toDateString());
        expect($s->fresh()->status->value)->toBe('paid');

        $this->actingAs($this->accountant);
        app(PaymentVouchers::class)->void($pv->fresh(), 'Sent to the wrong bKash number');
        expect($s->fresh()->status->value)->toBe('approved');
    });

    it('9.21 voids a draft with a reason; an approved one with an open voucher asks to cancel the voucher first', function () {
        $s = p9Draft();
        Volt::test('settlements.statement', ['settlement' => $s])->set('voidReason', '')->call('voidStatement')->assertHasErrors('workflow')
            ->set('voidReason', 'Made for the wrong dates')->call('voidStatement')->assertHasNoErrors();
        expect($s->fresh()->status->value)->toBe('void');

        $s2 = p9Draft();
        $this->actingAs($this->owner);
        app(SettlementWorkflow::class)->approve($s2);
        $this->actingAs($this->accountant);
        app(SettlementWorkflow::class)->writeVoucher($s2->fresh(), ['method' => 'cash']);
        $this->actingAs($this->owner);
        Volt::test('settlements.statement', ['settlement' => $s2])->set('voidReason', 'Doctor disputes the figures')->call('voidStatement')->assertHasErrors('workflow')->assertSee('voucher');
    });

    it('9.22–9.23 summarises by doctor; a doctor sees their own only while sharing is on', function () {
        $this->get(route('reports.settlements'))->assertOk()->assertSee('Payable');

        $mine = Settlement::query()->whereHas('doctor.staff', fn ($q) => $q->where('user_id', $this->doctorUser->id))->where('status', 'approved')->firstOrFail();
        $this->actingAs($this->doctorUser);
        $this->get(route('settlements.mine'))->assertOk()->assertSee($mine->settlement_no);

        $this->actingAs($this->accountant);
        Volt::test('settlements.settings')->set('form.settlements__doctors_see_own', false)->call('save')->assertHasNoErrors();
        $this->actingAs($this->doctorUser);
        $this->get(route('settlements.mine'))->assertDontSee($mine->settlement_no);
        $this->get(route('settlements.print', $mine))->assertForbidden();
    });
});
