<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Actions\Visits\RecordTreatment;
use App\Enums\LabOrderStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\Treatment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 17:05');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->coordinator = User::factory()->withRole(RoleName::LabCoordinator)->create();
    $this->actingAs($this->coordinator);
    $this->lab = app(SaveLab::class)->handle(null, ['name' => 'Smile Dental Lab']);

    $this->actingAs($this->doctorUser);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-12-07 17:00')->create();
    $this->visit = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;
    $this->crownTreatment = app(RecordTreatment::class)->add($this->visit, ['procedure_id' => Procedure::factory()->toothSpecific()->create(['name' => 'Ceramic crown'])->id, 'tooth_number' => '36']);
    $this->orders = app(LabOrders::class);
});

afterEach(fn () => Carbon::setTestNow());

function crownOrder(array $extra = []): LabOrder
{
    return test()->orders->create(test()->patient, ['lab_id' => test()->lab->id, 'work_type' => 'crown', 'tooth_numbers' => '36', 'shade' => 'A2', 'treatment_id' => test()->crownTreatment->id, ...$extra], test()->visit);
}

describe('writing an order', function () {
    it('numbers it and takes the doctor and visit from the visit', function () {
        $o = crownOrder(['instructions' => 'Zirconia, light occlusion']);

        expect($o->order_no)->toBe('LAB-2026-00001')
            ->and($o->status)->toBe(LabOrderStatus::Created)
            ->and($o->doctor_id)->toBe($this->doctor->id)
            ->and($o->visit_id)->toBe($this->visit->id)
            ->and($o->treatment_id)->toBe($this->crownTreatment->id)
            ->and($o->tooth_numbers)->toBe('36')
            ->and($o->cost)->toBeNull();
    });

    it('tidies the teeth list and checks it', function () {
        expect(crownOrder(['tooth_numbers' => '11 21,21; 22'])->tooth_numbers)->toBe('11, 21, 22')
            ->and(fn () => crownOrder(['tooth_numbers' => '11, 19']))->toThrow(ValidationException::class, '19 is not an FDI tooth')
            ->and(fn () => crownOrder(['lab_id' => null]))->toThrow(ValidationException::class, 'Choose the lab');
    });

    it('takes a treatment only from the same visit', function () {
        $other = Treatment::factory()->create();

        expect(fn () => crownOrder(['treatment_id' => $other->id]))->toThrow(ValidationException::class, 'this visit');
    });

    it('from the orders page, needs the doctor when there is no visit', function () {
        $this->actingAs($this->coordinator);

        expect(fn () => $this->orders->create($this->patient, ['lab_id' => $this->lab->id, 'work_type' => 'complete_denture']))->toThrow(ValidationException::class, 'doctor who ordered')
            ->and($this->orders->create($this->patient, ['lab_id' => $this->lab->id, 'work_type' => 'complete_denture', 'doctor_id' => $this->doctor->id])->visit_id)->toBeNull();
    });

    it('ignores a cost from someone who may not see costs, and takes it from someone who may', function () {
        expect(crownOrder(['cost' => '3500'])->cost)->toBeNull();

        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
        $o = $this->orders->setCost(LabOrder::sole(), '3,500');
        expect($o->cost)->toBe('3500.00');
    });
});

describe('🧪 sent → received → fitted', function () {
    it('moves along with dates, audited, and only in order', function () {
        $o = crownOrder();
        $this->actingAs($this->coordinator);

        expect(fn () => $this->orders->receive($o))->toThrow(ValidationException::class, 'at the lab');

        $o = $this->orders->send($o, '2026-12-07', '2026-12-14');
        expect($o)->status->toBe(LabOrderStatus::Sent)->and($o->due_on->toDateString())->toBe('2026-12-14');

        Carbon::setTestNow('2026-12-13 11:00');
        $o = $this->orders->receive($o);
        expect($o->received_on->toDateString())->toBe('2026-12-13');

        $this->actingAs($this->doctorUser);
        $o = $this->orders->fit($o);
        expect($o->status)->toBe(LabOrderStatus::Fitted)
            ->and(Activity::whereIn('event', ['lab_sent', 'lab_received', 'lab_fitted'])->count())->toBe(3);
    });

    it('becomes overdue when not back by the due date', function () {
        $o = $this->orders->send(crownOrder(), '2026-12-07', '2026-12-10');

        Carbon::setTestNow('2026-12-11 09:00');
        expect($o->fresh()->isOverdue())->toBeTrue()->and(LabOrder::overdue()->count())->toBe(1);

        $this->orders->receive($o);
        expect(LabOrder::overdue()->count())->toBe(0);
    });

    it('checks the dates', function () {
        $o = crownOrder();

        expect(fn () => $this->orders->send($o, '2026-12-08'))->toThrow(ValidationException::class, 'future')
            ->and(fn () => $this->orders->send($o, '2026-12-07', '2026-12-05'))->toThrow(ValidationException::class, 'before it is sent');
    });
});

describe('cancel and remake', function () {
    it('cancels with a reason, keeping the order', function () {
        $o = crownOrder();

        expect(fn () => $this->orders->cancel($o, ''))->toThrow(ValidationException::class);
        $this->orders->cancel($o, 'Patient chose a metal crown elsewhere');

        expect($o->fresh())->status->toBe(LabOrderStatus::Cancelled)->cancel_reason->toBe('Patient chose a metal crown elsewhere');
    });

    it('sends work back for a remake as a new order pointing back', function () {
        $o = $this->orders->receive($this->orders->send(crownOrder(), '2026-12-07'));

        $remake = $this->orders->remake($o, 'Shade too light');

        expect($remake->order_no)->toBe('LAB-2026-00002')
            ->and($remake->status)->toBe(LabOrderStatus::Created)
            ->and($remake->remake_of_id)->toBe($o->id)
            ->and($remake->shade)->toBe('A2')
            ->and($o->fresh()->remake->id)->toBe($remake->id)
            ->and(fn () => $this->orders->remake($o, 'Again'))->toThrow(ValidationException::class, 'already exists');
    });

    it('does not remake work that has not come back', function () {
        expect(fn () => $this->orders->remake(crownOrder(), 'Too early'))->toThrow(ValidationException::class);
    });
});

it('is moved along only by those with lab.update', function () {
    $o = crownOrder();
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    expect(fn () => $this->orders->send($o))->toThrow(AuthorizationException::class);
});

describe('screens', function () {
    it('creates an order from the visit with the treatment\'s tooth filled in', function () {
        Volt::test('lab.order-form')
            ->call('open', visitId: $this->visit->id, treatmentId: $this->crownTreatment->id)
            ->assertSet('form.tooth_numbers', '36')
            ->assertSee('Nusrat Jahan')
            ->set('form.lab_id', (string) $this->lab->id)
            ->set('form.shade', 'A3')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('lab-order-saved');

        expect(LabOrder::sole())->shade->toBe('A3')->visit_id->toBe($this->visit->id);
        Volt::test('visits.show', ['visit' => $this->visit])->assertSee('Send to lab');
    });

    it('finds the patient by name on the orders page and moves an order along', function () {
        $this->actingAs($this->coordinator);

        Volt::test('lab.order-form')
            ->call('open')
            ->set('patientSearch', 'nusrat')
            ->assertSee($this->patient->patient_code)
            ->call('pickPatient', $this->patient->id)
            ->set('form.lab_id', (string) $this->lab->id)
            ->set('form.doctor_id', (string) $this->doctor->id)
            ->call('save')
            ->assertHasNoErrors();

        $o = LabOrder::sole();
        Volt::test('lab.orders')
            ->assertSee($o->order_no)
            ->call('ask', 'send', $o->id)->set('dueOn', '2026-12-14')->call('confirm')
            ->assertSee($o->order_no.' updated.')
            ->assertSee('At the lab');
    });

    it('lists overdue orders and shows costs only to those who may see them', function () {
        $o = $this->orders->send(crownOrder(), '2026-12-07', '2026-12-08');
        Carbon::setTestNow('2026-12-10 09:00');
        $this->actingAs($this->coordinator);

        Volt::test('lab.orders')
            ->assertSee('1 order overdue')
            ->set('status', 'overdue')->assertSee($o->order_no)->assertSee('Overdue since 8 Dec')
            ->assertDontSee('Lab charge');

        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
        Volt::test('lab.orders')->assertSee('Lab charge not entered');
    });
});
