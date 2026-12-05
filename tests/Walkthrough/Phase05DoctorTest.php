<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\InventoryItem;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Medicine;
use App\Models\Prescription;
use App\Models\PrescriptionTemplate;
use App\Models\Procedure;
use App\Models\Settlement;
use App\Models\Treatment;
use App\Models\User;
use App\Models\Visit;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/*
 * Test plan, phase 5 (docs/testing/test-plan.md): the doctor (Dr. Nusrat Jahan) calls a
 * patient in, writes notes, alerts and history, records treatments, the chart, a plan,
 * files and consent, supplies, a prescription and a lab order, then closes the visit.
 * On the QA database, rolled back. Dr. Nusrat works Saturday evenings, so the clock is
 * set to a Saturday at 17:40, when the 17:00 patient has arrived.
 */
uses(TestCase::class, DatabaseTransactions::class);

beforeEach(function () {
    expect(config('database.connections.mysql.database'))->toBe('dental_clinic_qa', 'Run the walkthrough on the QA database (see Phase01CommonTest).');
    $this->travelTo(Carbon::parse('saturday')->setTime(17, 40));
    Storage::fake('local');
    Storage::fake(config('filesystems.default'));
    $this->doctorUser = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Doctor))->firstOrFail();
    $this->doctor = Doctor::query()->whereHas('staff', fn ($q) => $q->where('user_id', $this->doctorUser->id))->firstOrFail();
    $this->actingAs($this->doctorUser);
});

/** Reception checks in the doctor's first patient today; the doctor starts treatment. Returns the open visit. */
function startFirstPatient(): Visit
{
    $a = Appointment::onDate(today())->where('doctor_id', test()->doctor->id)->where('status', AppointmentStatus::Confirmed)
        ->whereNotNull('patient_id')->orderBy('starts_at')->firstOrFail();
    app(CheckInAppointment::class)->handle($a);

    Volt::test('appointments.my-queue')->call('start', $a->id)->assertHasNoErrors();

    return Visit::query()->where('appointment_id', $a->id)->sole();
}

describe('5.A my queue', function () {
    it('5.1 shows only the doctor\'s own patients today, with queue numbers', function () {
        $mine = Appointment::onDate(today())->where('doctor_id', $this->doctor->id)->with('patient')->get();
        $a = $mine->firstWhere('status', AppointmentStatus::Confirmed);
        app(CheckInAppointment::class)->handle($a);

        $page = $this->get(route('appointments.my-queue'))->assertOk()->assertSee($a->displayName());
        $others = Appointment::onDate(today())->where('doctor_id', '!=', $this->doctor->id)->whereNotNull('patient_id')->with('patient')->get()
            ->reject(fn ($o) => $mine->contains(fn ($m) => $m->displayName() === $o->displayName()));
        foreach ($others as $o) {
            $page->assertDontSee($o->displayName());
        }
        expect($a->fresh()->queue_no)->not->toBeNull();
    });

    it('5.2 starts treatment and opens the visit', function () {
        $visit = startFirstPatient();

        expect($visit->appointment->status)->toBe(AppointmentStatus::InTreatment)
            ->and($visit->isOpen())->toBeTrue();
    });

    it('5.3 sees only their own appointments', function () {
        $others = Appointment::query()->where('doctor_id', '!=', $this->doctor->id)->firstOrFail();

        Volt::test('appointments.calendar')->call('select', $others->id)->assertStatus(404);
        Volt::test('appointments.calendar')->set('date', $others->starts_at->toDateString())->assertDontSee($others->displayName());
    });
});

describe('5.B the visit workspace', function () {
    it('5.4–5.5 opens the workspace and saves notes', function () {
        $visit = startFirstPatient();
        $this->get(route('visits.show', $visit))->assertOk()->assertSee($visit->patient->full_name);

        Volt::test('visits.show', ['visit' => $visit])
            ->set('form.chief_complaint', 'Pain in lower left molar')->set('form.examination', 'Deep caries 36')
            ->set('form.diagnosis', 'Irreversible pulpitis 36')->call('save')->assertHasNoErrors();

        expect($visit->fresh()->diagnosis)->toBe('Irreversible pulpitis 36');
    });

    it('5.6–5.7 adds an alert (seen on profile and queue) and medical history', function () {
        $visit = startFirstPatient();
        $patient = $visit->patient;

        Volt::test('patients.medical', ['patient' => $patient])->set('alert.title', 'Penicillin allergy')->call('addAlert')->assertHasNoErrors();
        Volt::test('patients.medical', ['patient' => $patient])->set('history.condition', 'Diabetes')->set('history.since', '2019')->call('saveHistory')->assertHasNoErrors();

        $this->get(route('visits.show', $visit))->assertSee('Penicillin allergy');
        $this->get(route('patients.show', $patient))->assertSee('Penicillin allergy');
        $this->get(route('appointments.my-queue'))->assertSee('Penicillin allergy');
        expect($patient->medicalHistory()->where('condition', 'Diabetes')->exists())->toBeTrue();
    });

    it('5.8–5.9 records treatments, shows a changed price, and voids one with a reason', function () {
        $visit = startFirstPatient();
        $p = Procedure::active()->where('is_tooth_specific', true)->firstOrFail();
        $catalog = $p->priceOn($visit->visit_date);

        $c = Volt::test('visits.show', ['visit' => $visit])
            ->set('treatment.procedure_id', (string) $p->id)->assertSet('treatment.price', $catalog)
            ->set('treatment.tooth_number', '36')->set('treatment.surface', 'O')
            ->set('treatment.price', (string) ((float) $catalog + 500))->assertViewHas('priceDiffers', true)
            ->call('addTreatment')->assertHasErrors('treatment.price_reason')
            ->set('treatment.price_reason', 'Extra canal')->call('addTreatment')->assertHasNoErrors();

        $t = $visit->treatments()->sole();
        $c->call('askVoid', $t->id)->set('voidReason', '')->call('voidTreatment')->assertHasErrors('voidReason')
            ->set('voidReason', 'Entered on the wrong tooth')->call('voidTreatment')->assertHasNoErrors();

        expect(Treatment::query()->whereKey($t->id)->exists())->toBeTrue()
            ->and($t->fresh()->status->value)->not->toBe('done');
    });

    it('5.10–5.11 charts a tooth, switches to the child chart, and shows the tooth\'s history', function () {
        $visit = startFirstPatient();

        Volt::test('clinical.dental-chart', ['patient' => $visit->patient, 'visitId' => $visit->id])
            ->call('select', '36')->set('form.condition', 'caries')->set('form.surfaces', 'O')->call('record')->assertHasNoErrors()
            ->set('dentition', 'child')->assertOk()
            ->set('dentition', 'adult')->call('select', '36')->assertSee('Caries');
    });

    it('5.12 builds a plan, totals it, accepts it and links a treatment to it', function () {
        $visit = startFirstPatient();
        $patient = $visit->patient;
        $p = Procedure::active()->where('is_tooth_specific', true)->firstOrFail();

        $c = Volt::test('clinical.treatment-plans', ['patient' => $patient])->call('startPlan')->set('plan.title', 'Lower left rehab')->call('createPlan')->assertHasNoErrors();
        $plan = $patient->treatmentPlans()->latest('id')->firstOrFail();
        $c->call('openItem', $plan->id)->set('item.procedure_id', (string) $p->id)->set('item.tooth_number', '36')->set('item.estimated_price', '8000')->call('addItem')->assertHasNoErrors()
            ->call('openItem', $plan->id)->set('item.procedure_id', (string) $p->id)->set('item.tooth_number', '37')->set('item.estimated_price', '7000')->call('addItem')->assertHasNoErrors()
            ->assertSee('15,000')
            ->call('ask', 'accept', $plan->id)->call('confirm')->assertHasNoErrors();
        expect($plan->fresh()->status->value)->toBe('accepted');

        $item = $plan->items()->orderBy('id')->first();
        Volt::test('visits.show', ['visit' => $visit])->call('usePlanItem', $item->id)->assertSet('treatment.price', '8000.00')->call('addTreatment')->assertHasNoErrors();
        expect($visit->treatments()->sole()->treatment_plan_item_id)->toBe($item->id);
        Volt::test('clinical.treatment-plans', ['patient' => $patient])->assertSee('1 of 2');
    });

    it('5.13 uploads an x-ray and previews it', function () {
        $visit = startFirstPatient();

        $c = Volt::test('clinical.files', ['patient' => $visit->patient, 'visitId' => $visit->id])
            ->set('uploads', [UploadedFile::fake()->image('xray 36.jpg', 800, 600)])->set('meta.kind', 'xray')->set('meta.tooth_number', '36')
            ->call('upload')->assertHasNoErrors();
        $file = $visit->patient->files()->sole();
        $c->call('preview', $file->id)->assertSet('viewing', $file->id);
        $this->get(route('files.show', $file))->assertOk();
    });

    it('5.14 records a consent with a scan', function () {
        $visit = startFirstPatient();

        Volt::test('patients.consents', ['patient' => $visit->patient])->call('startAdd')
            ->set('form.details', 'Root canal treatment, tooth 36')->set('scan', UploadedFile::fake()->createWithContent('consent.pdf', '%PDF-1.4
1 0 obj<<>>endobj
trailer<<>>
%%EOF'))
            ->call('save')->assertHasNoErrors()->assertSee('Consent recorded.');
    });

    it('5.15 uses supplies on the visit and stock goes down', function () {
        $visit = startFirstPatient();
        $item = InventoryItem::query()->active()->where('qty_on_hand', '>=', 1)->firstOrFail();
        $before = (float) $item->qty_on_hand;

        Volt::test('inventory.visit-supplies', ['visit' => $visit])->set('itemId', (string) $item->id)->set('qty', '1')->call('add')->assertHasNoErrors();

        expect((float) $item->fresh()->qty_on_hand)->toBe($before - 1);
    });
});

describe('5.C prescriptions', function () {
    it('5.16–5.17 writes a prescription, saves it as a template and reuses it', function () {
        $visit = startFirstPatient();
        $amox = Medicine::query()->active()->where('generic_name', 'like', 'Amoxicillin%')->firstOrFail();

        $c = Volt::test('prescriptions.panel', ['visit' => $visit])
            ->call('pick', $amox->id)->set('line.dose', '500 mg')->call('quick', 'frequency', '1+1+1')->call('quick', 'duration', '7 days')->call('quick', 'instructions', 'After meals')
            ->call('saveLine')->assertHasNoErrors()
            ->set('details.advice', 'Warm salt-water rinse')->set('details.follow_up_on', today()->addWeek()->toDateString())
            ->set('savingTemplate', true)->set('templateName', 'After RCT')->call('saveTemplate')->assertHasNoErrors()
            ->call('issue')->assertHasNoErrors()->assertSee('issued');

        $rx = $visit->prescriptions()->where('status', 'issued')->sole();
        expect($rx->items()->sole()->duration)->toBe('7 days')->and($rx->advice)->toBe('Warm salt-water rinse');

        // Next patient: one click.
        $c->set('templateId', (string) PrescriptionTemplate::query()->where('name', 'After RCT')->value('id'))->call('applyTemplate')->assertHasNoErrors()->assertSee('1 line added');
    });

    it('5.18–5.20 prints with the doctor\'s name, shares a link that expires, and cancels with history', function () {
        $visit = startFirstPatient();
        $c = Volt::test('prescriptions.panel', ['visit' => $visit])
            ->call('pick', Medicine::query()->active()->firstOrFail()->id)->set('line.dose', '1 tab')->call('saveLine')->set('details.wants_print', true)->call('issue')->assertHasNoErrors();
        $rx = $visit->prescriptions()->where('status', 'issued')->sole();

        $this->get(route('prescriptions.print', $rx))->assertOk()->assertSee($this->doctor->staff->full_name)->assertSee(setting('clinic.name'));
        expect(Activity::query()->where('subject_type', $rx->getMorphClass())->where('subject_id', $rx->id)->where('event', 'printed')->exists()
            || $rx->shares()->exists())->toBeTrue();

        $c->call('share', $rx->id)->assertHasNoErrors();
        $url = $c->get('newLink')['url'];
        Auth::logout();
        $this->get($url)->assertOk()->assertSee($rx->prescription_no);
        $this->travel(400)->days();
        expect($this->get($url)->status())->toBeIn([403, 404, 410]);
        $this->travelBack();
        $this->travelTo(Carbon::parse('saturday')->setTime(17, 45));

        $this->actingAs($this->doctorUser);
        Volt::test('prescriptions.panel', ['visit' => $visit])->call('ask', 'cancel', $rx->id)->set('reason', 'Wrong patient')->call('confirm')->assertHasNoErrors();
        expect($rx->fresh()->status->value)->toBe('cancelled');
        Volt::test('prescriptions.history', ['patient' => $visit->patient])->assertSee($rx->prescription_no);
    });
});

describe('5.D lab orders', function () {
    it('5.21–5.22 orders lab work from a crown, and the doctor never sees the cost', function () {
        $visit = startFirstPatient();
        $crown = Procedure::active()->where('name', 'like', '%rown%')->firstOrFail();
        Volt::test('visits.show', ['visit' => $visit])->set('treatment.procedure_id', (string) $crown->id)->set('treatment.tooth_number', '46')->call('addTreatment')->assertHasNoErrors();
        $t = $visit->treatments()->sole();

        Volt::test('lab.order-form')->call('open', null, $visit->id, null, $t->id)
            ->set('form.lab_id', (string) Lab::query()->where('is_active', true)->value('id'))->set('form.shade', 'A2')
            ->set('form.instructions', 'PFM crown')->set('form.due_on', today()->addWeek()->toDateString())
            ->set('form.cost', '3500')->call('save')->assertHasNoErrors();

        $order = LabOrder::query()->where('visit_id', $visit->id)->sole();
        expect($order->tooth_numbers)->toBe('46')->and($order->shade)->toBe('A2')->and($order->cost)->toBeNull();
        $this->get(route('lab.bills'))->assertForbidden();
        $this->get(route('lab.orders'))->assertOk()->assertDontSee('Cost');
    });
});

describe('5.E closing the visit', function () {
    it('5.23–5.24 closes the visit, and a later change needs a reason and is audited', function () {
        $visit = startFirstPatient();
        $p = Procedure::active()->where('is_tooth_specific', true)->firstOrFail();
        Volt::test('visits.show', ['visit' => $visit])->set('form.diagnosis', 'Caries 36')->call('save')
            ->set('treatment.procedure_id', (string) $p->id)->set('treatment.tooth_number', '36')->call('addTreatment')->assertHasNoErrors()
            ->call('closeVisit')->assertHasNoErrors();

        $visit->refresh();
        expect($visit->isOpen())->toBeFalse()
            ->and($visit->appointment->status)->toBe(AppointmentStatus::Completed)
            ->and($visit->billing_status->value)->toBe('ready');

        Volt::test('visits.show', ['visit' => $visit])->call('startAmend')->set('form.diagnosis', 'Caries 36 (distal)')
            ->set('amendReason', '')->call('amend')->assertHasErrors('amendReason')
            ->set('amendReason', 'Typing mistake')->call('amend')->assertHasNoErrors();
        expect(Activity::query()->where('subject_id', $visit->id)->where('subject_type', $visit->getMorphClass())->where('event', 'amended')->exists())->toBeTrue();
    });

    it('5.25 cannot change another doctor\'s visit', function () {
        $visit = Visit::query()->where('doctor_id', '!=', $this->doctor->id)->firstOrFail();

        Volt::test('visits.show', ['visit' => $visit])->assertViewHas('canAmend', false)->assertViewHas('canTreat', false)
            ->call('startAmend')->assertForbidden();
    });
});

describe('5.F what else the doctor sees', function () {
    it('5.26 shows the patient\'s timeline', function () {
        $visit = Visit::query()->where('doctor_id', $this->doctor->id)->with('patient')->firstOrFail();

        Volt::test('patients.show', ['patient' => $visit->patient])->set('tab', 'timeline')->assertOk()
            ->assertSee($visit->visit_date->format('j M Y'));
    });

    it('5.27 sees only their own bills, and no payments or balance', function () {
        $visit = Visit::query()->where('doctor_id', $this->doctor->id)->whereHas('patient.invoices')->with('patient')->firstOrFail();

        Volt::test('patients.show', ['patient' => $visit->patient])->set('tab', 'billing')
            ->assertViewHas('balance', null)
            ->assertViewHas('receipts', fn ($r) => $r->isEmpty())
            ->assertViewHas('bills', fn ($bills) => $bills->every(fn ($b) => $b->doctor_id === $this->doctor->id))
            ->assertViewHas('canTakePayment', false);
    });

    it('5.28 lists their own settlements, and not another doctor\'s', function () {
        $mine = Settlement::query()->where('doctor_id', $this->doctor->id)->firstOrFail();
        $theirs = Settlement::query()->where('doctor_id', '!=', $this->doctor->id)->firstOrFail();

        $this->get(route('settlements.mine'))->assertOk()->assertSee(route('settlements.print', $mine));
        $this->get(route('settlements.print', $mine))->assertOk();
        $this->get(route('settlements.print', $theirs))->assertForbidden();
        $this->get(route('settlements.statements'))->assertForbidden();
    });
});
