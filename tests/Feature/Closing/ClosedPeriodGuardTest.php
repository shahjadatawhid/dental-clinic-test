<?php

use App\Actions\Billing\ApplyCredit;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\OpeningBalances;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Actions\Billing\WriteOffs;
use App\Actions\Closing\AccountingPeriods;
use App\Actions\Closing\CloseDay;
use App\Actions\Closing\ReopenDay;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\RoleName;
use App\Models\AccountingPeriod;
use App\Models\DailyClosing;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\User;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

// November is closed. On 20 Nov Nusrat paid ৳500 against a ৳1,500 bill.
beforeEach(function () {
    Carbon::setTestNow('2026-11-20 12:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create();
    $this->actingAs($this->manager);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $drafts = app(InvoiceDrafts::class);
    $this->bill = $drafts->standalone($this->patient);
    $drafts->addItem($this->bill, ['description' => 'Filling', 'unit_price' => '1500']);
    $drafts->issue($this->bill);
    $this->receipt = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '500']]]);
    app(CloseDay::class)->handle('2026-11-20', ['cash' => '500']);

    Carbon::setTestNow('2026-12-02 10:00');
    $this->actingAs($this->accountant);
    $this->periods = app(AccountingPeriods::class);
    $this->nov = $this->periods->close($this->periods->defineMonth(Carbon::parse('2026-11-01')));
    $this->actingAs($this->manager);
});

afterEach(fn () => Carbon::setTestNow());

function inClosedNov(callable $step): void
{
    expect($step)->toThrow(ValidationException::class, 'November 2026, which is closed');
}

it('🧪 refuses money dated in a closed period, even on a day that is reopened', function () {
    inClosedNov(fn () => app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '100']], 'receipt_date' => '2026-11-25']));
    inClosedNov(fn () => app(VoidBilling::class)->receipt($this->receipt, 'Entered by mistake'));
    inClosedNov(fn () => app(ReopenDay::class)->handle(DailyClosing::sole(), 'Wrong amount entered'));
    inClosedNov(fn () => app(CloseDay::class)->handle('2026-11-27', ['cash' => '0']));
});

it('refuses bills dated in it', function () {
    inClosedNov(fn () => app(VoidBilling::class)->invoice(Invoice::sole(), 'Wrong patient billed'));

    $drafts = app(InvoiceDrafts::class);
    $late = $drafts->standalone($this->patient);
    $late->forceFill(['invoice_date' => '2026-11-28'])->save();
    $drafts->addItem($late, ['description' => 'X-ray', 'unit_price' => '300']);
    inClosedNov(fn () => $drafts->issue($late));
});

it('refuses payment vouchers dated in it', function () {
    $this->actingAs($this->accountant);
    inClosedNov(fn () => app(PaymentVouchers::class)->create(['payee_name' => 'DESCO', 'expense_category_id' => ExpenseCategory::where('name', 'Electricity')->sole()->id,
        'amount' => '900', 'method' => 'cash', 'description' => 'November bill', 'voucher_date' => '2026-11-30']));
});

it('refuses opening balances owed in it', function () {
    $this->actingAs($this->accountant);
    inClosedNov(fn () => app(OpeningBalances::class)->record($this->patient, ['amount' => '1000', 'as_of' => '2026-11-15']));

    expect(app(OpeningBalances::class)->record($this->patient, ['amount' => '1000', 'as_of' => '2026-10-15'])->amount)->toBe('1000.00');
});

it('lets today\'s work go on: new payments, advances and write-offs on old bills', function () {
    $paid = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '300']]]);
    expect($paid->receipt_date->toDateString())->toBe('2026-12-02')
        ->and(Invoice::sole()->balance)->toBe('700.00');

    $w = app(WriteOffs::class)->request(Invoice::sole(), '200', 'Small balance written off');
    expect(app(WriteOffs::class)->approve($w)->status)->toBe('approved');

    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '500']], 'as_advance' => true]);
    expect(app(ApplyCredit::class)->handle($this->patient))->toBe('500.00');
});

it('opens up again when the period is reopened', function () {
    $this->periods->reopen($this->nov, 'Late electricity bill to enter');

    $this->actingAs($this->accountant);
    $pv = app(PaymentVouchers::class)->create(['payee_name' => 'DESCO', 'expense_category_id' => ExpenseCategory::where('name', 'Electricity')->sole()->id,
        'amount' => '900', 'method' => 'cash', 'description' => 'November bill', 'voucher_date' => '2026-11-30']);

    expect($pv->voucher_date->toDateString())->toBe('2026-11-30')
        ->and(AccountingPeriod::closedOn(Carbon::parse('2026-11-30')))->toBeNull();
});

it('still guards a closed day on its own, outside any closed period', function () {
    Carbon::setTestNow('2026-12-02 18:00');
    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '100']], 'as_advance' => true]);
    app(CloseDay::class)->handle('2026-12-02', ['cash' => '100']);

    expect(fn () => app(VoidBilling::class)->receipt(Receipt::latest('id')->first(), 'Entered by mistake'))
        ->toThrow(ValidationException::class, 'Ask a manager to reopen the day');
});
