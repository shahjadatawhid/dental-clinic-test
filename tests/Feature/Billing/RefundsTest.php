<?php

use App\Actions\Billing\ApplyCredit;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\Refunds;
use App\Actions\Billing\VoidBilling;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RefundStatus;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\DaySummary;
use App\Services\DuesReport;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// Nusrat paid a ৳5,000 deposit for an RCT, then decided against it.
beforeEach(function () {
    Carbon::setTestNow('2026-12-05 11:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->reception = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Shirin']);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Mitu']);
    $this->actingAs($this->reception);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $this->deposit = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '5000']], 'as_advance' => true]);
    $this->refunds = app(Refunds::class);
    $this->balances = app(BalanceService::class);
});

afterEach(fn () => Carbon::setTestNow());

function askRefund(string $amount = '5000', array $extra = []): Refund
{
    return test()->refunds->request(test()->patient, ['receipt_id' => test()->deposit->id, 'amount' => $amount, 'method' => 'cash', 'reason' => 'Decided against the RCT', ...$extra]);
}

it('🧪 asks, approves into a voucher, pays out, and the day\'s cash goes down', function () {
    $refund = askRefund();
    expect($refund->status)->toBe(RefundStatus::Requested)
        ->and($this->balances->forPatient($this->patient)['credit'])->toBe('0.00'); // held at once

    $this->actingAs($this->manager);
    $refund = $this->refunds->approve($refund);
    $pv = $refund->voucher;
    expect($refund->status)->toBe(RefundStatus::Approved)
        ->and($pv->status)->toBe(PaymentVoucherStatus::Draft)
        ->and($pv->amount)->toBe('5000.00')
        ->and($pv->category->code)->toBe(ExpenseCategory::REFUND)
        ->and($pv->payee_name)->toBe('Nusrat Jahan ('.$this->patient->patient_code.')')
        ->and($pv->source->is($refund))->toBeTrue();

    $vouchers = app(PaymentVouchers::class);
    $vouchers->approve($pv);
    $vouchers->pay($pv);

    expect($refund->fresh()->status)->toBe(RefundStatus::Paid)
        ->and(app(DaySummary::class)->for(today())['expected']['cash'])->toBe('0.00') // 5,000 in, 5,000 out
        ->and(Activity::whereIn('event', ['refund_requested', 'refund_approved'])->count())->toBe(2);
});

it('refunds part of a receipt and never more than is free', function () {
    askRefund('2000');

    expect($this->balances->forPatient($this->patient)['credit'])->toBe('3000.00')
        ->and(fn () => askRefund('3500'))->toThrow(ValidationException::class, 'Only ৳3,000')
        ->and(askRefund('3000')->amount)->toBe('3000.00')
        ->and(fn () => askRefund('1'))->toThrow(ValidationException::class, 'Nothing is free');
});

it('does not refund money that is on a bill', function () {
    $drafts = app(InvoiceDrafts::class);
    $bill = $drafts->standalone($this->patient);
    $drafts->addItem($bill, ['description' => 'Consultation', 'unit_price' => '5000']);
    $drafts->issue($bill);
    app(ApplyCredit::class)->handle($this->patient);

    expect(fn () => askRefund('100'))->toThrow(ValidationException::class, 'Nothing is free');
});

it('keeps held money off bills: the advance can\'t be used twice', function () {
    askRefund('5000');
    $drafts = app(InvoiceDrafts::class);
    $bill = $drafts->standalone($this->patient);
    $drafts->addItem($bill, ['description' => 'Consultation', 'unit_price' => '500']);
    $drafts->issue($bill);

    expect(fn () => app(ApplyCredit::class)->handle($this->patient))->toThrow(ValidationException::class, 'no advance');
});

it('gives the money back to credit when rejected or when its voucher is voided', function () {
    $this->actingAs($this->manager);
    $first = askRefund('1000');
    expect(fn () => $this->refunds->reject($first, ''))->toThrow(ValidationException::class);
    $this->refunds->reject($first, 'Treatment will still be done');
    expect($first->fresh()->status)->toBe(RefundStatus::Rejected)
        ->and($this->balances->forPatient($this->patient)['credit'])->toBe('5000.00');

    $second = $this->refunds->approve(askRefund('2000'));
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    app(PaymentVouchers::class)->void($second->voucher, 'Patient changed their mind');

    expect($second->fresh())->status->toBe(RefundStatus::Cancelled)->decision_note->toContain('Patient changed their mind')
        ->and($this->balances->forPatient($this->patient)['credit'])->toBe('5000.00');
});

it('decides once, by those who may approve', function () {
    $refund = askRefund();
    expect(fn () => $this->refunds->approve($refund))->toThrow(AuthorizationException::class);

    $this->actingAs($this->manager);
    $this->refunds->approve($refund);
    expect(fn () => $this->refunds->approve($refund))->toThrow(ValidationException::class, 'already approved')
        ->and(fn () => $this->refunds->reject($refund, 'No'))->toThrow(ValidationException::class);
});

it('needs a reference before a bKash refund is paid out', function () {
    $this->actingAs($this->manager);
    $refund = $this->refunds->approve(askRefund('500', ['method' => 'bkash']));
    $vouchers = app(PaymentVouchers::class);
    $vouchers->approve($refund->voucher);

    expect(fn () => $vouchers->pay($refund->voucher))->toThrow(ValidationException::class, 'transaction reference');
});

it('stops the receipt being voided while money from it is being refunded', function () {
    askRefund('1000');
    $this->actingAs($this->manager);

    expect(fn () => app(VoidBilling::class)->receipt($this->deposit, 'Wrong patient'))->toThrow(ValidationException::class, 'being refunded');
});

it('asks for the needed details', function () {
    expect(fn () => askRefund('500', ['reason' => '']))->toThrow(ValidationException::class, 'why the money')
        ->and(fn () => $this->refunds->request($this->patient, ['receipt_id' => Receipt::factory()->create()->id, 'amount' => '1', 'method' => 'cash', 'reason' => 'x x x']))
        ->toThrow(ValidationException::class, 'Nothing is free');
});

describe('screens', function () {
    it('asks for a refund from the patient\'s Billing tab', function () {
        Volt::test('billing.refund-form')
            ->call('open', $this->patient->id)
            ->assertSet('form.amount', '5000.00')
            ->assertSee($this->deposit->voucher_no)
            ->set('form.amount', '1500')
            ->set('form.reason', 'Paid twice')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Refund of ৳1,500 asked for');

        Volt::test('patients.show', ['patient' => $this->patient])->set('tab', 'billing')->assertSee('Refund');
    });

    it('lists waiting refunds and lets the manager approve or reject', function () {
        $a = askRefund('1000');
        askRefund('500', ['reason' => 'Overpaid']);

        $this->actingAs($this->manager);
        Volt::test('billing.refunds')
            ->assertSee('Waiting (2)')
            ->assertSee('Decided against the RCT')
            ->call('approve', $a->id)
            ->assertSee('Approved. Pay it out with voucher PV-2026-000001.');

        Volt::test('billing.refunds')
            ->call('askReject', Refund::where('reason', 'Overpaid')->sole()->id)
            ->set('rejectReason', 'Not overpaid')
            ->call('reject')
            ->assertSee('the money is the patient\'s credit again');
    });

    it('shows the front desk the list without approve buttons', function () {
        askRefund();

        Volt::test('billing.refunds')->assertSee('Decided against the RCT')->assertDontSee('wire:click="approve(', false);
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
        $this->get(route('billing.refunds'))->assertForbidden();
    });
});

it('shows only the free advance in the dues list', function () {
    $drafts = app(InvoiceDrafts::class);
    $bill = $drafts->standalone($this->patient);
    $drafts->addItem($bill, ['description' => 'Consultation', 'unit_price' => '500']);
    $drafts->issue($bill);
    askRefund('4000');

    $row = collect(app(DuesReport::class)->asOf(today())['rows'])->firstWhere('patient.id', $this->patient->id);
    expect($row['due'])->toBe('500.00')->and($row['credit'])->toBe('1000.00');
});
