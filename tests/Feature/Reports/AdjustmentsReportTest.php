<?php

use App\Actions\Billing\Discounts;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\Refunds;
use App\Actions\Billing\VoidBilling;
use App\Actions\Billing\WriteOffs;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Patient;
use App\Models\User;
use App\Services\AdjustmentsReport;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

// December: Shirin gives a ৳500 discount and voids a ৳300 receipt; Mitu voids a bill and
// a voucher; a refund and a write-off are asked for.
beforeEach(function () {
    Carbon::setTestNow('2026-12-08 11:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->shirin = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Shirin']);
    $this->mitu = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Mitu']);
    $this->ayesha = User::factory()->withRole(RoleName::Accountant)->create(['name' => 'Ayesha']);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $drafts = app(InvoiceDrafts::class);

    $this->actingAs($this->shirin);
    $bill = $drafts->standalone($this->patient);
    $line = $drafts->addItem($bill, ['description' => 'Scaling', 'unit_price' => '5000']);
    app(Discounts::class)->onLine($line, ['amount' => '500', 'reason' => 'Staff family']); // 10%: no approval needed
    $this->bill = $drafts->issue($bill);
    $wrong = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '300']], 'as_advance' => true]);
    app(VoidBilling::class)->receipt($wrong, 'Typed the wrong amount');
    $deposit = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '1000']], 'as_advance' => true]);
    app(Refunds::class)->request($this->patient, ['receipt_id' => $deposit->id, 'amount' => '1000', 'method' => 'cash', 'reason' => 'Moved to another city']);
    app(WriteOffs::class)->request($this->bill, '200', 'Small balance written off');

    $this->actingAs($this->mitu);
    $other = $drafts->standalone(Patient::factory()->create(['full_name' => 'Rahim Uddin']));
    $drafts->addItem($other, ['description' => 'X-ray', 'unit_price' => '400']);
    app(VoidBilling::class)->invoice($drafts->issue($other), 'Billed the wrong patient');

    $this->actingAs($this->ayesha);
    $pv = app(PaymentVouchers::class)->create(['payee_name' => 'DESCO', 'expense_category_id' => ExpenseCategory::where('name', 'Electricity')->sole()->id, 'amount' => '900', 'method' => 'cash', 'description' => 'Bill']);
    app(PaymentVouchers::class)->void($pv, 'Entered twice');

    $this->report = app(AdjustmentsReport::class)->between(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
});

afterEach(fn () => Carbon::setTestNow());

it('lists each kind with its reason and who did it', function () {
    $r = $this->report;

    expect($r['discounts'])->toHaveCount(1)
        ->and($r['discounts'][0])->toMatchArray(['amount' => '500.00', 'reason' => 'Staff family', 'by' => 'Shirin', 'patient' => 'Nusrat Jahan'])
        ->and($r['refunds'][0])->toMatchArray(['amount' => '1000.00', 'reason' => 'Moved to another city', 'by' => 'Shirin', 'status' => 'Requested'])
        ->and($r['write_offs'][0])->toMatchArray(['amount' => '200.00', 'by' => 'Shirin'])
        ->and(collect($r['voids'])->map(fn ($v) => [$v['ref'], $v['amount'], $v['reason'], $v['by']])->all())->toEqualCanonicalizing([
            ['Receipt RV-2026-000001', '300.00', 'Typed the wrong amount', 'Shirin'],
            ['Bill INV-2026-000002', '400.00', 'Billed the wrong patient', 'Mitu'],
            ['Voucher PV-2026-000001', '900.00', 'Entered twice', 'Ayesha'],
        ])
        ->and($r['totals'])->toBe(['discounts' => '500.00', 'refunds' => '1000.00', 'write_offs' => '200.00', 'voids' => '1600.00']);
});

it('sums up per person', function () {
    $people = collect($this->report['people'])->keyBy('name');

    expect($people['Shirin'])->toMatchArray(['voids' => 1, 'void_total' => '300.00', 'discounts' => 1, 'discount_total' => '500.00', 'refunds' => 1, 'write_offs' => 1])
        ->and($people['Mitu'])->toMatchArray(['voids' => 1, 'void_total' => '400.00'])
        ->and($people['Ayesha'])->toMatchArray(['voids' => 1, 'void_total' => '900.00']);
});

it('keeps to the dates', function () {
    expect(app(AdjustmentsReport::class)->between(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'))['totals'])
        ->toBe(['discounts' => '0.00', 'refunds' => '0.00', 'write_offs' => '0.00', 'voids' => '0.00']);
});

describe('the page', function () {
    it('shows the sections and switches between them', function () {
        $this->actingAs($this->mitu);

        Volt::test('reports.adjustments')
            ->assertSee('Billed the wrong patient')
            ->assertSee('Entered twice')
            ->assertSee('By person')
            ->set('show', 'discounts')->assertSee('Staff family')
            ->set('show', 'refunds')->assertSee('Moved to another city');
    });

    it('is for finance roles', function () {
        $this->actingAs($this->shirin);

        $this->get(route('reports.adjustments'))->assertForbidden();
    });
});
