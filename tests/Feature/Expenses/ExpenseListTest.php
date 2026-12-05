<?php

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\ExpenseReport;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// December so far: electricity and water bills paid, a lab bill paid by bKash, rent still
// a draft, and one voided by mistake.
beforeEach(function () {
    Carbon::setTestNow('2026-12-10 10:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->report = app(ExpenseReport::class);
    $this->lab = Payee::create(['name' => 'Smile Dental Lab', 'type' => 'lab']);

    $this->electric = paidPv('Electricity', '4250', '2026-12-02', 'DESCO November');
    paidPv('Water', '800', '2026-12-03', 'WASA November');
    $this->labBill = paidPv('Lab bills', '6000', '2026-12-05', 'Crowns for 3 patients', ['payee_id' => $this->lab->id, 'method' => 'bkash', 'reference' => 'TRX123']);
    paidPv('Rent', '30000', '2026-12-01', 'December rent', paid: false);
    app(PaymentVouchers::class)->void(paidPv('Miscellaneous', '100', '2026-12-04', 'Mistake'), 'Entered twice');
    paidPv('Electricity', '3900', '2026-11-03', 'DESCO October'); // last month
});

afterEach(fn () => Carbon::setTestNow());

function paidPv(string $category, string $amount, string $date, string $what, array $extra = [], bool $paid = true): PaymentVoucher
{
    $vouchers = app(PaymentVouchers::class);
    $pv = $vouchers->create(['payee_name' => 'Somebody', 'expense_category_id' => ExpenseCategory::where('name', $category)->sole()->id,
        'amount' => $amount, 'method' => 'cash', 'description' => $what, 'voucher_date' => $date, ...$extra]);
    if ($paid) {
        $me = auth()->user();
        test()->actingAs(test()->manager);
        $vouchers->approve($pv);
        $vouchers->pay($pv, $date);
        test()->actingAs($me);
    }

    return $pv->fresh();
}

it('totals paid vouchers only, in the dates, by category and method', function () {
    $r = $this->report->between(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

    expect($r['count'])->toBe(3)
        ->and($r['total'])->toBe('11050.00')
        ->and($r['by_category'])->toBe([
            ['name' => 'Lab bills', 'total' => '6000.00'],
            ['name' => 'Utilities › Electricity', 'total' => '4250.00'],
            ['name' => 'Utilities › Water', 'total' => '800.00'],
        ])
        ->and($r['by_method'])->toBe(['cash' => '5050.00', 'bkash' => '6000.00']);
});

it('includes sub-categories when a main category is chosen', function () {
    $utilities = ExpenseCategory::where('name', 'Utilities')->sole();

    expect($this->report->between(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'), ['category_id' => $utilities->id])['total'])->toBe('5050.00');
});

it('filters by payee, method and text', function () {
    $dec = [Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')];

    expect($this->report->between(...$dec, filters: ['payee_id' => $this->lab->id])['count'])->toBe(1)
        ->and($this->report->between(...$dec, filters: ['method' => 'bkash'])['total'])->toBe('6000.00')
        ->and($this->report->between(...$dec, filters: ['search' => 'crowns'])['vouchers']->sole()->is($this->labBill))->toBeTrue()
        ->and($this->report->between(...$dec, filters: ['search' => 'TRX123'])['count'])->toBe(1);
});

describe('the expenses page', function () {
    it('shows this month with totals and filters', function () {
        Volt::test('expenses.index')
            ->assertSee('৳11,050')
            ->assertSee('3 vouchers')
            ->assertSee('bKash: ৳6,000')
            ->assertSeeInOrder(['DESCO November', 'WASA November', 'Crowns for 3 patients'])
            ->assertDontSee('December rent')
            ->assertDontSee('DESCO October')
            ->set('method', 'bkash')->assertDontSee('WASA November')
            ->set('method', '')->set('from', '2026-12-20')->set('to', '2026-12-01')->assertSee('The end date is before the start date.');
    });

    it('exports what is shown, audited', function () {
        $csv = $this->get(route('expenses.export', ['from' => '2026-12-01', 'to' => '2026-12-31', 'method' => 'cash']))
            ->assertOk()->streamedContent();

        expect($csv)->toContain('DESCO November')->toContain('WASA November')->not->toContain('Crowns')->toContain('5050.00')
            ->and(Activity::where('description', 'Expenses exported')->exists())->toBeTrue();
    });

    it('lets the manager look but not export', function () {
        $this->actingAs($this->manager);

        $this->get(route('expenses.index'))->assertOk()->assertDontSee('Export CSV');
        $this->get(route('expenses.export', ['from' => '2026-12-01', 'to' => '2026-12-31']))->assertForbidden();
    });
});
