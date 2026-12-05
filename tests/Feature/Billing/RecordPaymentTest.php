<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->actingAs($this->cashier = User::factory()->create());
    $this->patient = Patient::factory()->create();
    $this->pay = app(RecordPayment::class);
});

afterEach(fn () => Carbon::setTestNow());

/** An issued bill of the given total for the patient, dated as given. */
function bill(Patient $patient, string $total, string $date = '2026-11-30'): Invoice
{
    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone($patient);
    $invoice->update(['invoice_date' => $date]);
    $drafts->addItem($invoice, ['description' => 'Treatment', 'unit_price' => $total]);

    return $drafts->issue($invoice);
}

function paymentErrors(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $e) {
        return array_map(fn ($m) => $m[0], $e->errors());
    }

    return [];
}

describe('acceptance', function () {
    it('takes 1,000 cash + 500 bKash on a 3,000 bill: one RV, two method lines, 1,500 due', function () {
        $invoice = bill($this->patient, '3000');

        $receipt = $this->pay->handle($this->patient, [
            'methods' => [['method' => 'cash', 'amount' => '1000'], ['method' => 'bkash', 'amount' => '500', 'reference' => 'TRX8K2']],
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '1500']],
        ]);

        expect($receipt->voucher_no)->toBe('RV-2026-000001')
            ->and($receipt->amount)->toBe('1500.00')
            ->and($receipt->received_by)->toBe($this->cashier->id)
            ->and($receipt->methods->map(fn ($m) => [$m->method, $m->amount, $m->reference])->all())->toBe([
                [PaymentMethod::Cash, '1000.00', null], [PaymentMethod::Bkash, '500.00', 'TRX8K2'],
            ])
            ->and(Receipt::count())->toBe(1)
            ->and($invoice->fresh()->balance)->toBe('1500.00')
            ->and($invoice->fresh()->paid_total)->toBe('1500.00')
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::PartiallyPaid);
    });

    it('pays the oldest bills first when none is chosen: 2,000 → 1,500 + 500', function () {
        $newer = bill($this->patient, '1000', '2026-11-20');
        $older = bill($this->patient, '1500', '2026-11-10');

        $receipt = $this->pay->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '2000']]]);

        expect($receipt->allocations->map(fn ($a) => [$a->invoice_id, $a->amount])->all())->toBe([
            [$older->id, '1500.00'], [$newer->id, '500.00'],
        ])
            ->and($older->fresh()->status)->toBe(InvoiceStatus::Paid)
            ->and($newer->fresh()->balance)->toBe('500.00')
            ->and($newer->fresh()->status)->toBe(InvoiceStatus::PartiallyPaid);
    });
});

describe('allocation rules', function () {
    it('keeps what is left over as the patient\'s credit', function () {
        $invoice = bill($this->patient, '1000');

        $receipt = $this->pay->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '1500']]]);

        expect($receipt->allocations->sum(fn ($a) => (float) $a->amount))->toEqual(1000)
            ->and($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
            ->and($invoice->fresh()->balance)->toBe('0.00');
    });

    it('takes an advance when there is no bill yet', function () {
        $receipt = $this->pay->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '500']]]);

        expect($receipt->allocations)->toBeEmpty()->and($receipt->amount)->toBe('500.00');
    });

    it('never pays a bill beyond what is due, nor more than was received', function () {
        $invoice = bill($this->patient, '1000');
        $invoice->forceFill(['invoice_no' => 'INV-2026-000001'])->save();

        expect(paymentErrors(fn () => $this->pay->handle($this->patient, [
            'methods' => [['method' => 'cash', 'amount' => '2000']],
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '1200']],
        ])))->toBe(['allocations.0.amount' => 'INV-2026-000001 has only ৳1,000 due.'])
            ->and(paymentErrors(fn () => $this->pay->handle($this->patient, [
                'methods' => [['method' => 'cash', 'amount' => '500']],
                'allocations' => [['invoice_id' => $invoice->id, 'amount' => '800']],
            ])))->toBe(['allocations' => 'The amounts for the bills add up to more than the ৳500 received.'])
            ->and(Receipt::count())->toBe(0);
    });

    it('only pays issued, unpaid bills of the same patient', function (Closure $makeInvoice) {
        $invoice = $makeInvoice($this->patient);

        expect(paymentErrors(fn () => $this->pay->handle($this->patient, [
            'methods' => [['method' => 'cash', 'amount' => '100']],
            'allocations' => [['invoice_id' => $invoice->id, 'amount' => '100']],
        ])))->toBe(['allocations.0.invoice_id' => 'Choose an unpaid bill of this patient.']);
    })->with([
        'someone else\'s bill' => [fn () => bill(Patient::factory()->create(), '1000')],
        'a draft' => [fn (Patient $p) => app(InvoiceDrafts::class)->standalone($p)],
        'a paid bill' => [function (Patient $p) {
            $i = bill($p, '100');
            app(RecordPayment::class)->handle($p, ['methods' => [['method' => 'cash', 'amount' => '100']]]);

            return $i->fresh();
        }],
    ]);
});

describe('input', function () {
    it('needs a reference for every method except cash', function (string $method) {
        expect(paymentErrors(fn () => $this->pay->handle($this->patient, ['methods' => [['method' => $method, 'amount' => '500']]])))
            ->toHaveKey('methods.0.reference');
    })->with(['bkash', 'nagad', 'card', 'bank']);

    it('ignores blank method rows and reads amounts as typed', function () {
        $receipt = $this->pay->handle($this->patient, ['methods' => [
            ['method' => 'cash', 'amount' => ' 1,000 '], ['method' => 'bkash', 'amount' => '', 'reference' => ''],
        ]]);

        expect($receipt->amount)->toBe('1000.00')->and($receipt->methods)->toHaveCount(1);
    });

    it('rejects nothing received, bad amounts, unknown methods and future dates', function (array $input, string $field) {
        expect(paymentErrors(fn () => $this->pay->handle($this->patient, $input)))->toHaveKey($field);
    })->with([
        'no money' => [['methods' => []], 'methods'],
        'zero' => [['methods' => [['method' => 'cash', 'amount' => '0']]], 'methods.0.amount'],
        'not money' => [['methods' => [['method' => 'cash', 'amount' => 'abc']]], 'methods.0.amount'],
        'unknown method' => [['methods' => [['method' => 'cheque', 'amount' => '100']]], 'methods.0.method'],
        'future date' => [['methods' => [['method' => 'cash', 'amount' => '100']], 'receipt_date' => '2026-12-05'], 'receipt_date'],
    ]);

    it('numbers receipts one after another, keeping an old voucher number when given', function () {
        $a = $this->pay->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '100']], 'legacy_voucher_no' => '4521']);
        $b = $this->pay->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '100']]]);

        expect([$a->voucher_no, $b->voucher_no])->toBe(['RV-2026-000001', 'RV-2026-000002'])
            ->and($a->legacy_voucher_no)->toBe('4521');
    });
});
