<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\Refunds;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Patient;
use App\Models\User;
use App\Services\CashFlowReport;
use App\Services\ExpenseReport;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

// October: ৳20,000 in, rent ৳12,000 out. November: ৳9,000 in (one ৳1,000 by bKash),
// electricity ৳3,000 out, and a ৳1,000 refund paid back to a patient.
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create();
    $this->patient = Patient::factory()->create();

    Carbon::setTestNow('2026-10-15 12:00');
    $this->actingAs($this->manager);
    cfIn('20000');
    cfOut('Rent', '12000', 'Landlord');

    Carbon::setTestNow('2026-11-10 12:00');
    cfIn('8000');
    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'bkash', 'amount' => '1000', 'reference' => 'TX5']], 'as_advance' => true]);
    cfOut('Electricity', '3000', 'DESCO');
    $refund = app(Refunds::class)->approve(app(Refunds::class)->request($this->patient, [
        'receipt_id' => $this->patient->receipts()->latest('id')->first()->id, 'amount' => '1000', 'method' => 'cash', 'reason' => 'Treatment not needed',
    ]));
    app(PaymentVouchers::class)->approve($refund->voucher);
    app(PaymentVouchers::class)->pay($refund->voucher);

    Carbon::setTestNow('2026-12-01 09:00');
});

afterEach(fn () => Carbon::setTestNow());

function cfIn(string $amount): void
{
    app(RecordPayment::class)->handle(test()->patient, ['methods' => [['method' => 'cash', 'amount' => $amount]], 'as_advance' => true]);
}

function cfOut(string $category, string $amount, string $payee): void
{
    $v = app(PaymentVouchers::class);
    $pv = $v->create(['payee_name' => $payee, 'expense_category_id' => ExpenseCategory::where('name', $category)->sole()->id, 'amount' => $amount, 'method' => 'cash', 'description' => $category]);
    $v->approve($pv);
    $v->pay($pv);
}

it('shows money in, out and left per month', function () {
    $r = app(CashFlowReport::class)->between(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-30'));

    expect(collect($r['lines'])->map(fn ($l) => [$l['label'], $l['in'], $l['out'], $l['net']])->all())->toBe([
        ['October 2026', '20000.00', '12000.00', '8000.00'],
        ['November 2026', '9000.00', '4000.00', '5000.00'],
    ])
        ->and($r['in'])->toBe('29000.00')
        ->and($r['out'])->toBe('16000.00')
        ->and($r['net'])->toBe('13000.00')
        ->and($r['in_by_method'])->toBe(['cash' => '28000.00', 'bkash' => '1000.00'])
        ->and($r['out_by_category'])->toBe([
            ['name' => 'Rent', 'total' => '12000.00'],
            ['name' => 'Utilities › Electricity', 'total' => '3000.00'],
            ['name' => 'Refund to patient', 'total' => '1000.00'],
        ]);
});

it('shows days too, including the empty ones', function () {
    $r = app(CashFlowReport::class)->between(Carbon::parse('2026-11-09'), Carbon::parse('2026-11-11'), 'day');

    expect(collect($r['lines'])->pluck('net')->all())->toBe(['0.00', '5000.00', '0.00']);
});

it('totals expenses by payee on the expenses page', function () {
    $r = app(ExpenseReport::class)->between(Carbon::parse('2026-10-01'), Carbon::parse('2026-11-30'));

    expect(collect($r['by_payee'])->pluck('total', 'name')->all())->toMatchArray(['Landlord' => '12000.00', 'DESCO' => '3000.00']);

    $this->actingAs($this->manager);
    Volt::test('expenses.index')->set('from', '2026-10-01')->set('to', '2026-11-30')->set('groupBy', 'payee')->assertSee('Landlord (1)');
});

describe('the page', function () {
    it('shows the summary and refuses long day views', function () {
        $this->actingAs($this->accountant);

        Volt::test('reports.cash-flow')
            ->set('from', '2026-10-01')->set('to', '2026-11-30')
            ->assertSee('৳29,000')->assertSee('৳16,000')->assertSee('৳13,000')
            ->assertViewHas('r', fn ($r) => collect($r['lines'])->pluck('label')->all() === ['October 2026', 'November 2026'])
            ->set('from', '2026-08-01')->set('by', 'day')->assertSee('Show by day for up to two months');
    });

    it('is for finance roles', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('reports.cash-flow'))->assertForbidden();
    });
});
