<?php

/*
 * P1-01: one patient's whole day through the real screens, as each role:
 * reception books and checks in → the doctor calls in, writes notes and treatments and
 * closes the visit → reception makes and issues the bill and takes a split payment →
 * the day is counted and closed, after which that money is locked.
 */

use App\Actions\Schedules\SaveDoctorSchedule;
use App\Enums\AppointmentStatus;
use App\Enums\BillingStatus;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\DailyClosing;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Receipt;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

it('takes a patient from booking to a closed day', function () {
    Carbon::setTestNow('2026-11-30 09:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');

    $reception = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Desk Dipa']);
    $doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $manager = User::factory()->withRole(RoleName::Manager)->create();
    $doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $doctorUser->id]))->create(['default_slot_minutes' => 30]);
    app(SaveDoctorSchedule::class)->handle($doctor, '2026-11-01', [['weekday' => CarbonInterface::MONDAY, 'start_time' => '17:00', 'end_time' => '21:00']]);
    $type = AppointmentType::factory()->create(['name' => 'Consultation', 'default_minutes' => 30, 'sort_order' => 1]);
    $rct = Procedure::factory()->toothSpecific()->create(['name' => 'Root canal (back tooth)', 'default_price' => '9000']);
    $xray = Procedure::factory()->create(['name' => 'X-ray (IOPA)', 'default_price' => '300']);

    // 1. Reception registers the patient and books 17:30 with Dr. Farhana.
    $this->actingAs($reception);
    Volt::test('patients.form')
        ->set('form.full_name', 'Nusrat Jahan')->set('form.gender', 'female')->set('form.age_years', '34')->set('form.phone', '01711000000')
        ->call('save')->assertHasNoErrors();
    $patient = Patient::sole();
    expect($patient->patient_code)->toBe('FD-11-26-000001');

    Volt::test('appointments.book')
        ->call('open', doctorId: $doctor->id, date: '2026-11-30', patientId: $patient->id)
        ->set('typeId', $type->id)
        ->call('pickSlot', '17:30')
        ->set('reason', 'Pain in lower left tooth')
        ->call('save')->assertHasNoErrors();
    $appointment = Appointment::sole();

    // 2. She arrives and is checked in: queue number 1.
    Carbon::setTestNow('2026-11-30 17:25');
    Volt::test('appointments.queue')->call('checkIn', $appointment->id)->assertSee('queue no. 1');

    // 3. The doctor calls her in; the visit opens with reception's note as the complaint.
    $this->actingAs($doctorUser);
    Volt::test('appointments.my-queue')->call('start', $appointment->id)->assertSee('Now with Nusrat Jahan.');
    $visit = $appointment->fresh()->visit;
    expect($visit->chief_complaint)->toBe('Pain in lower left tooth');

    Carbon::setTestNow('2026-11-30 18:10');
    Volt::test('visits.show', ['visit' => $visit])
        ->set('form.diagnosis', 'Irreversible pulpitis 36')->call('save')->assertHasNoErrors()
        ->set('treatment.procedure_id', $rct->id)->set('treatment.tooth_number', '36')->call('addTreatment')->assertHasNoErrors()
        ->set('treatment.procedure_id', $xray->id)->set('treatment.tooth_number', '36')->call('addTreatment')->assertHasNoErrors()
        ->assertSee('Total: ৳9,300')
        ->call('closeVisit')->assertHasNoErrors();
    expect($visit->fresh()->status)->toBe(VisitStatus::Closed)
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::Completed);

    // 4. Reception makes the bill from "Ready for billing", issues it, and takes 5,000 cash + 4,300 bKash.
    $this->actingAs($reception);
    Volt::test('billing.ready-list')->assertSee('Nusrat Jahan')->call('makeBill', $visit->id);
    $invoice = Invoice::sole();
    Volt::test('billing.invoice', ['invoice' => $invoice])->call('issue')->assertHasNoErrors()->assertSee('INV-2026-000001');

    Volt::test('billing.take-payment')
        ->call('open', patientId: $patient->id, invoiceId: $invoice->id)
        ->set('methods.0.amount', '5000')
        ->call('addMethod')->set('methods.1.method', 'bkash')->set('methods.1.amount', '4300')->set('methods.1.reference', 'TRX8K2')
        ->set("toBill.{$invoice->id}", '9300')
        ->call('save')->assertHasNoErrors()
        ->assertSee('RV-2026-000001 — ৳9,300 received. Nusrat Jahan now owes ৳0.');
    expect($invoice->fresh()->status)->toBe(InvoiceStatus::Paid)
        ->and($visit->fresh()->billing_status)->toBe(BillingStatus::Billed);

    // 5. End of day: the count matches and the day is closed; its money is now locked.
    Carbon::setTestNow('2026-11-30 21:30');
    Volt::test('closing.index')
        ->set('counted.cash', '5000')->set('counted.bkash', '4300')
        ->call('closeDay')->assertHasNoErrors()
        ->assertSee('30 Nov 2026 closed by Desk Dipa');
    expect(DailyClosing::sole()->difference)->toBe('0.00');

    $this->actingAs($manager);
    Volt::test('billing.invoice', ['invoice' => $invoice->fresh()])
        ->call('askVoidReceipt', Receipt::sole()->id)->set('voidReason', 'Testing the lock')
        ->call('voidReceipt')->assertHasErrors('voidReason');
    expect(Receipt::sole()->status->value)->toBe('issued');

    Carbon::setTestNow();
});
