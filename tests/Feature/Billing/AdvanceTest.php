<?php

use App\Actions\Billing\ApplyCredit;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\CollectionReport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 11:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $this->pay = app(RecordPayment::class);
    $this->apply = app(ApplyCredit::class);
    $this->balances = app(BalanceService::class);
});

afterEach(fn () => Carbon::setTestNow());

function advBill(string $amount, string $date = '2026-12-03'): Invoice
{
    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone(test()->patient);
    $invoice->forceFill(['invoice_date' => $date])->save();
    $drafts->addItem($invoice, ['description' => 'Treatment', 'unit_price' => $amount]);

    return $drafts->issue($invoice);
}

function advCash(string $amount, bool $asAdvance = false, string $date = '2026-12-03')
{
    return test()->pay->handle(test()->patient, ['methods' => [['method' => 'cash', 'amount' => $amount]], 'as_advance' => $asAdvance, 'receipt_date' => $date]);
}

it('🧪 keeps a deposit as advance even with an old bill unpaid, and uses it on a bill later', function () {
    $old = advBill('1000', '2026-11-20');

    $deposit = advCash('5000', asAdvance: true);
    expect($deposit->allocations)->toBeEmpty()
        ->and($old->fresh()->balance)->toBe('1000.00')
        ->and($this->balances->forPatient($this->patient))->toBe(['due' => '1000.00', 'credit' => '5000.00', 'net' => '-4000.00']);

    Carbon::setTestNow('2026-12-10 12:00');
    $rct = advBill('8000', '2026-12-10');
    $applied = $this->apply->handle($this->patient, $rct);

    expect($applied)->toBe('5000.00')
        ->and($rct->fresh())->paid_total->toBe('5000.00')->balance->toBe('3000.00')->status->toBe(InvoiceStatus::PartiallyPaid)
        ->and($old->fresh()->balance)->toBe('1000.00') // only the chosen bill
        ->and($this->balances->forPatient($this->patient)['credit'])->toBe('0.00')
        ->and($deposit->fresh()->receipt_date->toDateString())->toBe('2026-12-03')
        ->and(Activity::where('event', 'credit_applied')->exists())->toBeTrue();
});

it('uses the oldest money first and pays the oldest bills first, never beyond what is due', function () {
    $r1 = advCash('300', asAdvance: true, date: '2026-12-01');
    $r2 = advCash('900', asAdvance: true, date: '2026-12-02');
    $b1 = advBill('500', '2026-12-02');
    $b2 = advBill('400', '2026-12-03');

    expect($this->apply->handle($this->patient))->toBe('900.00');

    $alloc = PaymentAllocation::orderBy('id')->get()->map(fn ($a) => [$a->receipt->voucher_no, $a->invoice_id, $a->amount])->all();
    expect($alloc)->toBe([
        [$r1->voucher_no, $b1->id, '300.00'],
        [$r2->voucher_no, $b1->id, '200.00'],
        [$r2->voucher_no, $b2->id, '400.00'],
    ])->and($this->balances->forPatient($this->patient)['credit'])->toBe('300.00');
});

it('uses only part of the advance when asked', function () {
    advCash('1000', asAdvance: true);
    $bill = advBill('800');

    expect($this->apply->handle($this->patient, $bill, '250'))->toBe('250.00')
        ->and($bill->fresh()->balance)->toBe('550.00')
        ->and(fn () => $this->apply->handle($this->patient, $bill, '5000'))->toThrow(ValidationException::class, 'Only ৳750');
});

it('adds to an existing line when the same receipt pays the same bill again', function () {
    advBill('1000');
    $receipt = advCash('1500'); // 1,000 pays the bill, 500 stays as advance

    // Using the advance on a new bill in two steps adds to one allocation line.
    $second = advBill('700');
    $this->apply->handle($this->patient, $second, '200');
    $this->apply->handle($this->patient, $second, '300');

    expect(PaymentAllocation::where('receipt_id', $receipt->id)->where('invoice_id', $second->id)->sole()->amount)->toBe('500.00')
        ->and($second->fresh()->balance)->toBe('200.00');
});

it('says so when there is no advance or nothing due', function () {
    advBill('500');
    expect(fn () => $this->apply->handle($this->patient))->toThrow(ValidationException::class, 'no advance');

    advCash('500'); // pays the bill
    advCash('200', asAdvance: true);
    expect(fn () => $this->apply->handle($this->patient))->toThrow(ValidationException::class, 'no unpaid bill');
});

it('is for staff who take payments', function () {
    advCash('500', asAdvance: true);
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

    expect(fn () => $this->apply->handle($this->patient))->toThrow(AuthorizationException::class);
});

it('does not change the day\'s collection: no new money comes in', function () {
    advCash('2000', asAdvance: true);
    $before = app(CollectionReport::class)->between(Carbon::parse('2026-12-03'), Carbon::parse('2026-12-03'));
    $this->apply->handle($this->patient, advBill('1500'));

    expect(app(CollectionReport::class)->between(Carbon::parse('2026-12-03'), Carbon::parse('2026-12-03')))->toEqual($before);
});

describe('screens', function () {
    it('takes a payment as advance from the payment form', function () {
        advBill('1000');

        Volt::test('billing.take-payment')
            ->call('open', $this->patient->id)
            ->set('methods.0.amount', '3000')
            ->set('mode', 'advance')
            ->assertViewHas('allocated', '0.00')
            ->assertViewHas('credit', '3000.00')
            ->call('save')
            ->assertHasNoErrors();

        expect($this->balances->forPatient($this->patient))->toMatchArray(['due' => '1000.00', 'credit' => '3000.00']);
    });

    it('uses the advance from the bill', function () {
        advCash('600', asAdvance: true);
        $bill = advBill('1000');

        Volt::test('billing.invoice', ['invoice' => $bill])
            ->assertSee('Use advance (৳600)')
            ->call('useAdvance')
            ->assertDontSee('Use advance');

        expect($bill->fresh()->balance)->toBe('400.00');
    });

    it('uses the advance from the patient\'s billing tab', function () {
        advCash('600', asAdvance: true);
        advBill('1000');

        Volt::test('patients.show', ['patient' => $this->patient])
            ->set('tab', 'billing')
            ->assertSee('Use advance on bills')
            ->call('applyCredit')
            ->assertSee('৳600 of the advance used on the oldest bills.');
    });
});
