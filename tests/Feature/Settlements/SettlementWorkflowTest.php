<?php

use App\Actions\Expenses\PaymentVouchers;
use App\Actions\Settlements\SavePlan;
use App\Actions\Settlements\SettlementWorkflow;
use App\Actions\Settlements\Statements;
use App\Enums\PayeeType;
use App\Enums\PaymentVoucherStatus;
use App\Enums\RoleName;
use App\Enums\SettlementStatus;
use App\Models\Doctor;
use App\Models\ExpenseCategory;
use App\Models\Settlement;
use App\Models\User;
use App\Settlements\Presets;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

// Dr. Rahman on a 40,000 monthly salary: January's statement is payable 40,000.
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->seed(ExpenseCategorySeeder::class);
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create();
    $this->owner = User::factory()->withRole(RoleName::Owner)->create();
    $this->actingAs($this->accountant);
    $this->doctor = Doctor::factory()->create();
    app(SavePlan::class)->handle($this->doctor, [...Presets::all()['salary']['form'], 'effective_from' => '2025-01-01']);
    $this->statement = app(Statements::class)->generate($this->doctor, Carbon::parse('2025-01-01'), Carbon::parse('2025-01-31'));
    $this->workflow = app(SettlementWorkflow::class);
    $this->approve = function () {
        $this->actingAs($this->owner);
        $this->workflow->approve($this->statement);
        $this->actingAs($this->accountant);
    };
});

it('is approved by the owner, not by the accountant who made it', function () {
    expect(fn () => $this->workflow->approve($this->statement))->toThrow(AuthorizationException::class);

    ($this->approve)();

    expect($this->statement->fresh()->status)->toBe(SettlementStatus::Approved)
        ->and($this->statement->fresh()->approved_by)->toBe($this->owner->id)
        ->and(fn () => app(Statements::class)->addAdjustment($this->statement, '100', 'Late bonus'))->toThrow(ValidationException::class, 'no longer change');
});

it('is paid through a payment voucher to the doctor', function () {
    ($this->approve)();
    $voucher = $this->workflow->writeVoucher($this->statement, ['method' => 'cash']);

    expect($voucher->amount)->toBe('40000.00')
        ->and($voucher->category->code)->toBe(ExpenseCategory::SETTLEMENT)
        ->and($voucher->payee->type)->toBe(PayeeType::Doctor)
        ->and($voucher->payee->name)->toBe($this->doctor->name)
        ->and($voucher->source->is($this->statement))->toBeTrue()
        ->and($this->statement->fresh()->status)->toBe(SettlementStatus::Approved)
        ->and(fn () => $this->workflow->writeVoucher($this->statement, ['method' => 'cash']))->toThrow(ValidationException::class, 'already exists');

    // The voucher goes through its own steps; paying it pays the statement.
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    app(PaymentVouchers::class)->approve($voucher);
    app(PaymentVouchers::class)->pay($voucher->fresh(), today()->toDateString());

    expect($this->statement->fresh()->status)->toBe(SettlementStatus::Paid);
});

it('is unpaid again when its paid voucher is voided', function () {
    ($this->approve)();
    $voucher = $this->workflow->writeVoucher($this->statement, ['method' => 'cash']);
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    app(PaymentVouchers::class)->approve($voucher);
    app(PaymentVouchers::class)->pay($voucher->fresh(), today()->toDateString());
    $this->actingAs($this->accountant);
    app(PaymentVouchers::class)->void($voucher->fresh(), 'Paid the wrong doctor');

    expect($this->statement->fresh()->status)->toBe(SettlementStatus::Approved)
        ->and($this->statement->fresh()->payment_voucher_id)->toBeNull()
        ->and($this->workflow->writeVoucher($this->statement, ['method' => 'bkash'])->status)->toBe(PaymentVoucherStatus::Draft);
});

it('can\'t be paid before approval or with nothing payable', function () {
    expect(fn () => $this->workflow->writeVoucher($this->statement, ['method' => 'cash']))->toThrow(ValidationException::class, 'Approve the statement');

    app(Statements::class)->addAdjustment($this->statement, '-40000', 'Advance covers it all');
    ($this->approve)();

    expect(fn () => $this->workflow->writeVoucher($this->statement, ['method' => 'cash']))->toThrow(ValidationException::class, 'Nothing is payable');
});

describe('void', function () {
    it('voids a draft with a reason and frees its period', function () {
        expect(fn () => $this->workflow->void($this->statement, 'no'))->toThrow(ValidationException::class, 'at least 5');

        $this->workflow->void($this->statement, 'Wrong period chosen');

        expect($this->statement->fresh()->status)->toBe(SettlementStatus::Void)
            ->and(app(Statements::class)->generate($this->doctor, Carbon::parse('2025-01-01'), Carbon::parse('2025-01-31'))->status)->toBe(SettlementStatus::Draft);
    });

    it('needs the owner once approved, and the voucher voided first', function () {
        ($this->approve)();
        $voucher = $this->workflow->writeVoucher($this->statement, ['method' => 'cash']);

        expect(fn () => $this->workflow->void($this->statement, 'Wrong period chosen'))->toThrow(AuthorizationException::class);
        $this->actingAs($this->owner);
        expect(fn () => $this->workflow->void($this->statement, 'Wrong period chosen'))->toThrow(ValidationException::class, 'Void it first');

        $this->actingAs($this->accountant);
        app(PaymentVouchers::class)->void($voucher, 'Not needed');
        $this->actingAs($this->owner);
        $this->workflow->void($this->statement, 'Wrong period chosen');

        expect($this->statement->fresh()->status)->toBe(SettlementStatus::Void);
    });
});

describe('the screen', function () {
    it('takes a statement from approval to a voucher', function () {
        $this->actingAs($this->owner);
        Volt::test('settlements.statement', ['settlement' => $this->statement])->call('approve')->assertSee('Approved. The figures can no longer change.');

        $this->actingAs($this->accountant);
        Volt::test('settlements.statement', ['settlement' => $this->statement])
            ->assertSee('Write payment voucher for ৳40,000')
            ->set('method', 'bkash')->set('reference', 'TRX123')->call('writeVoucher')
            ->assertSee('Payment voucher written.');

        expect(Settlement::query()->sole()->voucher->method->value)->toBe('bkash');
    });

    it('tells the accountant a draft waits for the owner', function () {
        Volt::test('settlements.statement', ['settlement' => $this->statement])->assertSee('Waiting for approval by the owner.')->assertDontSee('Approve this statement?');
    });
});
