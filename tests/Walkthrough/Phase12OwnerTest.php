<?php

use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PaymentVoucher;
use App\Models\Settlement;
use App\Models\User;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Test plan, phase 12 (docs/testing/test-plan.md): the owner sees nearly everything and
 * changes almost nothing — only approving and voiding doctors' statements.
 * On the QA database, rolled back.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->owner = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Owner))->firstOrFail();
    $this->actingAs($this->owner);
});

it('12.1 sees patients, appointments, bills, dues, expenses, labs with costs, stock, settlements, reports and the audit', function () {
    $patient = Patient::query()->firstOrFail();
    $invoice = Invoice::query()->firstOrFail();
    $voucher = PaymentVoucher::query()->firstOrFail();
    $settlement = Settlement::query()->firstOrFail();

    foreach ([
        route('patients.index'), route('patients.show', $patient), route('appointments.calendar'), route('appointments.queue'),
        route('billing.invoices'), route('billing.invoice', $invoice), route('billing.dues'), route('reports.adjustments'),
        route('expenses.index'), route('expenses.vouchers'), route('expenses.voucher', $voucher),
        route('lab.orders'), route('lab.bills'), route('inventory.items'), route('inventory.alerts'),
        route('settlements.statements'), route('settlements.statement', $settlement), route('settlements.plans'),
        route('closing.index'), route('closing.periods'), route('admin.audit.index'), route('staff.index'), route('admin.users.index'),
    ] as $url) {
        expect($this->get($url)->status())->toBe(200, $url);
    }
});

it('12.2 has no buttons to change things, and is refused if it tries', function () {
    $this->get(route('patients.index'))->assertDontSee('Register patient');
    $this->get(route('billing.invoices'))->assertDontSee('New bill');
    $this->get(route('billing.dues'))->assertDontSee('Take payment');
    $this->get(route('expenses.vouchers'))->assertDontSee('New voucher');
    $this->get(route('staff.index'))->assertDontSee('Add staff member');
    $this->get(route('lab.orders'))->assertDontSee('New lab order');
    $this->get(route('settlements.plan', Doctor::query()->firstOrFail()))->assertDontSee('Save plan');

    $this->get(route('patients.create'))->assertForbidden();
    $this->get(route('staff.create'))->assertForbidden();
    $this->get(route('admin.users.create'))->assertForbidden();
    Volt::test('billing.take-payment')->call('open', Patient::query()->value('id'))->assertForbidden();
    Volt::test('expenses.voucher-form')->call('open')->assertForbidden();
    Volt::test('settlements.settings')->call('newCost')->assertForbidden();
    expect($this->owner->can('invoices.create'))->toBeFalse()
        ->and($this->owner->can('payments.create'))->toBeFalse()
        ->and($this->owner->can('settings.manage'))->toBeFalse();
});

it('12.3 approves and voids doctors\' statements', function () {
    expect($this->owner->can('settlements.approve'))->toBeTrue();
    $approved = Settlement::query()->where('status', 'approved')->whereNull('payment_voucher_id')->firstOrFail();

    Volt::test('settlements.statement', ['settlement' => $approved])->set('voidReason', 'Figures disputed by the doctor')->call('voidStatement')->assertHasNoErrors();
    expect($approved->fresh()->status->value)->toBe('void');
});

it('12.4 sees and exports every report', function () {
    foreach (['collection', 'appointments', 'income', 'cash-flow', 'adjustments', 'follow-ups', 'labs', 'stock', 'history', 'settlements'] as $r) {
        $this->get(route('reports.'.$r))->assertOk();
    }
    $range = ['from' => today()->startOfMonth()->toDateString(), 'to' => today()->toDateString()];
    $this->get(route('reports.collection.export', $range))->assertOk();
    $this->get(route('billing.dues.export'))->assertOk();
    $this->get(route('expenses.export', $range))->assertForbidden(); // expenses.export is the accountant's
});

it('12.5 sees the imports but cannot run one', function () {
    $this->get(route('imports.index'))->assertOk()->assertDontSee('wire:model="file"', false);
    $this->get(route('billing.refunds'))->assertForbidden(); // a work queue for those who ask for or approve refunds
    $this->get(route('imports.sample', 'patients'))->assertForbidden();
    Volt::test('imports.index')->call('start', 'patients')->assertForbidden();
    expect($this->owner->can('imports.run'))->toBeFalse();
});
