<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\User;
use App\Models\Visit;
use App\Services\BalanceService;
use App\Services\DaySummary;
use App\Support\Money;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 6 (docs/testing/test-plan.md): reception bills closed visits, takes
 * money (split, partial, advance), asks for a refund, reads dues and closes the day.
 * On the QA database, rolled back. A Saturday evening, after Dr. Nusrat has seen a patient.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(18, 30));
    $this->reception = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Receptionist))->firstOrFail();
    $this->actingAs($this->reception);
});

/** Dr. Nusrat sees her 17:00 patient: two treatments (36 and 37), visit closed. */
function billableVisit(): Visit
{
    $doctorUser = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Doctor))->firstOrFail();
    $a = Appointment::onDate(today())->where('status', AppointmentStatus::Confirmed)->whereNotNull('patient_id')
        ->whereHas('doctor.staff', fn ($q) => $q->where('user_id', $doctorUser->id))->orderBy('starts_at')->firstOrFail();
    app(CheckInAppointment::class)->handle($a);

    test()->actingAs($doctorUser);
    app(StartTreatment::class)->handle($a);
    $visit = Visit::query()->where('appointment_id', $a->id)->sole();
    $p = Procedure::active()->where('is_tooth_specific', true)->where('default_price', '>', 1000)->firstOrFail();
    app(RecordTreatment::class)->add($visit, ['procedure_id' => $p->id, 'tooth_number' => '36']);
    app(RecordTreatment::class)->add($visit, ['procedure_id' => $p->id, 'tooth_number' => '37']);
    app(CloseVisit::class)->handle($visit);
    test()->actingAs(test()->reception);

    return $visit->fresh();
}

function draftFor(Visit $visit): Invoice
{
    return app(InvoiceDrafts::class)->fromVisit($visit);
}

function issued(Visit $visit): Invoice
{
    return app(InvoiceDrafts::class)->issue(draftFor($visit));
}

describe('6.A bills', function () {
    it('6.1–6.2 lists the closed visit as ready, and its treatments become the bill\'s lines', function () {
        $visit = billableVisit();

        Volt::test('billing.ready-list')->assertSee($visit->patient->full_name)->call('makeBill', $visit->id)->assertHasNoErrors();

        $invoice = Invoice::query()->where('visit_id', $visit->id)->sole();
        expect($invoice->activeItems()->count())->toBe(2);
    });

    it('6.3 adds and removes lines on the draft', function () {
        $invoice = draftFor(billableVisit());
        $xray = Procedure::active()->where('is_tooth_specific', false)->firstOrFail();

        $c = Volt::test('billing.invoice', ['invoice' => $invoice])->set('line.procedure_id', (string) $xray->id)->call('addLine')->assertHasNoErrors();
        expect($invoice->activeItems()->count())->toBe(3);

        $c->call('removeLine', $invoice->activeItems()->latest('id')->value('id'))->assertHasNoErrors();
        expect($invoice->fresh()->activeItems()->count())->toBe(2);
    });

    it('6.4–6.6 issues with a discount inside the limit; a bigger one waits for a manager', function () {
        $invoice = draftFor(billableVisit());
        $line = $invoice->activeItems()->first();

        Volt::test('billing.invoice', ['invoice' => $invoice])->call('openDiscount', $line->id)
            ->set('discount.mode', 'percent')->set('discount.value', '50')->set('discount.reason', 'Staff family')->call('saveDiscount')->assertHasNoErrors()
            ->call('issue')->assertHasErrors('invoice');
        expect($invoice->fresh()->status->value)->toBe('draft');

        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->call('openDiscount', $line->id)
            ->set('discount.mode', 'percent')->set('discount.value', '5')->set('discount.reason', 'Regular patient')->call('saveDiscount')->assertHasNoErrors()
            ->call('issue')->assertHasNoErrors();

        $invoice->refresh();
        expect($invoice->status->value)->toBe('issued')->and($invoice->invoice_no)->toStartWith('INV')
            ->and($invoice->visit->billing_status->value)->toBe('billed');
        expect(fn () => app(InvoiceDrafts::class)->addItem($invoice, ['description' => 'Extra', 'qty' => 1, 'unit_price' => 100]))->toThrow(ValidationException::class);
    });

    it('6.7 never bills the same treatment twice', function () {
        $visit = billableVisit();
        issued($visit);

        expect(fn () => app(InvoiceDrafts::class)->fromVisit($visit->fresh()))->toThrow(ValidationException::class);
        expect(Visit::readyForBilling()->whereKey($visit->id)->exists())->toBeFalse();
    });

    it('6.8 makes a bill without a visit', function () {
        $patient = Patient::query()->firstOrFail();
        $consult = Procedure::active()->where('category', 'consultation')->first() ?? Procedure::active()->firstOrFail();

        Volt::test('patients.show', ['patient' => $patient])->call('newBill');
        $invoice = Invoice::query()->where('patient_id', $patient->id)->whereNull('visit_id')->latest('id')->firstOrFail();
        Volt::test('billing.invoice', ['invoice' => $invoice])->set('line.procedure_id', (string) $consult->id)->call('addLine')->call('issue')->assertHasNoErrors();

        expect($invoice->fresh()->status->value)->toBe('issued');
    });

    it('6.9 prints the bill with totals, paid and due', function () {
        $invoice = issued(billableVisit());

        $this->get(route('billing.invoice.print', $invoice))->assertOk()
            ->assertSee(setting('clinic.name'))->assertSee($invoice->invoice_no)->assertSee(Money::format($invoice->total));
    });
});

describe('6.B taking money', function () {
    it('6.10 takes the whole amount in cash: RV number, bill paid', function () {
        $invoice = issued(billableVisit());

        $c = Volt::test('billing.take-payment')->call('open', $invoice->patient_id, $invoice->id)->call('save')->assertHasNoErrors()->assertSee('RV-');
        expect($invoice->fresh()->status->value)->toBe('paid');
        expect(Receipt::query()->find($c->get('receiptId'))->voucher_no)->toStartWith('RV-');
    });

    it('6.11–6.12 splits cash and bKash on one receipt, and part-pays', function () {
        $invoice = issued(billableVisit());
        $part = Money::fromPaisa(intdiv(Money::toPaisa($invoice->balance), 2));
        $cash = Money::fromPaisa(Money::toPaisa($part) - 50000);

        $c = Volt::test('billing.take-payment')->call('open', $invoice->patient_id, $invoice->id)
            ->set('methods.0.amount', $cash)->call('addMethod')->set('methods.1.method', 'bkash')->set('methods.1.amount', '500')->set('methods.1.reference', 'TRX8K2J4M9')
            ->set("toBill.{$invoice->id}", $part)->call('save')->assertHasNoErrors();

        $receipt = Receipt::query()->find($c->get('receiptId'));
        expect($receipt->methods()->count())->toBe(2)
            ->and($invoice->fresh()->status->value)->toBe('partially_paid')
            ->and($invoice->fresh()->balance)->toBe(Money::fromPaisa(Money::toPaisa($invoice->balance) - Money::toPaisa($part)));
    });

    it('6.13 pays the oldest bill first, or the bills reception picks', function () {
        $patient = Patient::query()->whereHas('invoices', fn ($q) => $q->whereIn('status', ['issued', 'partially_paid']), '>=', 2)->firstOrFail();
        $open = $patient->invoices()->whereIn('status', ['issued', 'partially_paid'])->orderBy('invoice_date')->orderBy('id')->get();
        $oldest = $open->first();

        $c = Volt::test('billing.take-payment')->call('open', $patient->id)->set('methods.0.amount', '100')->call('save')->assertHasNoErrors();
        expect(Money::toPaisa($oldest->fresh()->balance))->toBe(Money::toPaisa($oldest->balance) - 10000);

        $newest = $open->last();
        Volt::test('billing.take-payment')->call('open', $patient->id)->set('mode', 'choose')->set('methods.0.amount', '100')->set("toBill.{$newest->id}", '100')->call('save')->assertHasNoErrors();
        expect(Money::toPaisa($newest->fresh()->balance))->toBe(Money::toPaisa($newest->balance) - 10000);
    });

    it('6.14 refuses bKash or card without a reference', function () {
        $invoice = issued(billableVisit());

        Volt::test('billing.take-payment')->call('open', $invoice->patient_id, $invoice->id)->set('methods.0.method', 'bkash')->set('methods.0.reference', '')
            ->call('save')->assertHasErrors();
        Volt::test('billing.take-payment')->call('open', $invoice->patient_id, $invoice->id)->set('methods.0.method', 'card')->set('methods.0.reference', '')
            ->call('save')->assertHasErrors();
    });

    it('6.15 prints the receipt with the amount in words', function () {
        $invoice = issued(billableVisit());
        $c = Volt::test('billing.take-payment')->call('open', $invoice->patient_id, $invoice->id)->call('save');
        $receipt = Receipt::query()->find($c->get('receiptId'));

        $this->get(route('billing.receipt.print', $receipt))->assertOk()->assertSee($receipt->voucher_no)->assertSee(Money::inWords($receipt->amount));
    });

    it('6.16–6.17 takes an advance, shows the credit and uses it on the next bill', function () {
        $visit = billableVisit();
        $patient = $visit->patient;
        $before = app(BalanceService::class)->forPatient($patient);

        Volt::test('billing.take-payment')->call('open', $patient->id)->set('mode', 'advance')->set('methods.0.amount', '2000')->call('save')->assertHasNoErrors();
        $after = app(BalanceService::class)->forPatient($patient->fresh());
        expect(Money::toPaisa($after['credit']) - Money::toPaisa($before['credit']))->toBe(200000);

        $invoice = issued($visit);
        Volt::test('billing.invoice', ['invoice' => $invoice])->call('useAdvance')->assertHasNoErrors();
        expect(Money::toPaisa($invoice->fresh()->balance))->toBe(max(0, Money::toPaisa($invoice->total) - Money::toPaisa($after['credit'])));

        Volt::test('patients.show', ['patient' => $patient])->set('tab', 'billing')->assertSee($invoice->invoice_no)->assertViewHas('balance', fn ($b) => is_array($b));
    });
});

describe('6.C refunds', function () {
    it('6.18 asks for a refund from credit; reception cannot approve it', function () {
        $patient = billableVisit()->patient;
        Volt::test('billing.take-payment')->call('open', $patient->id)->set('mode', 'advance')->set('methods.0.amount', '1000')->call('save');

        Volt::test('billing.refund-form')->call('open', $patient->id)->set('form.amount', '1000')->set('form.reason', 'Treatment postponed')->call('save')->assertHasNoErrors();

        $refund = Refund::query()->where('patient_id', $patient->id)->latest('id')->firstOrFail();
        expect($refund->status->value)->toBe('requested')
            ->and($this->reception->can('refunds.approve'))->toBeFalse();
    });
});

describe('6.D dues', function () {
    it('6.19–6.20 lists who owes what by age, linking to the patient', function () {
        $c = Volt::test('billing.dues')->assertOk()->assertSee('from old records');
        $owing = Invoice::query()->whereIn('status', ['issued', 'partially_paid'])->with('patient')->orderByDesc('balance')->firstOrFail();

        $c->set('search', $owing->patient->patient_code)->assertSee($owing->patient->full_name)->assertSee(route('patients.show', $owing->patient));
        Volt::test('billing.dues')->set('minAge', 31)->assertOk();
    });
});

describe('6.E closing the day', function () {
    it('6.21–6.24 shows the day by method, needs a note for a difference, closes, then refuses receipts that day', function () {
        $invoice = issued(billableVisit());
        Volt::test('billing.take-payment')->call('open', $invoice->patient_id, $invoice->id)->call('save')->assertHasNoErrors();

        $summary = app(DaySummary::class)->for(today());
        expect(Money::toPaisa($summary['expected']['cash']))->toBeGreaterThan(0);
        $counted = $summary['expected'];
        $counted['cash'] = Money::fromPaisa(Money::toPaisa($counted['cash']) - 10000);

        $c = Volt::test('closing.index')->assertSee(Money::format($summary['expected_total']))
            ->set('counted', $counted)->call('closeDay')->assertHasErrors('notes')
            ->set('notes', 'Short by 100, gave change twice')->call('closeDay')->assertHasNoErrors();

        $this->get(route('closing.print', today()->toDateString()))->assertOk()->assertSee('100');

        $other = issued(billableVisitOther());
        expect(fn () => app(RecordPayment::class)->handle($other->patient, ['methods' => [['method' => 'cash', 'amount' => '100']]]))
            ->toThrow(ValidationException::class, 'Ask a manager to reopen the day');

        $c->set('reopenReason', 'Counted wrong')->call('reopen')->assertForbidden();
    });
});

describe('6.F what reception cannot do', function () {
    it('6.26 cannot void a bill or a receipt', function () {
        $invoice = issued(billableVisit());
        $c = Volt::test('billing.take-payment')->call('open', $invoice->patient_id, $invoice->id)->call('save');

        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->assertDontSee('Void bill')->set('voidReason', 'Wrong patient')->call('voidInvoice')->assertForbidden();
        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->call('askVoidReceipt', $c->get('receiptId'))->assertForbidden();
    });

    it('6.27 cannot open expenses, financial reports or settlements', function () {
        foreach (['expenses.index', 'reports.income', 'reports.cash-flow', 'reports.adjustments', 'settlements.statements'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        $this->get(route('reports.collection'))->assertOk();
    });
});

/** Another of today's Saturday patients, with another doctor if there is one, else the next of Dr. Nusrat's. */
function billableVisitOther(): Visit
{
    return billableVisit();
}
