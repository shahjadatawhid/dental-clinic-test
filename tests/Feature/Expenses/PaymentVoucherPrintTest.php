<?php

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\User;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-12-04 10:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create(['name' => 'Accountant Ayesha']);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Manager Mitu']);
    $this->actingAs($this->accountant);
    $this->vouchers = app(PaymentVouchers::class);
    $this->pv = $this->vouchers->create([
        'payee_id' => Payee::create(['name' => 'DESCO', 'type' => 'utility', 'phone' => '16120'])->id,
        'expense_category_id' => ExpenseCategory::where('name', 'Electricity')->sole()->id,
        'amount' => '4250', 'method' => 'bkash', 'reference' => '9AB7CD2EFG',
        'description' => 'November electricity bill', 'legacy_voucher_no' => '0311',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('prints the voucher with amount in words and signature lines, and logs it', function () {
    $this->actingAs($this->manager);
    $this->vouchers->approve($this->pv);

    $this->get(route('expenses.voucher.print', $this->pv))
        ->assertOk()
        ->assertSeeInOrder(['Payment voucher', 'PV-2026-000001', '04 Dec 2026', 'Old V. No. 0311',
            'DESCO', 'Utilities › Electricity', '16120', 'bKash', '9AB7CD2EFG',
            'November electricity bill', '৳4,250', 'Four Thousand Two Hundred Fifty Taka Only',
            'Prepared by', 'Accountant Ayesha', 'Approved by', 'Manager Mitu', 'Received by', 'DESCO'])
        ->assertDontSee('not approved');

    expect(Activity::where('event', 'printed')->where('log_name', 'payment_vouchers')->exists())->toBeTrue();
});

it('marks a draft as not approved and a void one as void', function () {
    $this->get(route('expenses.voucher.print', $this->pv))->assertSee('DRAFT — not approved');

    $this->vouchers->void($this->pv, 'Entered twice');
    $this->get(route('expenses.voucher.print', $this->pv))->assertSee('VOID')->assertSee('Entered twice');
});

it('is printed from the voucher page', function () {
    Volt::test('expenses.voucher', ['voucher' => $this->pv])->assertSee(route('expenses.voucher.print', $this->pv), false);
});

it('is not for roles without expenses', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    $this->get(route('expenses.voucher.print', $this->pv))->assertForbidden();
});
