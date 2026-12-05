<?php

use App\Actions\Billing\ApplyCredit;
use App\Actions\Billing\OpeningBalances;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Actions\Patients\MergePatients;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\OpeningBalance;
use App\Models\Patient;
use App\Models\User;
use App\Services\BalanceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-12-03 11:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create();
    $this->actingAs($this->accountant);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $this->ob = app(OpeningBalances::class);
    $this->balances = app(BalanceService::class);
});

afterEach(fn () => Carbon::setTestNow());

it('🧪 records an old due as its own bill and includes it in what the patient owes', function () {
    $ob = $this->ob->record($this->patient, ['amount' => '2,500', 'as_of' => '2025-10-15', 'source_ref' => 'Ledger 2025 p. 41']);

    $bill = $ob->invoice;
    expect($ob->amount)->toBe('2500.00')
        ->and($bill->kind)->toBe(Invoice::KIND_OPENING_BALANCE)
        ->and($bill->isOpeningBalance())->toBeTrue()
        ->and($bill->invoice_no)->toBe('OB-2025-000001')
        ->and($bill->invoice_date->toDateString())->toBe('2025-10-15')
        ->and($bill->status)->toBe(InvoiceStatus::Issued)
        ->and($bill->balance)->toBe('2500.00')
        ->and($bill->items->sole()->description)->toBe('Opening balance from old records (Ledger 2025 p. 41)')
        ->and($ob->created_by)->toBe($this->accountant->id)
        ->and($this->balances->forPatient($this->patient)['due'])->toBe('2500.00');
});

it('is paid like any bill, oldest first', function () {
    $ob = $this->ob->record($this->patient, ['amount' => '1000', 'as_of' => '2025-10-15']);
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '600']]]);

    expect($ob->invoice->fresh())->balance->toBe('400.00')->status->toBe(InvoiceStatus::PartiallyPaid);

    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '500']], 'as_advance' => true]);
    app(ApplyCredit::class)->handle($this->patient, $ob->invoice);
    expect($ob->invoice->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('refuses the same amount on the same date twice, but not after a void', function () {
    $first = $this->ob->record($this->patient, ['amount' => '1000', 'as_of' => '2025-10-15']);

    expect(fn () => $this->ob->record($this->patient, ['amount' => '1000.00', 'as_of' => '2025-10-15']))->toThrow(ValidationException::class, 'already entered (OB-2025-000001)');

    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    app(VoidBilling::class)->invoice($first->invoice, 'Typed the wrong patient');
    expect($this->ob->record($this->patient, ['amount' => '1000', 'as_of' => '2025-10-15'])->invoice->invoice_no)->toBe('OB-2025-000002')
        ->and($this->balances->forPatient($this->patient)['due'])->toBe('1000.00');
});

it('checks the amount and date', function () {
    expect(fn () => $this->ob->record($this->patient, ['amount' => '0', 'as_of' => '2025-10-15']))->toThrow(ValidationException::class)
        ->and(fn () => $this->ob->record($this->patient, ['amount' => 'abc', 'as_of' => '2025-10-15']))->toThrow(ValidationException::class)
        ->and(fn () => $this->ob->record($this->patient, ['amount' => '100', 'as_of' => '2026-12-04']))->toThrow(ValidationException::class)
        ->and(fn () => $this->ob->record($this->patient, ['amount' => '100']))->toThrow(ValidationException::class, 'date it was owed');
});

it('is entered only by the manager or accountant', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    expect(fn () => $this->ob->record($this->patient, ['amount' => '100', 'as_of' => '2025-10-15']))->toThrow(AuthorizationException::class);

    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    expect($this->ob->record($this->patient, ['amount' => '100', 'as_of' => '2025-10-15']))->toBeInstanceOf(OpeningBalance::class);
});

it('moves with the patient when records are merged', function () {
    $ob = $this->ob->record($this->patient, ['amount' => '700', 'as_of' => '2025-10-15']);
    $keep = Patient::factory()->create();
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    app(MergePatients::class)->handle($this->patient, $keep, 'Same person registered twice');

    expect($ob->fresh()->patient_id)->toBe($keep->id)
        ->and($ob->invoice->fresh()->patient_id)->toBe($keep->id)
        ->and($this->balances->forPatient($keep)['due'])->toBe('700.00');
});

describe('screens', function () {
    it('adds it from the patient\'s Billing tab and marks it in the lists', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('patients.show', ['patient' => $this->patient])
            ->set('tab', 'billing')
            ->call('openOpeningBalance')
            ->set('opening.amount', '2500')
            ->set('opening.as_of', '2025-10-15')
            ->set('opening.source_ref', 'Ledger 2025 p. 41')
            ->call('saveOpeningBalance')
            ->assertHasNoErrors()
            ->assertSee('Opening balance ৳2,500 added (OB-2025-000001).')
            ->assertSee('OB-2025-000001');

        $bill = Invoice::sole();
        Volt::test('billing.invoice', ['invoice' => $bill])->assertSee('Opening balance — from old records');
        Volt::test('billing.invoices')->assertSee('OB-2025-000001')->assertSee('Opening balance');
    });

    it('shows form errors', function () {
        Volt::test('patients.show', ['patient' => $this->patient])
            ->set('tab', 'billing')->call('openOpeningBalance')->call('saveOpeningBalance')
            ->assertHasErrors(['opening.amount', 'opening.as_of']);
    });

    it('offers the button only to those who may enter old dues', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        Volt::test('patients.show', ['patient' => $this->patient])->set('tab', 'billing')->assertDontSee('Add opening balance');
    });
});
