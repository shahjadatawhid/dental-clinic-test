<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\User;
use App\Services\BalanceService;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->create());
    $this->patient = Patient::factory()->create();
    $this->balances = app(BalanceService::class);
    $this->drafts = app(InvoiceDrafts::class);
});

afterEach(fn () => Carbon::setTestNow());

function billFor(Patient $patient, array $lines, bool $issue = true): Invoice
{
    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone($patient);
    foreach ($lines as [$price, $qty]) {
        $drafts->addItem($invoice, ['description' => 'Item', 'unit_price' => $price, 'qty' => $qty]);
    }

    return $issue ? $drafts->issue($invoice) : $invoice->fresh();
}

describe('one bill', function () {
    it('adds up lines with quantities, leaving out voided lines', function () {
        $invoice = billFor($this->patient, [['1500.50', 1], ['250', 3]], issue: false);
        $invoice->items()->first()->forceFill(['status' => InvoiceItemStatus::Void])->save();

        $this->balances->refreshInvoice($invoice);

        expect([$invoice->subtotal, $invoice->total, $invoice->balance])->toBe(['750.00', '750.00', '750.00']);
    });

    it('counts line discounts', function () {
        $invoice = billFor($this->patient, [['1000', 2]], issue: false);
        $invoice->items()->first()->forceFill(['discount_amount' => '150.50'])->save();

        $this->balances->refreshInvoice($invoice);

        expect([$invoice->subtotal, $invoice->discount_total, $invoice->total])->toBe(['2000.00', '150.50', '1849.50']);
    });

    it('moves an issued bill from Unpaid to Partly paid to Paid as money comes in', function () {
        $invoice = billFor($this->patient, [['1000', 1]]);
        $pay = fn (string $amount) => app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => $amount]]]);

        expect($invoice->status)->toBe(InvoiceStatus::Issued);
        $pay('400');
        expect($invoice->fresh()->status)->toBe(InvoiceStatus::PartiallyPaid)->and($invoice->fresh()->balance)->toBe('600.00');
        $pay('600');
        expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)->and($invoice->fresh()->balance)->toBe('0.00');
    });

    it('ignores money from a void receipt', function () {
        $invoice = billFor($this->patient, [['1000', 1]]);
        $receipt = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '1000']]]);

        $receipt->forceFill(['status' => ReceiptStatus::Void])->save();
        $this->balances->refreshInvoice($invoice);

        expect($invoice->paid_total)->toBe('0.00')->and($invoice->status)->toBe(InvoiceStatus::Issued);
    });

    it('leaves drafts and void bills in their state', function () {
        $draft = billFor($this->patient, [['500', 1]], issue: false);
        expect($this->balances->refreshInvoice($draft)->status)->toBe(InvoiceStatus::Draft);

        $void = billFor($this->patient, [['500', 1]]);
        $void->forceFill(['status' => InvoiceStatus::Void])->save();
        expect($this->balances->refreshInvoice($void)->status)->toBe(InvoiceStatus::Void);
    });
});

describe('a patient', function () {
    it('owes the unpaid bills, less any advance', function () {
        billFor($this->patient, [['3000', 1]]);
        billFor($this->patient, [['1000', 1]]);
        billFor($this->patient, [['9999', 1]], issue: false); // draft: not owed yet
        app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '1500']]]);

        expect($this->balances->forPatient($this->patient))->toBe(['due' => '2500.00', 'credit' => '0.00', 'net' => '2500.00']);
    });

    it('keeps overpayments and advances as credit', function () {
        billFor($this->patient, [['1000', 1]]);
        app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '1500']]]);

        expect($this->balances->forPatient($this->patient))->toBe(['due' => '0.00', 'credit' => '500.00', 'net' => '-500.00']);
    });

    it('is all zero for a new patient and never counts another patient', function () {
        billFor(Patient::factory()->create(), [['1000', 1]]);

        expect($this->balances->forPatient($this->patient))->toBe(['due' => '0.00', 'credit' => '0.00', 'net' => '0.00']);
    });

    it('drops a void receipt from the credit', function () {
        $receipt = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '700']]]);
        $receipt->forceFill(['status' => ReceiptStatus::Void])->save();

        expect($this->balances->forPatient($this->patient)['credit'])->toBe('0.00');
    });
});
