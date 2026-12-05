<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Billing\Discounts;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\Refunds;
use App\Actions\Closing\CloseDay;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\DailyClosing;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Visit;
use App\Services\DaySummary;
use App\Services\DuplicatePatients;
use App\Support\Money;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 7 (docs/testing/test-plan.md): the manager approves discounts, refunds
 * and write-offs, voids bills and receipts, reopens a day, merges duplicate patients,
 * pays expenses and reads the reports. On the QA database, rolled back.
 * A Saturday evening, after Dr. Nusrat has seen a patient.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(18, 45));
    Storage::fake('local');
    Storage::fake(config('filesystems.default'));
    $this->manager = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Manager))->firstOrFail();
    $this->reception = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Receptionist))->firstOrFail();
    $this->actingAs($this->manager);
});

/** Dr. Nusrat's next patient today, treated (36 and 37) and the visit closed; then a draft bill by reception. */
function p7Draft(): Invoice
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
    $invoice = app(InvoiceDrafts::class)->fromVisit($visit->fresh());
    test()->actingAs(test()->manager);

    return $invoice;
}

function p7Issued(): Invoice
{
    return app(InvoiceDrafts::class)->issue(p7Draft());
}

function p7Pay(Invoice $invoice, string $amount, bool $advance = false): Receipt
{
    return app(RecordPayment::class)->handle($invoice->patient, [
        'methods' => [['method' => 'cash', 'amount' => $amount]],
        'allocations' => $advance ? null : [['invoice_id' => $invoice->id, 'amount' => $amount]],
        'as_advance' => $advance,
    ]);
}

describe('7.A bills and money', function () {
    it('7.1 approves a big discount so reception can issue the bill', function () {
        $invoice = p7Draft();
        $this->actingAs($this->reception);
        app(Discounts::class)->onLine($invoice->activeItems()->first(), ['percent' => '40', 'reason' => 'Hardship']);
        expect(fn () => app(InvoiceDrafts::class)->issue($invoice->fresh()))->toThrow(ValidationException::class);

        $this->actingAs($this->manager);
        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->call('approveDiscount')->assertHasNoErrors();

        $this->actingAs($this->reception);
        expect(app(InvoiceDrafts::class)->issue($invoice->fresh())->status->value)->toBe('issued');
    });

    it('7.2 voids an unpaid bill with a reason; the visit waits for a bill again', function () {
        $invoice = p7Issued();

        Volt::test('billing.invoice', ['invoice' => $invoice])->set('voidReason', '')->call('voidInvoice')->assertHasErrors('voidReason')
            ->set('voidReason', 'Billed the wrong patient')->call('voidInvoice')->assertHasNoErrors();

        $invoice->refresh();
        expect($invoice->status->value)->toBe('void')->and($invoice->invoice_no)->not->toBeNull()
            ->and(Visit::readyForBilling()->whereKey($invoice->visit_id)->exists())->toBeTrue();
    });

    it('7.3–7.4 will not void a paid bill; voiding the receipt brings the due back', function () {
        $invoice = p7Issued();
        $receipt = p7Pay($invoice, '1000');

        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->set('voidReason', 'Wrong bill')->call('voidInvoice')->assertHasErrors('voidReason');

        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->call('askVoidReceipt', $receipt->id)
            ->set('voidReason', 'Entered twice')->call('voidReceipt')->assertHasNoErrors();
        expect($receipt->fresh()->status->value)->toBe('void')
            ->and($invoice->fresh()->balance)->toBe($invoice->total)
            ->and($invoice->fresh()->status->value)->toBe('issued');
    });

    it('7.5 approves a refund (a draft voucher appears) and rejects another', function () {
        $invoice = p7Issued();
        p7Pay($invoice, '3000', advance: true);
        $this->actingAs($this->reception);
        $refunds = app(Refunds::class);
        $receiptId = Receipt::query()->where('patient_id', $invoice->patient_id)->latest('id')->value('id');
        $one = $refunds->request($invoice->patient, ['receipt_id' => $receiptId, 'amount' => '1000', 'method' => 'cash', 'reason' => 'Treatment postponed']);
        $two = $refunds->request($invoice->patient, ['receipt_id' => $receiptId, 'amount' => '500', 'method' => 'cash', 'reason' => 'Changed mind']);
        $this->actingAs($this->manager);

        Volt::test('billing.refunds')->assertSee($invoice->patient->full_name)->call('approve', $one->id)->assertHasNoErrors()->assertSee('PV');
        expect($one->fresh()->status->value)->toBe('approved')->and($one->fresh()->voucher->status->value)->toBe('draft');

        Volt::test('billing.refunds')->call('askReject', $two->id)->set('rejectReason', 'Not agreed with patient')->call('reject')->assertHasNoErrors();
        expect($two->fresh()->status->value)->toBe('rejected');
    });

    it('7.6 writes off what will not be paid', function () {
        $invoice = p7Issued();
        p7Pay($invoice, Money::fromPaisa(Money::toPaisa($invoice->total) - 30000));

        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->call('openWriteOff')->assertSet('writeOffAmount', '300.00')
            ->set('writeOffReason', 'Patient moved abroad')->call('requestWriteOff')->assertHasNoErrors();
        $wo = $invoice->writeOffs()->sole();
        Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])->call('approveWriteOff', $wo->id)->assertHasNoErrors();

        expect($invoice->fresh()->balance)->toBe('0.00')->and($invoice->fresh()->status->value)->toBe('written_off');
    });

    it('7.7 reopens a closed day with a reason, takes money again and closes it again', function () {
        $invoice = p7Issued();
        $this->actingAs($this->reception);
        app(CloseDay::class)->handle(today(), app(DaySummary::class)->for(today())['expected'], null);
        expect(fn () => p7Pay($invoice, '100'))->toThrow(ValidationException::class);

        $this->actingAs($this->manager);
        Volt::test('closing.index')->set('reopenReason', '')->call('reopen')->assertHasErrors('reopenReason')
            ->set('reopenReason', 'A payment came after closing')->call('reopen')->assertHasNoErrors();

        p7Pay($invoice, '100');
        $this->actingAs($this->reception);
        app(CloseDay::class)->handle(today(), app(DaySummary::class)->for(today())['expected'], null);
        expect(DailyClosing::query()->whereDate('closing_date', today())->sole()->isClosed())->toBeTrue();
    });
});

describe('7.B merging patients', function () {
    it('7.8–7.9 lists possible duplicates and merges a group; the old code opens the kept record', function () {
        $groups = app(DuplicatePatients::class)->groups();
        expect($groups)->not->toBeEmpty();
        $this->get(route('patients.duplicates'))->assertOk()->assertSee('Same');

        $group = collect($groups)->first(fn ($g) => count($g['patients']) === 2);
        [$keep, $old] = collect($group['patients'])->pluck('id')->all();
        $key = $group['key'] ?? array_search($group, $groups, true);
        $oldPatient = Patient::query()->find($old);
        $oldVisits = $oldPatient->visits()->count();
        $keepVisits = Patient::query()->find($keep)->visits()->count();

        Volt::test('patients.duplicates')->set("keep.{$key}", $keep)->set("reason.{$key}", 'Registered twice by mistake')
            ->call('merge', (string) $key, [$keep, $old])->assertHasNoErrors()->assertSee('Merged into');

        expect($oldPatient->fresh()->merged_into_id)->toBe($keep)
            ->and(Patient::query()->find($keep)->visits()->count())->toBe($keepVisits + $oldVisits);
        $this->get(route('patients.show', $old))->assertRedirect(route('patients.show', $keep));
    });

    it('7.10 marks a group as different people and stops showing it', function () {
        $group = collect(app(DuplicatePatients::class)->groups())->first(fn ($g) => count($g['patients']) === 2);
        $ids = collect($group['patients'])->pluck('id')->all();

        Volt::test('patients.duplicates')->call('different', $ids)->assertSee('different people');

        $still = collect(app(DuplicatePatients::class)->groups())->contains(fn ($g) => collect($g['patients'])->pluck('id')->sort()->values()->all() === collect($ids)->sort()->values()->all());
        expect($still)->toBeFalse();
    });

    it('7.11 merges from the patient\'s profile', function () {
        [$dup, $keep] = Patient::query()->whereNull('merged_into_id')->doesntHave('visits')->limit(2)->get()->all();

        $this->get(route('patients.show', $dup))->assertSee('Merge duplicate');
        Volt::test('patients.merge', ['duplicate' => $dup])->set('keepId', $keep->id)->set('reason', 'Same person, new phone')
            ->call('merge')->assertHasNoErrors()->assertRedirect(route('patients.show', $keep->id));
        expect($dup->fresh()->merged_into_id)->toBe($keep->id);
    });
});

describe('7.C expenses', function () {
    it('7.12–7.14 drafts a voucher with a bill photo, approves and pays it, and the cash shows in the day', function () {
        $before = app(DaySummary::class)->for(today());
        $category = ExpenseCategory::query()->where('is_active', true)->whereNull('code')->firstOrFail();

        Volt::test('expenses.voucher-form')->call('open')
            ->set('payeeMode', 'typed')->set('form.payee_name', 'Rahman Electric')->set('form.expense_category_id', (string) $category->id)
            ->set('form.amount', '1200')->set('form.method', 'cash')->set('form.description', 'Fan repair, waiting room')
            ->set('bill', UploadedFile::fake()->image('bill.jpg'))
            ->call('save')->assertHasNoErrors();
        $pv = PaymentVoucher::query()->where('payee_name', 'Rahman Electric')->sole();
        expect($pv->status->value)->toBe('draft');

        Volt::test('expenses.voucher', ['voucher' => $pv])->call('approve')->assertHasNoErrors()
            ->set('paidOn', today()->toDateString())->call('pay')->assertHasNoErrors();
        $pv->refresh();
        expect($pv->status->value)->toBe('paid')->and($pv->voucher_no)->toStartWith('PV');

        $after = app(DaySummary::class)->for(today());
        expect(json_encode($after))->not->toBe(json_encode($before));

        $this->get(route('expenses.voucher.print', $pv))->assertOk()->assertSee($pv->voucher_no)->assertSee('Rahman Electric');
        $this->get(route('expenses.voucher.bill', $pv))->assertOk();
    });

    it('7.15–7.16 filters vouchers by status and reads expenses by category and payee', function () {
        foreach (['open', 'paid', 'void', 'all'] as $status) {
            Volt::test('expenses.vouchers')->set('status', $status)->assertOk();
        }
        Volt::test('expenses.index')->assertOk()->set('groupBy', 'payee')->assertOk();
        $this->get(route('expenses.index'))->assertOk();
    });
});

describe('7.D reports', function () {
    it('7.17–7.24 opens every report and exports', function () {
        foreach (['collection', 'appointments', 'income', 'cash-flow', 'adjustments', 'follow-ups', 'labs', 'stock', 'settlements'] as $r) {
            $this->get(route('reports.'.$r))->assertOk();
        }
        $this->get(route('reports.collection.export', ['from' => today()->startOfMonth()->toDateString(), 'to' => today()->toDateString()]))->assertOk()->assertDownload();
        $this->get(route('billing.dues.export'))->assertOk();
        $this->get(route('reports.labs'))->assertDontSee('Lab charge');
    });
});

describe('7.E what the manager cannot do', function () {
    it('7.25 cannot close the books, see lab costs or make settlements', function () {
        expect($this->manager->can('periods.manage'))->toBeFalse()
            ->and($this->manager->can('lab.view_cost'))->toBeFalse()
            ->and($this->manager->can('settlements.create'))->toBeFalse();
        $this->get(route('closing.periods'))->assertForbidden();
        $this->get(route('lab.bills'))->assertForbidden();
    });
});
