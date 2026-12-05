<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
});

afterEach(fn () => Carbon::setTestNow());

function issued(Patient $patient, string $total, string $date = '2026-11-30'): Invoice
{
    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone($patient);
    $invoice->update(['invoice_date' => $date]);
    $drafts->addItem($invoice, ['description' => 'Treatment', 'unit_price' => $total]);

    return $drafts->issue($invoice);
}

it('opens for a bill with its due amount filled in', function () {
    $invoice = issued($this->patient, '3000');

    Volt::test('billing.take-payment')
        ->call('open', patientId: $this->patient->id, invoiceId: $invoice->id)
        ->assertSet('mode', 'choose')
        ->assertSet('methods.0.amount', '3000.00')
        ->assertSet("toBill.{$invoice->id}", '3000.00')
        ->assertSee('owes ৳3,000');
});

it('takes a split payment, showing the totals live, and reports the new balance', function () {
    $invoice = issued($this->patient, '3000');

    Volt::test('billing.take-payment')
        ->call('open', patientId: $this->patient->id, invoiceId: $invoice->id)
        ->set('methods.0.amount', '1000')
        ->call('addMethod')
        ->set('methods.1.method', 'bkash')
        ->set('methods.1.amount', '500')
        ->set("toBill.{$invoice->id}", '1500')
        ->assertSee('Transaction ref.')
        ->assertViewHas('received', '1500.00')->assertViewHas('allocated', '1500.00')->assertViewHas('credit', '0.00')
        ->call('save')->assertHasErrors('methods.1.reference')
        ->set('methods.1.reference', 'TRX8K2')
        ->call('save')->assertHasNoErrors()
        ->assertSee('RV-2026-000001 — ৳1,500 received. Nusrat Jahan now owes ৳1,500.')
        ->assertDispatched('payment-recorded', patientId: $this->patient->id);

    expect($invoice->fresh()->balance)->toBe('1500.00')
        ->and(Receipt::sole()->methods)->toHaveCount(2);
});

it('pays the oldest bills first and shows any advance', function () {
    $older = issued($this->patient, '1500', '2026-11-10');
    $newer = issued($this->patient, '1000', '2026-11-20');

    Volt::test('billing.take-payment')
        ->call('open', patientId: $this->patient->id)
        ->assertSet('mode', 'oldest')
        ->set('methods.0.amount', '3000')
        ->assertViewHas('allocated', '2500.00')->assertViewHas('credit', '500.00')
        ->call('save')->assertHasNoErrors()
        ->assertSee('now owes ৳0');

    expect($older->fresh()->status)->toBe(InvoiceStatus::Paid)->and($newer->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('shows when the bill amounts are more than what was received', function () {
    $invoice = issued($this->patient, '3000');

    Volt::test('billing.take-payment')
        ->call('open', patientId: $this->patient->id, invoiceId: $invoice->id)
        ->set('methods.0.amount', '500')
        ->call('save')
        ->assertHasErrors('allocations');

    expect(Receipt::count())->toBe(0);
});

it('takes an advance from a patient with no bills', function () {
    Volt::test('billing.take-payment')
        ->call('open', patientId: $this->patient->id)
        ->assertSee('kept as an advance')
        ->set('methods.0.amount', '1000')
        ->call('save')->assertHasNoErrors();

    expect(Receipt::sole()->allocations)->toBeEmpty();
});

it('is on the bill page, which shows the payments afterwards', function () {
    $invoice = issued($this->patient, '3000');

    Volt::test('billing.invoice', ['invoice' => $invoice])->assertSee(__('Take payment'));

    Volt::test('billing.take-payment')->call('open', patientId: $this->patient->id, invoiceId: $invoice->id)->call('save');

    Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])
        ->assertSee('RV-2026-000001')
        ->assertSee('Paid')
        ->assertDontSee(__('Take payment'));
});

it('is only for those who may take money', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create()); // views payments, does not take them

    Volt::test('billing.take-payment')->call('open', patientId: $this->patient->id)->assertForbidden();
});
