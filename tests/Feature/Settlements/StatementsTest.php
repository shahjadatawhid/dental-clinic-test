<?php

use App\Actions\Settlements\SavePlan;
use App\Actions\Settlements\SettlementSetup;
use App\Actions\Settlements\Statements;
use App\Enums\RoleName;
use App\Enums\SettlementStatus;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use App\Models\Settlement;
use App\Models\User;
use App\Settlements\Presets;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// Dr. Rahman on 30% commission; a 2,000 filling paid on 6 Jan 2025.
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->doctor = Doctor::factory()->create();
    $this->filling = Procedure::factory()->create(['name' => 'Filling', 'category' => 'restorative']);
    $this->plan = fn (Doctor $d, array $more = []) => app(SavePlan::class)->handle($d, [...Presets::all()['commission']['form'], 'lab_cost' => 'clinic', 'effective_from' => '2025-01-01', ...$more]);
    $this->paid = function (Doctor $d, string $date, string $amount) {
        Model::unguard();
        $invoice = Invoice::query()->create(['patient_id' => Patient::factory()->create()->id, 'invoice_date' => $date, 'status' => 'paid', 'invoice_no' => 'INV-'.uniqid(), 'total' => $amount, 'subtotal' => $amount]);
        InvoiceItem::query()->create(['invoice_id' => $invoice->id, 'doctor_id' => $d->id, 'procedure_id' => $this->filling->id, 'description' => 'Filling', 'qty' => 1, 'unit_price' => $amount, 'line_total' => $amount]);
        $receipt = Receipt::query()->create(['voucher_no' => 'RV-'.uniqid(), 'patient_id' => $invoice->patient_id, 'receipt_date' => $date, 'amount' => $amount, 'status' => 'issued']);
        ReceiptMethod::query()->create(['receipt_id' => $receipt->id, 'method' => 'cash', 'amount' => $amount]);
        PaymentAllocation::query()->create(['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => $amount]);
        Model::reguard();
    };
    ($this->plan)($this->doctor);
    ($this->paid)($this->doctor, '2025-01-06', '2000');
    $this->statements = app(Statements::class);
    $this->jan = fn (Doctor $d) => $this->statements->generate($d, Carbon::parse('2025-01-01'), Carbon::parse('2025-01-31'));
});

it('makes a numbered draft with its lines and totals', function () {
    $s = ($this->jan)($this->doctor);

    expect($s->settlement_no)->toBe('ST-2025-00001')
        ->and($s->status)->toBe(SettlementStatus::Draft)
        ->and($s->income)->toBe('2000.00')
        ->and($s->share)->toBe('600.00')
        ->and($s->payable)->toBe('600.00')
        ->and($s->clinic_part)->toBe('1400.00')
        ->and($s->lines()->pluck('section')->all())->toBe(['income', 'share'])
        ->and($s->lines()->where('section', 'income')->sole()->source)->toBeInstanceOf(InvoiceItem::class)
        ->and(Activity::query()->where('event', 'generated')->where('subject_id', $s->id)->exists())->toBeTrue();
});

it('never lets two live statements of a doctor overlap', function () {
    $first = ($this->jan)($this->doctor);

    expect(fn () => $this->statements->generate($this->doctor, Carbon::parse('2025-01-25'), Carbon::parse('2025-02-05')))
        ->toThrow(ValidationException::class, 'already has ST-2025-00001');

    $first->forceFill(['status' => SettlementStatus::Void])->save();
    expect(($this->jan)($this->doctor)->settlement_no)->toBe('ST-2025-00002');
});

it('only covers days that are over, at most three months', function (string $from, string $to, string $message) {
    expect(fn () => $this->statements->generate($this->doctor, Carbon::parse($from), Carbon::parse($to)))->toThrow(ValidationException::class, $message);
})->with([
    'ending today' => [fn () => today()->subDays(3)->toDateString(), fn () => today()->toDateString(), 'days that are over'],
    'backwards' => ['2025-01-31', '2025-01-01', 'before the start date'],
    'too long' => ['2025-01-01', '2025-06-30', 'three months'],
]);

it('makes drafts for every doctor with a plan, skipping those already done', function () {
    $other = Doctor::factory()->create();
    ($this->plan)($other);
    Doctor::factory()->create();   // no plan: left out

    $first = $this->statements->generateAll(Carbon::parse('2025-01-01'), Carbon::parse('2025-01-31'));
    $again = $this->statements->generateAll(Carbon::parse('2025-01-01'), Carbon::parse('2025-01-31'));

    expect($first['made'])->toHaveCount(2)
        ->and($again['made'])->toBe([])
        ->and($again['skipped'])->toHaveCount(2);
});

it('works a draft out again, keeping adjustments made by hand', function () {
    $s = ($this->jan)($this->doctor);
    $this->statements->addAdjustment($s, '-200', 'Advance taken on 10 Jan');
    ($this->paid)($this->doctor, '2025-01-20', '1000');   // a payment recorded late

    $s = $this->statements->recalculate($s);

    expect($s->income)->toBe('3000.00')
        ->and($s->share)->toBe('900.00')
        ->and($s->adjustments)->toBe('-200.00')
        ->and($s->payable)->toBe('700.00');
});

it('adds and removes adjustments with a reason', function () {
    $s = ($this->jan)($this->doctor);

    $line = $this->statements->addAdjustment($s, '500', 'Bonus for Eid');
    expect($s->fresh()->payable)->toBe('1100.00')
        ->and(fn () => $this->statements->addAdjustment($s, '0', 'Nothing'))->toThrow(ValidationException::class, 'other than zero')
        ->and(fn () => $this->statements->addAdjustment($s, '100', ''))->toThrow(ValidationException::class, 'Say what');

    $this->statements->removeAdjustment($line);
    expect($s->fresh()->payable)->toBe('600.00');
});

it('changes nothing once a statement is no longer a draft', function () {
    $s = ($this->jan)($this->doctor);
    $s->forceFill(['status' => SettlementStatus::Approved])->save();

    $this->statements->recalculate($s);
})->throws(ValidationException::class, 'can no longer change');

it('stops a plan version used by a statement from being corrected in place', function () {
    ($this->jan)($this->doctor);

    ($this->plan)($this->doctor, ['percent' => '35']);
})->throws(ValidationException::class, 'Statements have been made with this version');

it('suggests the last whole week or month', function () {
    Carbon::setTestNow('2025-01-15 10:00');   // a Wednesday

    expect(array_map(fn ($d) => $d->toDateString(), Statements::lastPeriod()))->toBe(['2024-12-01', '2024-12-31']);
    app(SettlementSetup::class)->saveSettings(['settlements.period' => 'weekly', 'settlements.week_starts' => 6]);
    expect(array_map(fn ($d) => $d->toDateString(), Statements::lastPeriod()))->toBe(['2025-01-04', '2025-01-10']);

    Carbon::setTestNow();
});

describe('the screens', function () {
    it('makes a statement for one doctor and opens it', function () {
        $component = Volt::test('settlements.statements')
            ->set('for', (string) $this->doctor->id)->set('from', '2025-01-01')->set('to', '2025-01-31')->call('generate');

        $component->assertRedirect(route('settlements.statement', Settlement::query()->sole()));
    });

    it('makes drafts for everyone and lists them', function () {
        Volt::test('settlements.statements')->set('from', '2025-01-01')->set('to', '2025-01-31')->call('generate')
            ->assertSee('One statement made as a draft.')->assertSee('ST-2025-00001')->assertSee('৳600');
    });

    it('shows the statement line by line and takes adjustments', function () {
        $s = ($this->jan)($this->doctor);

        Volt::test('settlements.statement', ['settlement' => $s])
            ->assertSee('Income')->assertSee('30% of')->assertSee('৳1,400')
            ->set('amount', '-100')->set('reason', 'Advance')->call('addAdjustment')
            ->assertSee('Adjustment added.')->assertSee('৳500');
    });

    it('lets the manager look but not make or change', function () {
        $s = ($this->jan)($this->doctor);
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('settlements.statements'))->assertOk()->assertDontSee('Make drafts');
        $this->get(route('settlements.statement', $s))->assertOk()->assertDontSee('Work out again');
    });

    it('is closed to the receptionist', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('settlements.statements'))->assertForbidden();
    });
});
