<?php

use App\Actions\Closing\CloseDay;
use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RoleName;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use App\Models\User;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-12-04 10:00');
    Storage::fake('local');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create(['name' => 'Accountant Ayesha']);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Manager Mitu']);
    $this->actingAs($this->accountant);
    $this->vouchers = app(PaymentVouchers::class);
    $this->desco = Payee::create(['name' => 'DESCO', 'type' => 'utility']);
    $this->electricity = ExpenseCategory::where('name', 'Electricity')->sole();
    $this->pv = $this->vouchers->create(['payee_id' => $this->desco->id, 'expense_category_id' => $this->electricity->id, 'amount' => '4250', 'method' => 'cash', 'description' => 'November electricity bill', 'voucher_date' => '2026-12-02']);
});

afterEach(fn () => Carbon::setTestNow());

describe('🧪 draft → approved → paid', function () {
    it('goes through the steps, each by the right person, with who and when', function () {
        expect(fn () => $this->vouchers->approve($this->pv))->toThrow(AuthorizationException::class); // the accountant does not approve

        $this->actingAs($this->manager);
        $pv = $this->vouchers->approve($this->pv);
        expect($pv)->status->toBe(PaymentVoucherStatus::Approved)->approved_by->toBe($this->manager->id);

        $this->actingAs($this->accountant);
        $pv = $this->vouchers->pay($pv);
        expect($pv)->status->toBe(PaymentVoucherStatus::Paid)
            ->paid_by->toBe($this->accountant->id)
            ->and($pv->voucher_date->toDateString())->toBe('2026-12-04') // the day the money left
            ->and(Activity::whereIn('event', ['approved', 'paid'])->where('log_name', 'payment_vouchers')->count())->toBe(2);
    });

    it('does not skip steps or repeat them', function () {
        expect(fn () => $this->vouchers->pay($this->pv))->toThrow(ValidationException::class, 'Only an approved');

        $this->actingAs($this->manager);
        $this->vouchers->approve($this->pv);
        expect(fn () => $this->vouchers->approve($this->pv))->toThrow(ValidationException::class, 'Only a draft');
    });

    it('is paid only on an open day, not in the future', function () {
        $this->actingAs($this->manager);
        $this->vouchers->approve($this->pv);
        app(CloseDay::class)->handle('2026-12-03', ['cash' => '0']);

        expect(fn () => $this->vouchers->pay($this->pv, '2026-12-03'))->toThrow(ValidationException::class, 'is closed')
            ->and(fn () => $this->vouchers->pay($this->pv, '2026-12-05'))->toThrow(ValidationException::class, 'future');
    });
});

describe('changing a draft', function () {
    it('lets the writer or an accountant change it, until approved', function () {
        $pv = $this->vouchers->update($this->pv, ['payee_id' => $this->desco->id, 'expense_category_id' => $this->electricity->id, 'amount' => '4300', 'method' => 'cash', 'description' => 'November electricity bill (corrected)']);
        expect($pv->amount)->toBe('4300.00')->and($pv->voucher_no)->toBe($this->pv->voucher_no);

        $this->actingAs($this->manager);
        $this->vouchers->approve($pv);
        $this->actingAs($this->accountant);
        expect(fn () => $this->vouchers->update($pv, ['payee_id' => $this->desco->id, 'expense_category_id' => $this->electricity->id, 'amount' => '1', 'method' => 'cash', 'description' => 'x']))
            ->toThrow(ValidationException::class, 'Only a draft');
    });

    it('does not let someone else\'s draft be changed without the edit permission', function () {
        $this->actingAs($this->manager); // can create and approve, but not edit others' drafts

        expect(fn () => $this->vouchers->update($this->pv, ['payee_id' => $this->desco->id, 'expense_category_id' => $this->electricity->id, 'amount' => '1', 'method' => 'cash', 'description' => 'x']))
            ->toThrow(AuthorizationException::class);
    });
});

describe('voiding', function () {
    it('voids a draft or a paid voucher with a reason, keeping the number', function () {
        expect(fn () => $this->vouchers->void($this->pv, ''))->toThrow(ValidationException::class);

        $pv = $this->vouchers->void($this->pv, 'Entered twice');
        expect($pv)->status->toBe(PaymentVoucherStatus::Void)->void_reason->toBe('Entered twice')
            ->and(PaymentVoucher::where('voucher_no', $this->pv->voucher_no)->exists())->toBeTrue()
            ->and(fn () => $this->vouchers->void($pv, 'Again'))->toThrow(ValidationException::class, 'already void');
    });

    it('does not void a paid voucher once its day is closed', function () {
        $this->actingAs($this->manager);
        $this->vouchers->approve($this->pv);
        $this->vouchers->pay($this->pv, '2026-12-03');
        app(CloseDay::class)->handle('2026-12-03', ['cash' => '0'], 'Bill paid from money brought from the bank'); // the paid voucher makes expected cash −4,250

        $this->actingAs($this->accountant);
        expect(fn () => $this->vouchers->void($this->pv->fresh(), 'Mistake'))->toThrow(ValidationException::class, 'is closed');
    });

    it('is for the accountant', function () {
        $this->actingAs($this->manager);

        expect(fn () => $this->vouchers->void($this->pv, 'No'))->toThrow(AuthorizationException::class);
    });
});

describe('screens', function () {
    it('writes a voucher from the form, typed payee and bKash with its reference', function () {
        Volt::test('expenses.voucher-form')
            ->call('open')
            ->set('payeeMode', 'typed')
            ->set('form.payee_name', 'Rickshaw to the lab')
            ->set('form.expense_category_id', (string) ExpenseCategory::where('name', 'Miscellaneous')->sole()->id)
            ->set('form.amount', '80')
            ->set('form.method', 'bkash')
            ->set('form.description', 'Took the impressions to the lab')
            ->call('save')
            ->assertHasErrors('form.reference')
            ->set('form.reference', '9AB7CD2EFG')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('expenses.voucher', PaymentVoucher::latest('id')->first()));

        expect(PaymentVoucher::latest('id')->first())->payee_name->toBe('Rickshaw to the lab')->reference->toBe('9AB7CD2EFG');
    });

    it('shows the voucher and moves it along', function () {
        $this->actingAs($this->manager);
        Volt::test('expenses.voucher', ['voucher' => $this->pv])
            ->assertSee('PV-2026-000001')
            ->assertSee('Utilities › Electricity')
            ->assertSee('Four Thousand Two Hundred Fifty Taka Only')
            ->call('approve')
            ->assertSee('Approved.')
            ->assertSee('Manager Mitu')
            ->set('paidOn', '2026-12-04')
            ->call('pay')
            ->assertSee('Marked as paid.');

        expect($this->pv->fresh()->status)->toBe(PaymentVoucherStatus::Paid);
    });

    it('lists open vouchers and the ones waiting', function () {
        Volt::test('expenses.vouchers')
            ->assertSee('1 draft waiting for approval.')
            ->assertSee('PV-2026-000001')
            ->set('status', 'paid')->assertDontSee('PV-2026-000001');
    });

    it('is closed to roles without expenses', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

        $this->get(route('expenses.vouchers'))->assertForbidden();
        $this->get(route('expenses.voucher', $this->pv))->assertForbidden();
    });
});
