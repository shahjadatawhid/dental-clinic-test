<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Enums\RoleName;
use App\Models\Patient;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->actingAs($this->reception = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Desk Dipa']));
    app(Settings::class)->setMany(['clinic.name' => 'Smile Dental Care', 'clinic.phone' => '01700000000']);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'patient_code' => 'FD-11-26-000001']);
    $drafts = app(InvoiceDrafts::class);
    $invoice = $drafts->standalone($this->patient);
    $drafts->addItem($invoice, ['description' => 'Root canal', 'unit_price' => '9000']);
    $drafts->addItem($invoice, ['description' => 'Mouthwash', 'unit_price' => '250', 'qty' => 2]);
    $this->invoice = $drafts->issue($invoice);
    $this->receipt = app(RecordPayment::class)->handle($this->patient, [
        'methods' => [['method' => 'cash', 'amount' => '5000'], ['method' => 'bkash', 'amount' => '1500', 'reference' => 'TRX8K2']],
        'legacy_voucher_no' => '4521',
    ]);
});

afterEach(fn () => Carbon::setTestNow());

describe('amount in words', function () {
    it('writes taka the Bangladeshi way, in lakh and crore', function (string $amount, string $words) {
        expect(Money::inWords($amount))->toBe($words);
    })->with([
        ['0', 'Zero Taka Only'],
        ['15', 'Fifteen Taka Only'],
        ['1500.50', 'One Thousand Five Hundred Taka and Fifty Paisa Only'],
        ['9500', 'Nine Thousand Five Hundred Taka Only'],
        ['150000', 'One Lakh Fifty Thousand Taka Only'],
        ['12345678', 'One Crore Twenty Three Lakh Forty Five Thousand Six Hundred Seventy Eight Taka Only'],
        ['2000000000', 'Two Hundred Crore Taka Only'],
    ]);
});

it('prints the bill with the clinic header, lines, totals and due', function () {
    $this->get(route('billing.invoice.print', $this->invoice))
        ->assertOk()
        ->assertSee('Smile Dental Care')
        ->assertSee('01700000000')
        ->assertSee('INV-2026-000001')
        ->assertSee('Nusrat Jahan')
        ->assertSee('FD-11-26-000001')
        ->assertSee('Root canal')
        ->assertSee('৳9,500')     // total
        ->assertSee('৳6,500')     // paid
        ->assertSee('৳3,000')     // due
        ->assertSee('Nine Thousand Five Hundred Taka Only');
});

it('prints the money receipt with methods, bills paid and what is still due', function () {
    $this->get(route('billing.receipt.print', $this->receipt))
        ->assertOk()
        ->assertSee('Money receipt')
        ->assertSee('RV-2026-000001')
        ->assertSee('Old V. No. 4521')
        ->assertSee('Six Thousand Five Hundred Taka Only')
        ->assertSee('bKash')->assertSee('TRX8K2')
        ->assertSee('INV-2026-000001')
        ->assertSee('Still due')
        ->assertSee('Desk Dipa');
});

it('marks voided documents clearly', function () {
    app(VoidBilling::class)->receipt($this->receipt, 'Entered twice');

    $this->get(route('billing.receipt.print', $this->receipt))->assertSee('VOID')->assertSee('Entered twice');
});

it('does not print drafts', function () {
    $draft = app(InvoiceDrafts::class)->standalone($this->patient);

    $this->get(route('billing.invoice.print', $draft))->assertNotFound();
});

it('links to printing from the bill page and after taking a payment', function () {
    Volt::test('billing.invoice', ['invoice' => $this->invoice])
        ->assertSee(route('billing.invoice.print', $this->invoice))
        ->assertSee(route('billing.receipt.print', $this->receipt));

    Volt::test('billing.take-payment')
        ->call('open', patientId: $this->patient->id, invoiceId: $this->invoice->id)
        ->call('save')
        ->assertSee(__('Print receipt'));
});

it('needs the billing permissions', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

    $this->get(route('billing.invoice.print', $this->invoice))->assertForbidden();
    $this->get(route('billing.receipt.print', $this->receipt))->assertForbidden();
});
