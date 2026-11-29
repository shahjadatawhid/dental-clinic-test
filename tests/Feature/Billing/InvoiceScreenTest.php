<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\BillingStatus;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 18:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');

    $doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $doctorUser->id]))->create();
    $this->actingAs($doctorUser);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan', 'patient_code' => 'FD-11-26-000001']);
    $this->visit = Visit::factory()->for($doctor)->for($this->patient)->create();
    app(RecordTreatment::class)->add($this->visit, ['procedure_id' => Procedure::factory()->create(['name' => 'Scaling & polishing', 'default_price' => '2000'])->id]);
    app(CloseVisit::class)->handle($this->visit);

    $this->mouthwash = Procedure::factory()->create(['name' => 'Mouthwash', 'default_price' => '250']);
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
});

afterEach(fn () => Carbon::setTestNow());

it('makes the bill from Ready for billing and opens it', function () {
    $page = Volt::test('appointments.queue')->assertSee('Make bill')->call('makeBill', $this->visit->id);

    $invoice = Invoice::sole();
    $page->assertRedirect(route('billing.invoice', $invoice));
    expect($invoice->visit_id)->toBe($this->visit->id)->and($invoice->total)->toBe('2000.00');
});

it('shows a draft with its lines and lets reception add and remove lines', function () {
    $invoice = app(InvoiceDrafts::class)->fromVisit($this->visit);

    Volt::test('billing.invoice', ['invoice' => $invoice])
        ->assertSee('Draft bill')
        ->assertSee('Nusrat Jahan')
        ->assertSee('Scaling &amp; polishing', false)
        ->assertSee('Dr. Farhana Islam')
        ->set('line.procedure_id', $this->mouthwash->id)
        ->assertSet('line.description', 'Mouthwash')
        ->assertSet('line.unit_price', '250.00')
        ->set('line.qty', '2')
        ->call('addLine')
        ->assertHasNoErrors()
        ->assertSee('৳2,500')
        ->set('line.description', 'Toothbrush')
        ->call('addLine')->assertHasErrors('line.unit_price');

    $line = $invoice->items()->where('description', 'Mouthwash')->sole();
    Volt::test('billing.invoice', ['invoice' => $invoice])->call('removeLine', $line->id)->assertSee('৳2,000');
});

it('issues the bill and then shows it fixed, with what is due', function () {
    $invoice = app(InvoiceDrafts::class)->fromVisit($this->visit);

    Volt::test('billing.invoice', ['invoice' => $invoice])
        ->assertSee(__('Issue bill'))
        ->call('issue')
        ->assertHasNoErrors()
        ->assertSee('INV-2026-000001')
        ->assertSee('Unpaid')
        ->assertSee('Due')
        ->assertDontSee(__('Add line'))
        ->assertDontSee(__('Issue bill'));

    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Issued)
        ->and($this->visit->fresh()->billing_status)->toBe(BillingStatus::Billed);

    Volt::test('appointments.queue')->assertDontSee('Make bill');
});

it('shows why an empty bill cannot be issued', function () {
    $invoice = app(InvoiceDrafts::class)->standalone($this->patient);

    Volt::test('billing.invoice', ['invoice' => $invoice])->call('issue')->assertHasErrors('invoice')
        ->assertSee('Add at least one line');
});

it('lists bills and finds them by number or patient', function () {
    $issued = app(InvoiceDrafts::class)->issue(app(InvoiceDrafts::class)->fromVisit($this->visit));
    $other = app(InvoiceDrafts::class)->standalone(Patient::factory()->create(['full_name' => 'Rahim Uddin']));

    Volt::test('billing.invoices')
        ->assertSee('INV-2026-000001')->assertSee('Rahim Uddin')
        ->set('search', 'nusrat')->assertSee('INV-2026-000001')->assertDontSee('Rahim Uddin')
        ->set('search', '')->set('status', 'draft')->assertSee('Rahim Uddin')->assertDontSee('INV-2026-000001');

    $this->get(route('billing.invoice', $issued))->assertOk();
});

it('lets the accountant look but not change', function () {
    $invoice = app(InvoiceDrafts::class)->fromVisit($this->visit);
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

    Volt::test('billing.invoice', ['invoice' => $invoice])
        ->assertSee('Scaling &amp; polishing', false)
        ->assertDontSee(__('Add line'))
        ->assertDontSee(__('Issue bill'))
        ->call('issue')->assertForbidden();
});

it('keeps bills away from doctors', function () {
    $invoice = Invoice::factory()->create();
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

    $this->get(route('billing.invoice', $invoice))->assertForbidden();
    $this->get(route('billing.invoices'))->assertForbidden();
});
