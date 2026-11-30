<?php

use App\Actions\Billing\ApplyCredit;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\Refunds;
use App\Actions\Billing\VoidBilling;
use App\Actions\Billing\WriteOffs;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\PaymentVoucher;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use App\Models\Refund;
use App\Models\User;
use App\Models\WriteOff;
use App\Services\BalanceService;
use App\Services\CashFlowReport;
use App\Services\CollectionReport;
use App\Services\DaySummary;
use App\Services\ExpenseReport;
use App\Services\IncomeReport;
use App\Support\Money;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/*
 * 🧪 M13-09: the reports and the daily closing count the same money. Three weeks of mixed
 * activity (fixed seed, so every run is the same) — split payments, advances, voided
 * receipts, refunds, cash and bank vouchers, a voided voucher, advances used on bills,
 * write-offs — then every report is checked against the others, day by day and overall.
 */
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create();
    $this->from = Carbon::parse('2026-11-02');
    $this->to = Carbon::parse('2026-11-22');

    mt_srand(20261122);
    $patients = Patient::factory()->count(6)->create();
    $drafts = app(InvoiceDrafts::class);
    $pay = app(RecordPayment::class);
    $vouchers = app(PaymentVouchers::class);
    $categories = ExpenseCategory::query()->whereNull('code')->whereDoesntHave('children')->pluck('id')->all();
    $methods = ['cash', 'cash', 'cash', 'bkash', 'nagad', 'card', 'bank'];

    for ($day = $this->from->copy(); $day->lte($this->to); $day->addDay()) {
        Carbon::setTestNow($day->copy()->setTime(11, 0));
        $this->actingAs($this->manager);

        foreach (range(1, mt_rand(1, 3)) as $n) {
            $p = $patients[mt_rand(0, 5)];
            $bill = $drafts->standalone($p);
            $drafts->addItem($bill, ['description' => 'Treatment '.$n, 'unit_price' => (string) (mt_rand(5, 60) * 100)]);
            $drafts->issue($bill);

            $m1 = $methods[mt_rand(0, 6)];
            $split = [['method' => $m1, 'amount' => (string) (mt_rand(1, 40) * 100), 'reference' => $m1 === 'cash' ? null : 'T'.mt_rand(1000, 9999)]];
            if (mt_rand(0, 3) === 0) {
                $split[] = ['method' => 'bkash', 'amount' => (string) (mt_rand(1, 10) * 100), 'reference' => 'B'.mt_rand(1000, 9999)];
            }
            $receipt = $pay->handle($p, ['methods' => $split, 'as_advance' => mt_rand(0, 4) === 0]);
            if (mt_rand(0, 9) === 0) {
                app(VoidBilling::class)->receipt($receipt, 'Entered on the wrong day');
            }
        }

        // A refund now and then, paid the same day.
        if (mt_rand(0, 3) === 0) {
            $p = $patients[mt_rand(0, 5)];
            $free = app(BalanceService::class)->freeOnReceipts($p->id);
            if ($free !== []) {
                $rid = array_key_first($free);
                $refund = app(Refunds::class)->approve(app(Refunds::class)->request($p, [
                    'receipt_id' => $rid, 'amount' => Money::fromPaisa(min($free[$rid], 50000)), 'method' => 'cash', 'reason' => 'Not needed',
                ]));
                $vouchers->approve($refund->voucher);
                $vouchers->pay($refund->voucher);
            }
        }

        // Use advances on bills, now and then.
        if (mt_rand(0, 2) === 0) {
            $p = $patients[mt_rand(0, 5)];
            try {
                app(ApplyCredit::class)->handle($p);
            } catch (ValidationException) {
                // nothing to use or nothing due: fine
            }
        }

        // Expenses: some cash, some bank; one in a while voided after paying.
        foreach (range(1, mt_rand(0, 2)) as $n) {
            $m = mt_rand(0, 2) === 0 ? 'bank' : 'cash';
            $pv = $vouchers->create(['payee_name' => 'Supplier '.$n, 'expense_category_id' => $categories[mt_rand(0, count($categories) - 1)],
                'amount' => (string) (mt_rand(1, 30) * 100), 'method' => $m, 'reference' => $m === 'bank' ? 'CHQ'.mt_rand(100, 999) : null, 'description' => 'Expense']);
            $vouchers->approve($pv);
            $vouchers->pay($pv);
            if (mt_rand(0, 7) === 0) {
                $this->actingAs($this->accountant);
                $vouchers->void($pv, 'Paid twice by mistake');
                $this->actingAs($this->manager);
            }
        }

        // A write-off once in a while.
        if (mt_rand(0, 4) === 0) {
            $bill = Invoice::query()->whereIn('status', ['issued', 'partially_paid'])->inRandomOrder(mt_rand())->first();
            if ($bill) {
                $w = app(WriteOffs::class)->request($bill, Money::fromPaisa(min(Money::toPaisa((string) $bill->balance), 20000)), 'Small balance written off');
                app(WriteOffs::class)->approve($w);
            }
        }
    }
    Carbon::setTestNow('2026-11-30 12:00');
});

afterEach(fn () => Carbon::setTestNow());

it('🧪 matches the daily closing, the collection report and income vs expenses, day by day', function () {
    $collection = collect(app(CollectionReport::class)->between($this->from, $this->to)['days'])->keyBy('date');
    $flow = collect(app(CashFlowReport::class)->between($this->from, $this->to, 'day')['lines'])->keyBy('start');

    for ($day = $this->from->copy(); $day->lte($this->to); $day->addDay()) {
        $date = $day->toDateString();
        $summary = app(DaySummary::class)->for($day);
        $flowDay = app(CashFlowReport::class)->between($day, $day, 'day');

        foreach (PaymentMethod::cases() as $m) {
            $fromCollection = $collection->get($date)['by_method'][$m->value] ?? '0.00';
            expect($summary['received'][$m->value])->toBe(Money::normalize($fromCollection) ?? '0.00', "received {$m->value} on {$date}")
                ->and($flowDay['in_by_method'][$m->value] ?? '0.00')->toBe($summary['received'][$m->value], "cash-flow in {$m->value} on {$date}");
        }
        // Expected cash in the drawer = cash in − cash paid out on vouchers that day.
        $cashOut = $flowDay['out_by_method']['cash'] ?? '0.00';
        expect($summary['cash_out'])->toBe($cashOut, "cash out on {$date}")
            ->and($summary['expected']['cash'])->toBe(Money::fromPaisa(Money::toPaisa($summary['received']['cash']) - Money::toPaisa($cashOut)), "expected cash on {$date}")
            ->and($flow[$date]['in'])->toBe(Money::add('0.00', ...array_values($summary['received'])), "flow in on {$date}");
    }
});

it('🧪 agrees on the totals for the whole range', function () {
    $flow = app(CashFlowReport::class)->between($this->from, $this->to);
    $income = app(IncomeReport::class)->between($this->from, $this->to);
    $expenses = app(ExpenseReport::class)->between($this->from, $this->to);
    $collection = app(CollectionReport::class)->between($this->from, $this->to);

    expect($flow['in'])->toBe($income['received'])
        ->and($flow['in'])->toBe($collection['grand_total'])
        ->and($flow['out'])->toBe($expenses['total'])
        ->and($flow['in_by_method'])->toBe(array_filter($income['by_method'], fn ($v) => $v !== '0.00'))
        ->and(Money::toPaisa($flow['in']))->toBeGreaterThan(0)
        ->and(Money::toPaisa($flow['out']))->toBeGreaterThan(0);
});

it('🧪 balances every patient: credit = receipts − amounts on bills − refunds', function () {
    $issued = Receipt::query()->where('status', ReceiptStatus::Issued->value);
    $received = Money::toPaisa(Money::normalize((string) (clone $issued)->sum('amount')) ?? '0.00');
    $allocated = Money::toPaisa(Money::normalize((string) PaymentAllocation::query()->whereIn('receipt_id', (clone $issued)->pluck('id'))->sum('amount')) ?? '0.00');
    $refunded = Money::toPaisa(Money::normalize((string) Refund::query()->holding()->whereIn('receipt_id', (clone $issued)->pluck('id'))->sum('amount')) ?? '0.00');

    $credits = Patient::all()->sum(fn ($p) => Money::toPaisa(app(BalanceService::class)->forPatient($p)['credit']));
    expect($credits)->toBe($received - $allocated - $refunded);

    // And every bill's cached balance is its total less what is paid and written off.
    foreach (Invoice::query()->whereIn('status', ['issued', 'partially_paid', 'paid', 'written_off'])->get() as $bill) {
        expect(Money::toPaisa((string) $bill->balance))->toBe(Money::toPaisa((string) $bill->total) - Money::toPaisa((string) $bill->paid_total) - Money::toPaisa((string) $bill->written_off_total), "balance of {$bill->invoice_no}");
    }
});

it('really covers every kind of money movement', function () {
    expect(Receipt::where('status', 'void')->count())->toBeGreaterThan(0)
        ->and(Refund::where('status', 'paid')->count())->toBeGreaterThan(0)
        ->and(PaymentVoucher::where('status', 'void')->count())->toBeGreaterThan(0)
        ->and(PaymentVoucher::where('status', 'paid')->where('method', 'bank')->count())->toBeGreaterThan(0)
        ->and(WriteOff::where('status', 'approved')->count())->toBeGreaterThan(0)
        ->and(ReceiptMethod::where('method', 'bkash')->count())->toBeGreaterThan(0)
        ->and(Receipt::query()->whereDoesntHave('allocations')->where('status', 'issued')->count())->toBeGreaterThan(0); // advances
});
