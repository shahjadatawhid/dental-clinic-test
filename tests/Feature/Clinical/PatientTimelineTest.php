<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Actions\Patients\MedicalRecords;
use App\Actions\Visits\CloseVisit;
use App\Actions\Visits\RecordTreatment;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use App\Services\PatientTimeline;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create(['name' => 'Dr. Farhana']);
    $doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->patient = Patient::factory()->create();
    $this->actingAs($this->doctorUser);

    Carbon::setTestNow('2026-11-20 10:00');
    app(MedicalRecords::class)->addAlert($this->patient, ['type' => 'allergy', 'title' => 'Penicillin', 'severity' => 'high', 'source' => 'patient']);

    Carbon::setTestNow('2026-11-25 18:00');
    $this->visit = Visit::factory()->for($doctor)->for($this->patient)->create(['visit_date' => '2026-11-25', 'diagnosis' => 'Caries 36']);
    app(RecordTreatment::class)->add($this->visit, ['procedure_id' => Procedure::factory()->create(['name' => 'Filling (GIC)', 'default_price' => '1500'])->id, 'tooth_number' => '36']);
    app(CloseVisit::class)->handle($this->visit);

    Carbon::setTestNow('2026-11-25 18:30');
    $this->actingAs($this->reception = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Desk Dipa']));
    $bill = app(InvoiceDrafts::class)->issue(app(InvoiceDrafts::class)->fromVisit($this->visit));
    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '1500']]]);

    Carbon::setTestNow('2026-12-01 10:00');
});

afterEach(fn () => Carbon::setTestNow());

it('lists what happened, newest first, with who did it', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    $titles = app(PatientTimeline::class)->for($this->patient, auth()->user())->pluck('title')->all();

    expect($titles)->toBe([
        'Paid ৳1,500 (RV-2026-000001)',
        'Bill INV-2026-000001 — ৳1,500',
        'Filling (GIC) · 36',
        'Visit with Dr. Farhana Islam',
        'Allergy alert: Penicillin',
    ]);
});

it('only shows each kind of event to those who may see it', function () {
    // Reception: alerts, bills and payments — no visits or treatments.
    $kinds = app(PatientTimeline::class)->for($this->patient, $this->reception)->pluck('kind')->unique()->values()->all();
    expect($kinds)->toEqualCanonicalizing(['payment', 'bill', 'alert']);

    // A doctor: visits, treatments, alerts — no money.
    $kinds = app(PatientTimeline::class)->for($this->patient, $this->doctorUser)->pluck('kind')->unique()->values()->all();
    expect($kinds)->toEqualCanonicalizing(['visit', 'treatment', 'alert']);
});

it('is a tab on the profile, linking to the visit and bill', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    Volt::test('patients.show', ['patient' => $this->patient])
        ->set('tab', 'timeline')
        ->assertSee('Visit with Dr. Farhana Islam')
        ->assertSee('Caries 36')
        ->assertSee('Wed 25 Nov 2026, 18:30 · Desk Dipa')
        ->assertSee(route('visits.show', $this->visit));
});

it('shows the patient\'s lab work and how far it got, never what the lab charges', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $lab = app(SaveLab::class)->handle(null, ['name' => 'Pearl Dental Lab']);
    $order = app(LabOrders::class)->create($this->patient, ['lab_id' => $lab->id, 'work_type' => 'crown', 'doctor_id' => $this->visit->doctor_id, 'tooth_numbers' => '36', 'cost' => '3500']);
    app(LabOrders::class)->send($order, null, '2026-12-08');

    $lab = app(PatientTimeline::class)->for($this->patient, auth()->user())->firstWhere('kind', 'lab');

    expect($lab['title'])->toBe("Lab work {$order->order_no} — Crown at Pearl Dental Lab")
        ->and($lab['detail'])->toBe('Sent on 1 Dec 2026, due 8 Dec 2026');
    Volt::test('patients.show', ['patient' => $this->patient])->set('tab', 'timeline')->assertSee('Pearl Dental Lab')->assertDontSee('3,500');
});
