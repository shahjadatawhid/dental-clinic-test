<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Closing\CloseDay;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\DaySummary;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

// 4 Dec: reception took ৳3,000 cash and ৳1,000 bKash from patients.
beforeEach(function () {
    Carbon::setTestNow('2026-12-04 18:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->actingAs($this->manager);

    app(RecordPayment::class)->handle(Patient::factory()->create(), ['methods' => [['method' => 'cash', 'amount' => '3000'], ['method' => 'bkash', 'amount' => '1000', 'reference' => 'TX1']], 'as_advance' => true]);
    $this->summary = app(DaySummary::class);
});

afterEach(fn () => Carbon::setTestNow());

function closingPv(string $amount, string $method = 'cash', bool $pay = true, ?string $on = null): PaymentVoucher
{
    $v = app(PaymentVouchers::class);
    $pv = $v->create(['payee_name' => 'Electrician', 'expense_category_id' => ExpenseCategory::where('name', 'Equipment')->sole()->id,
        'amount' => $amount, 'method' => $method, 'reference' => $method === 'cash' ? null : 'TX9', 'description' => 'Fixed the compressor', 'voucher_date' => $on]);
    if ($pay) {
        $v->approve($pv);
        $v->pay($pv, $on);
    }

    return $pv->fresh();
}

it('🧪 a cash voucher of 500 reduces that day\'s expected cash by 500', function () {
    expect($this->summary->for(today())['expected']['cash'])->toBe('3000.00');

    closingPv('500');

    $s = $this->summary->for(today());
    expect($s['expected']['cash'])->toBe('2500.00')
        ->and($s['received']['cash'])->toBe('3000.00')
        ->and($s['cash_out'])->toBe('500.00')
        ->and($s['expected']['bkash'])->toBe('1000.00')
        ->and($s['expected_total'])->toBe('3500.00')
        ->and($s['vouchers'])->toHaveCount(1);

    // The day closes cleanly when the drawer holds 2,500.
    $closing = app(CloseDay::class)->handle(today(), ['cash' => '2500', 'bkash' => '1000']);
    expect($closing->difference)->toBe('0.00');
});

it('lists bKash and bank vouchers but leaves the cash drawer alone', function () {
    closingPv('700', 'bkash');

    $s = $this->summary->for(today());
    expect($s['expected']['cash'])->toBe('3000.00')
        ->and($s['expected']['bkash'])->toBe('1000.00')
        ->and($s['vouchers'])->toHaveCount(1);
});

it('counts only paid vouchers, on the day they were paid', function () {
    closingPv('300', pay: false);              // a draft: no money left yet
    $voided = closingPv('200');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    app(PaymentVouchers::class)->void($voided, 'Entered twice'); // voided
    $this->actingAs($this->manager);
    closingPv('400', on: '2026-12-03');        // paid the day before

    expect($this->summary->for(today())['expected']['cash'])->toBe('3000.00')
        ->and($this->summary->for(Carbon::parse('2026-12-03'))['expected']['cash'])->toBe('-400.00');
});

it('keeps a closed day as it was: no vouchers can be paid into it', function () {
    app(CloseDay::class)->handle(today(), ['cash' => '3000', 'bkash' => '1000']);

    expect(fn () => closingPv('500'))->toThrow(ValidationException::class, 'is closed');
});

describe('the closing screen', function () {
    it('explains the cash and lists the day\'s payments out', function () {
        closingPv('500');
        closingPv('700', 'bkash');

        Volt::test('closing.index')
            ->assertSee('Cash: ৳3,000 received − ৳500 paid out on vouchers = ৳2,500 expected in the drawer.')
            ->assertSee('The day’s payments out')
            ->assertSee('not from the drawer');
    });

    it('prints them on the day sheet', function () {
        closingPv('500');

        $this->get(route('closing.print', today()->toDateString()))->assertOk()
            ->assertSee('Paid out')->assertSee('Electrician')->assertSee('৳2,500 expected');
    });
});
