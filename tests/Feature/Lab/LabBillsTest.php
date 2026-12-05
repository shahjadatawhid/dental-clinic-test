<?php

use App\Actions\Expenses\PaymentVouchers;
use App\Actions\Lab\LabBills;
use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\ExpenseCategory;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\User;
use App\Services\DaySummary;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

// Smile Dental Lab made two crowns (৳3,500 and ৳4,000) and a night guard with no charge yet.
beforeEach(function () {
    Carbon::setTestNow('2026-12-08 10:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create();
    $this->manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->actingAs(User::factory()->withRole(RoleName::LabCoordinator)->create());
    $this->lab = app(SaveLab::class)->handle(null, ['name' => 'Smile Dental Lab']);
    $orders = app(LabOrders::class);
    $doctor = Doctor::factory()->create();
    $make = fn () => $orders->send($orders->create(Patient::factory()->create(), ['lab_id' => $this->lab->id, 'work_type' => 'crown', 'doctor_id' => $doctor->id]), '2026-12-01');
    $this->a = $make();
    $this->b = $make();
    $this->c = $make();

    $this->actingAs($this->accountant);
    $orders->setCost($this->a, '3500');
    $orders->setCost($this->b, '4000');
    $this->bills = app(LabBills::class);
});

afterEach(fn () => Carbon::setTestNow());

function payVoucher($pv): void
{
    $me = auth()->user();
    test()->actingAs(test()->manager);
    app(PaymentVouchers::class)->approve($pv);
    app(PaymentVouchers::class)->pay($pv);
    test()->actingAs($me);
}

it('lists orders with a charge still to pay', function () {
    expect($this->bills->due($this->lab)->map(fn ($r) => [$r['order']->order_no, $r['open']])->all())->toBe([
        [$this->a->order_no, '3500.00'],
        [$this->b->order_no, '4000.00'],
    ]);
});

it('writes one voucher for several orders, to the lab, under lab bills', function () {
    $pv = $this->bills->writeVoucher($this->lab, [$this->a->id => '', $this->b->id => ''], ['method' => 'cash']);

    expect($pv->amount)->toBe('7500.00')
        ->and($pv->status)->toBe(PaymentVoucherStatus::Draft)
        ->and($pv->payee_id)->toBe($this->lab->payee_id)
        ->and($pv->category->code)->toBe(ExpenseCategory::LAB)
        ->and($pv->description)->toContain($this->a->order_no)
        ->and($this->bills->due($this->lab))->toBeEmpty(); // all of it is on a voucher now
});

it('marks orders paid when the voucher is paid, and unpaid again if it is voided', function () {
    $pv = $this->bills->writeVoucher($this->lab, [$this->a->id => '', $this->b->id => '1500'], ['method' => 'cash']);
    payVoucher($pv);

    expect($this->a->fresh())->payment_status->toBe('paid')->paid_total->toBe('3500.00')
        ->and($this->b->fresh())->payment_status->toBe('partial')->paid_total->toBe('1500.00')
        ->and(app(DaySummary::class)->for(today())['cash_out'])->toBe('5000.00');

    app(PaymentVouchers::class)->void($pv->fresh(), 'Paid to the wrong lab');
    expect($this->a->fresh()->payment_status)->toBe('unpaid')->and($this->b->fresh()->paid_total)->toBe('0.00');
});

it('never pays an order beyond its charge, counting vouchers still waiting', function () {
    $this->bills->writeVoucher($this->lab, [$this->b->id => '3000'], ['method' => 'cash']);

    expect(fn () => $this->bills->writeVoucher($this->lab, [$this->b->id => '1500'], ['method' => 'cash']))->toThrow(ValidationException::class, 'Up to ৳1,000')
        ->and($this->bills->due($this->lab)->firstWhere('order.id', $this->b->id))->toMatchArray(['open' => '1000.00', 'waiting' => '3000.00']);
});

it('refuses orders without a charge, of another lab, or nothing chosen', function () {
    $this->actingAs(User::factory()->withRole(RoleName::LabCoordinator)->create());
    $other = app(SaveLab::class)->handle(null, ['name' => 'Other Lab']);
    $this->actingAs($this->accountant);

    expect(fn () => $this->bills->writeVoucher($this->lab, [$this->c->id => ''], ['method' => 'cash']))->toThrow(ValidationException::class, 'no lab charge')
        ->and(fn () => $this->bills->writeVoucher($other, [$this->a->id => ''], ['method' => 'cash']))->toThrow(ValidationException::class, 'of this lab')
        ->and(fn () => $this->bills->writeVoucher($this->lab, [], ['method' => 'cash']))->toThrow(ValidationException::class, 'Choose the orders');
});

it('is for the accountant', function () {
    $this->actingAs($this->manager);

    expect(fn () => $this->bills->writeVoucher($this->lab, [$this->a->id => ''], ['method' => 'cash']))->toThrow(AuthorizationException::class);
});

describe('the lab bills page', function () {
    it('ticks orders and writes the voucher', function () {
        Volt::test('lab.bills', ['lab' => (string) $this->lab->id])
            ->assertSee($this->a->order_no)
            ->assertSee('Still to pay this lab: ৳7,500')
            ->set('pick.'.$this->a->id, true)
            ->assertSee('Write payment voucher (৳3,500)')
            ->call('write')
            ->assertSee('Voucher PV-2026-000001 written for ৳3,500');

        expect(LabOrder::find($this->a->id)->payment_status)->toBe('unpaid'); // until the voucher is paid
    });

    it('is closed to those who may not see lab costs', function () {
        $this->actingAs($this->manager);

        $this->get(route('lab.bills'))->assertForbidden();
    });
});
