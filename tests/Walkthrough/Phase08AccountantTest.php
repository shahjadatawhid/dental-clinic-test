<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\Refunds;
use App\Actions\Billing\WriteOffs;
use App\Actions\Closing\AccountingPeriods;
use App\Actions\Closing\CloseDay;
use App\Actions\Closing\ReopenDay;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\RoleName;
use App\Models\DailyClosing;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Models\Visit;
use App\Models\WriteOff;
use App\Services\DaySummary;
use App\Support\Money;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 8 (docs/testing/test-plan.md): the accountant enters old dues, keeps
 * expense vouchers, closes and reopens a month, approves refunds and write-offs, pays the
 * labs and reads the money reports. On the QA database, rolled back.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(19, 0));
    $this->accountant = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Accountant))->firstOrFail();
    $this->manager = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Manager))->firstOrFail();
    $this->reception = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Receptionist))->firstOrFail();
    $this->actingAs($this->accountant);
});

function p8Voucher(array $more = []): PaymentVoucher
{
    return app(PaymentVouchers::class)->create([
        'voucher_date' => today()->toDateString(), 'payee_name' => 'Dhaka Stationers',
        'expense_category_id' => ExpenseCategory::query()->where('is_active', true)->whereNull('code')->value('id'),
        'amount' => '850', 'method' => 'cash', 'description' => 'Printer paper', ...$more,
    ]);
}

it('8.1 adds old dues as an OB bill that shows in dues, and refuses the same twice', function () {
    $patient = Patient::query()->whereDoesntHave('invoices', fn ($q) => $q->where('kind', Invoice::KIND_OPENING_BALANCE))->firstOrFail();
    $input = ['amount' => '4500', 'as_of' => '2025-12-31', 'source_ref' => 'Old ledger p. 42', 'notes' => ''];

    Volt::test('patients.show', ['patient' => $patient])->set('tab', 'billing')->call('openOpeningBalance')->set('opening', $input)->call('saveOpeningBalance')->assertHasNoErrors()->assertSee('OB-');
    Volt::test('patients.show', ['patient' => $patient])->call('openOpeningBalance')->set('opening', $input)->call('saveOpeningBalance')->assertHasErrors();

    expect($patient->invoices()->where('kind', Invoice::KIND_OPENING_BALANCE)->sole()->invoice_no)->toStartWith('OB-');
    Volt::test('billing.dues')->set('search', $patient->patient_code)->assertSee('৳4,500 from old records');
});

it('8.2–8.4 drafts and edits a voucher, cannot approve it, pays it once approved, and voids with a reason', function () {
    Volt::test('expenses.voucher-form')->call('open')->set('payeeMode', 'typed')->set('form.payee_name', 'Dhaka Stationers')
        ->set('form.expense_category_id', (string) ExpenseCategory::query()->where('is_active', true)->whereNull('code')->value('id'))
        ->set('form.amount', '850')->set('form.description', 'Printer paper')->call('save')->assertHasNoErrors();
    $pv = PaymentVoucher::query()->where('payee_name', 'Dhaka Stationers')->sole();

    Volt::test('expenses.voucher-form')->call('open', $pv->id)->set('form.amount', '900')->call('save')->assertHasNoErrors();
    expect($pv->fresh()->amount)->toBe('900.00');

    Volt::test('expenses.voucher', ['voucher' => $pv->fresh()])->call('approve');
    expect($pv->fresh()->status->value)->toBe('draft');

    $this->actingAs($this->manager);
    app(PaymentVouchers::class)->approve($pv->fresh());
    $this->actingAs($this->accountant);
    Volt::test('expenses.voucher', ['voucher' => $pv->fresh()])->set('paidOn', today()->toDateString())->call('pay')->assertHasNoErrors();
    expect($pv->fresh()->status->value)->toBe('paid');

    Volt::test('expenses.voucher', ['voucher' => $pv->fresh()])->set('voidReason', '')->call('void')->assertHasErrors('voidReason')
        ->set('voidReason', 'Paid twice by mistake')->call('void')->assertHasNoErrors();
    expect($pv->fresh()->status->value)->toBe('void');
});

it('8.3 will not void a paid voucher once its day is closed', function () {
    $pv = p8Voucher();
    $this->actingAs($this->manager);
    app(PaymentVouchers::class)->approve($pv);
    app(PaymentVouchers::class)->pay($pv->fresh(), today()->toDateString());
    // More cash went out than came in today: the drawer "should" hold less than nothing, so
    // reception counts what is there and explains (see the P8-a suggestion in the report).
    $this->actingAs($this->reception);
    $counted = array_map(fn ($a) => max(0, (float) $a), app(DaySummary::class)->for(today())['expected']);
    app(CloseDay::class)->handle(today(), $counted, 'Stationery paid from the drawer');
    $this->actingAs($this->accountant);

    expect(fn () => app(PaymentVouchers::class)->void($pv->fresh(), 'Too late'))->toThrow(ValidationException::class, 'is closed');
});

it('8.5 exports expenses', function () {
    $this->get(route('expenses.export', ['from' => today()->startOfMonth()->toDateString(), 'to' => today()->toDateString()]))->assertOk()->assertDownload();
});

it('8.6 closes last month (after its days are closed), stops money on its dates, and reopens with a reason', function () {
    $month = today()->subMonthNoOverflow()->startOfMonth();
    $period = app(AccountingPeriods::class)->defineMonth($month);

    // The demo's days are closed; a manager reopens one to correct it, so the month must wait.
    $this->actingAs($this->manager);
    $reopened = DailyClosing::query()->whereBetween('closing_date', [$month, $month->copy()->endOfMonth()])->orderByDesc('closing_date')->firstOrFail();
    app(ReopenDay::class)->handle($reopened, 'Receipt entered on the wrong day');
    $this->actingAs($this->accountant);
    Volt::test('closing.periods')->call('ask', 'close', $period->id)->call('confirm')->assertHasErrors('period')->assertSee('Close these days first');

    $this->actingAs($this->reception);
    foreach (app(AccountingPeriods::class)->openDaysWithMoney($period) as $day) {
        $expected = array_map(fn ($a) => max(0, (float) $a), app(DaySummary::class)->for(Carbon::parse($day))['expected']);
        app(CloseDay::class)->handle(Carbon::parse($day), $expected, 'Counted again', DailyClosing::query()->whereDate('closing_date', $day)->value('cash_left'));
    }
    $this->actingAs($this->accountant);

    Volt::test('closing.periods')->call('ask', 'close', $period->id)->set('note', 'November checked')->call('confirm')->assertHasNoErrors();
    expect($period->fresh()->isClosed())->toBeTrue();

    $patient = Patient::query()->firstOrFail();
    expect(fn () => app(PaymentVouchers::class)->create(['voucher_date' => $month->copy()->addDays(10)->toDateString(), 'payee_name' => 'Late bill',
        'expense_category_id' => ExpenseCategory::query()->where('is_active', true)->whereNull('code')->value('id'), 'amount' => '100', 'method' => 'cash', 'description' => 'Late electricity bill']))
        ->toThrow(ValidationException::class, 'which is closed');
    $this->actingAs($this->reception);
    expect(fn () => app(RecordPayment::class)->handle($patient, ['methods' => [['method' => 'cash', 'amount' => '100']], 'receipt_date' => $month->copy()->addDays(10)->toDateString()]))
        ->toThrow(ValidationException::class);
    $this->actingAs($this->accountant);

    Volt::test('closing.periods')->call('ask', 'reopen', $period->id)->set('note', '')->call('confirm')->assertHasErrors('period')
        ->call('ask', 'reopen', $period->id)->set('note', 'A missed lab bill')->call('confirm')->assertHasNoErrors();
    expect($period->fresh()->isClosed())->toBeFalse();
});

it('8.7 approves refunds and write-offs', function () {
    $invoice = Invoice::query()->where('status', 'issued')->where('balance', '>', 500)->with('patient')->firstOrFail();
    $this->actingAs($this->reception);
    $receipt = app(RecordPayment::class)->handle($invoice->patient, ['methods' => [['method' => 'cash', 'amount' => '700']], 'as_advance' => true]);
    $refund = app(Refunds::class)->request($invoice->patient, ['receipt_id' => $receipt->id, 'amount' => '700', 'method' => 'cash', 'reason' => 'Paid by mistake']);
    $this->actingAs($this->accountant);

    Volt::test('billing.refunds')->call('approve', $refund->id)->assertHasNoErrors();
    expect($refund->fresh()->status->value)->toBe('approved');

    $wo = app(WriteOffs::class)->request($invoice, '200', 'Small balance, not worth chasing');
    Volt::test('billing.refunds')->call('approveWriteOff', $wo->id)->assertHasNoErrors();
    expect($wo->fresh()->status)->toBe(WriteOff::APPROVED);
});

it('8.8 writes one voucher for a lab\'s orders; when paid, the orders are paid', function () {
    $lab = Lab::query()->whereHas('orders', fn ($q) => $q->whereNotNull('cost')->where('payment_status', '!=', 'paid'))->firstOrFail();
    $orders = LabOrder::query()->where('lab_id', $lab->id)->whereNotNull('cost')->where('payment_status', 'unpaid')->limit(2)->get();
    expect($orders)->toHaveCount(2);

    $c = Volt::test('lab.bills')->set('lab', (string) $lab->id);
    foreach ($orders as $o) {
        $c->set("pick.{$o->id}", true)->set("amounts.{$o->id}", $o->cost);
    }
    $c->call('write')->assertHasNoErrors()->assertSee('PV');
    $pv = PaymentVoucher::query()->where('payee_id', $lab->payee?->id)->latest('id')->firstOrFail();
    expect($pv->amount)->toBe(Money::add(...$orders->pluck('cost')->all()));

    $this->actingAs($this->manager);
    app(PaymentVouchers::class)->approve($pv);
    app(PaymentVouchers::class)->pay($pv->fresh(), today()->toDateString());
    foreach ($orders as $o) {
        expect($o->fresh()->payment_status)->toBe('paid');
    }
});

it('8.9–8.11 sees the lab money and the money reports', function () {
    $this->get(route('reports.labs'))->assertOk()->assertSee('Due');
    foreach (['income', 'cash-flow', 'adjustments', 'collection', 'history'] as $r) {
        $this->get(route('reports.'.$r))->assertOk();
    }
    $this->get(route('reports.collection.export', ['from' => today()->startOfMonth()->toDateString(), 'to' => today()->toDateString()]))->assertOk();
});

it('8.12–8.13 reads the audit history but not appointments, visits or prescriptions', function () {
    $this->get(route('admin.audit.index'))->assertOk();
    foreach (['appointments.calendar', 'appointments.queue', 'appointments.my-queue'] as $route) {
        $this->get(route($route))->assertForbidden();
    }
    $visit = Visit::query()->firstOrFail();
    $this->get(route('visits.show', $visit))->assertForbidden();
    expect($this->accountant->can('prescriptions.view'))->toBeFalse();
});
