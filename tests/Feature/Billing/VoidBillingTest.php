<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\BillingStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use App\Services\BalanceService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->actingAs($this->manager = User::factory()->withRole(RoleName::Manager)->create());
    $this->patient = Patient::factory()->create();
    $this->void = app(VoidBilling::class);

    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone($this->patient);
    $drafts->addItem($invoice, ['description' => 'Root canal', 'unit_price' => '3000']);
    $this->invoice = $drafts->issue($invoice);
});

afterEach(fn () => Carbon::setTestNow());

function payCash(Patient $p, string $amount): Receipt
{
    return app(RecordPayment::class)->handle($p, ['methods' => [['method' => 'cash', 'amount' => $amount]]]);
}

describe('voiding a receipt', function () {
    it('restores the bill\'s balance and keeps the RV number, marked void', function () {
        $receipt = payCash($this->patient, '1000');
        expect($this->invoice->fresh()->balance)->toBe('2000.00');

        $this->void->receipt($receipt, 'Entered twice by mistake');

        $receipt = $receipt->fresh();
        expect($receipt->status)->toBe(ReceiptStatus::Void)
            ->and($receipt->voucher_no)->toBe('RV-2026-000001')
            ->and($receipt->void_reason)->toBe('Entered twice by mistake')
            ->and($receipt->voided_by)->toBe($this->manager->id)
            ->and($receipt->allocations)->toHaveCount(1) // kept for the history
            ->and($this->invoice->fresh()->balance)->toBe('3000.00')
            ->and($this->invoice->fresh()->status)->toBe(InvoiceStatus::Issued)
            ->and(Activity::where('event', 'voided')->sole()->properties['reason'])->toBe('Entered twice by mistake');

        // The next receipt gets the next number; the voided one is never reused.
        expect(payCash($this->patient, '500')->voucher_no)->toBe('RV-2026-000002');
    });

    it('drops an advance from the patient\'s credit', function () {
        $advance = payCash(Patient::factory()->create(), '700');

        $this->void->receipt($advance, 'Patient changed mind');

        expect(app(BalanceService::class)->forPatient($advance->patient)['credit'])->toBe('0.00');
    });

    it('needs a reason and happens once', function () {
        $receipt = payCash($this->patient, '1000');

        expect(fn () => $this->void->receipt($receipt, 'no'))->toThrow(ValidationException::class, 'Say why');
        $this->void->receipt($receipt, 'Entered twice');
        expect(fn () => $this->void->receipt($receipt, 'Entered twice'))->toThrow(ValidationException::class, 'already void');
    });
});

describe('voiding a bill', function () {
    it('voids an unpaid bill, keeping its number', function () {
        $this->void->invoice($this->invoice, 'Wrong patient chosen');

        expect($this->invoice->fresh())
            ->status->toBe(InvoiceStatus::Void)
            ->invoice_no->toBe('INV-2026-000001')
            ->void_reason->toBe('Wrong patient chosen')
            ->and(app(BalanceService::class)->forPatient($this->patient)['due'])->toBe('0.00');
    });

    it('refuses while money is on it, until those receipts are voided', function () {
        $receipt = payCash($this->patient, '1000');

        expect(fn () => $this->void->invoice($this->invoice, 'Wrong patient'))->toThrow(ValidationException::class, '৳1,000 has been paid on this bill');

        $this->void->receipt($receipt, 'Wrong patient');
        expect($this->void->invoice($this->invoice, 'Wrong patient')->status)->toBe(InvoiceStatus::Void);
    });

    it('lets the visit\'s treatments be billed again', function () {
        $doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
        $doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $doctorUser->id]))->create();
        $this->actingAs($doctorUser);
        $visit = Visit::factory()->for($doctor)->for($this->patient)->create();
        app(RecordTreatment::class)->add($visit, ['procedure_id' => Procedure::factory()->create()->id]);
        app(CloseVisit::class)->handle($visit);
        $this->actingAs($this->manager);

        $bill = app(InvoiceDrafts::class)->issue(app(InvoiceDrafts::class)->fromVisit($visit));
        expect($visit->fresh()->billing_status)->toBe(BillingStatus::Billed);

        $this->void->invoice($bill, 'Prices were wrong');
        expect($visit->fresh()->billing_status)->toBe(BillingStatus::Ready)
            ->and(app(InvoiceDrafts::class)->unbilledTreatments($visit))->toHaveCount(1);
    });
});

describe('on the bill page', function () {
    it('voids a receipt and the bill with reasons', function () {
        $receipt = payCash($this->patient, '1000');

        Volt::test('billing.invoice', ['invoice' => $this->invoice->fresh()])
            ->call('askVoidReceipt', $receipt->id)
            ->call('voidReceipt')->assertHasErrors('voidReason')
            ->set('voidReason', 'Entered twice')
            ->call('voidReceipt')->assertHasNoErrors()
            ->set('voidReason', 'Wrong patient chosen')
            ->call('voidInvoice')->assertHasNoErrors()
            ->assertSee('Void: Wrong patient chosen')
            ->assertDontSee(__('Take payment'));
    });

    it('offers voiding only with the right permissions', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create()); // no void rights

        Volt::test('billing.invoice', ['invoice' => $this->invoice])
            ->assertDontSee(__('Void bill'))
            ->set('voidReason', 'Trying anyway')
            ->call('voidInvoice')->assertForbidden();
    });
});
