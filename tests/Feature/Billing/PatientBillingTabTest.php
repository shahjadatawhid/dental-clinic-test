<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);

    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['user_id' => $this->doctorUser->id]))->create();

    $drafts = app(InvoiceDrafts::class);
    $mine = $drafts->standalone($this->patient, $this->doctor);
    $drafts->addItem($mine, ['description' => 'Root canal', 'unit_price' => '3000']);
    $this->mine = $drafts->issue($mine);
    $other = $drafts->standalone($this->patient, Doctor::factory()->create());
    $drafts->addItem($other, ['description' => 'Scaling', 'unit_price' => '1000']);
    $this->other = $drafts->issue($other);
    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '3500']]]);
});

afterEach(fn () => Carbon::setTestNow());

function billingTab()
{
    return Volt::test('patients.show', ['patient' => test()->patient])->set('tab', 'billing');
}

it('shows what is due, the bills and the receipts', function () {
    billingTab()
        ->assertSee('INV-2026-000001')->assertSee('INV-2026-000002')
        ->assertSee('RV-2026-000001')
        ->assertViewHas('balance', ['due' => '500.00', 'credit' => '0.00', 'net' => '500.00'])
        ->assertSee('৳500')
        ->assertSee(route('billing.receipt.print', Receipt::sole()));
});

it('starts a new bill for the patient and opens it', function () {
    $page = billingTab()->call('newBill');

    $draft = Invoice::where('patient_id', $this->patient->id)->where('status', 'draft')->sole();
    $page->assertRedirect(route('billing.invoice', $draft));
});

it('takes a payment from the tab', function () {
    billingTab()->assertSee(__('Take payment'))->call('paymentRecorded')->assertSet('tab', 'billing');

    Volt::test('billing.take-payment')->call('open', patientId: $this->patient->id)
        ->set('methods.0.amount', '500')->call('save')->assertHasNoErrors()
        ->assertSee('now owes ৳0');
});

it('shows a doctor only their own issued bills, without amounts owed or receipts', function () {
    $this->actingAs($this->doctorUser);

    billingTab()
        ->assertSee('INV-2026-000001')
        ->assertDontSee('INV-2026-000002')
        ->assertDontSee('RV-2026-000001')
        ->assertDontSee(__('Take payment'))
        ->assertDontSee(__('New bill'))
        ->assertViewHas('balance', null);
});
