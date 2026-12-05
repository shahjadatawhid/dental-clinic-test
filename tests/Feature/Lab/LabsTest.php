<?php

use App\Actions\Lab\SaveLab;
use App\Actions\Patients\MergePatients;
use App\Enums\LabOrderStatus;
use App\Enums\LabWorkType;
use App\Enums\PayeeType;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Payee;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 10:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::LabCoordinator)->create());
    $this->save = app(SaveLab::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('labs', function () {
    it('adds a lab and a matching lab payee', function () {
        $lab = $this->save->handle(null, ['name' => 'Smile Dental Lab', 'contact_person' => 'Mr. Karim', 'phone' => '+880 1711-222333', 'address' => 'Mirpur 10']);

        expect($lab->phone)->toBe('01711222333')
            ->and($lab->payee->type)->toBe(PayeeType::Lab)
            ->and($lab->payee->name)->toBe('Smile Dental Lab')
            ->and($lab->payee->phone)->toBe('01711222333');
    });

    it('reuses a lab payee that already exists, and keeps it in step', function () {
        $payee = Payee::create(['name' => 'Smile Dental Lab', 'type' => 'lab']);

        $lab = $this->save->handle(null, ['name' => 'Smile Dental Lab']);
        expect($lab->payee_id)->toBe($payee->id);

        $this->save->handle($lab, ['name' => 'Smile Dental Lab (Mirpur)', 'is_active' => false]);
        expect($payee->fresh())->name->toBe('Smile Dental Lab (Mirpur)')->is_active->toBeFalse();
    });

    it('keeps names unique', function () {
        $this->save->handle(null, ['name' => 'Smile Dental Lab']);

        expect(fn () => $this->save->handle(null, ['name' => 'Smile Dental Lab']))->toThrow(ValidationException::class, 'already on the list')
            ->and(fn () => $this->save->handle(null, ['name' => '']))->toThrow(ValidationException::class);
    });

    it('is changed by those with lab.update only', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        expect(fn () => $this->save->handle(null, ['name' => 'X']))->toThrow(AuthorizationException::class);
    });
});

describe('lab orders (the record)', function () {
    beforeEach(function () {
        $this->lab = $this->save->handle(null, ['name' => 'Smile Dental Lab']);
        $this->patient = Patient::factory()->create();
        $this->order = new LabOrder(['patient_id' => $this->patient->id, 'doctor_id' => Doctor::factory()->create()->id, 'lab_id' => $this->lab->id,
            'work_type' => 'crown', 'tooth_numbers' => '36', 'shade' => 'A2', 'due_on' => '2026-12-05', 'cost' => '3500']);
        $this->order->order_no = 'LAB-2026-00001';
        $this->order->save();
    });

    it('starts not sent, unpaid, and knows when it is overdue', function () {
        $o = $this->order->fresh();

        expect($o->status)->toBe(LabOrderStatus::Created)
            ->and($o->work_type)->toBe(LabWorkType::Crown)
            ->and($o->payment_status)->toBe('unpaid')
            ->and($o->isOverdue())->toBeFalse(); // not sent yet

        $o->forceFill(['status' => LabOrderStatus::Sent, 'sent_on' => '2026-11-28'])->save();
        expect($o->isOverdue())->toBeTrue()->and(LabOrder::overdue()->count())->toBe(1);
    });

    it('moves with the patient when records are merged', function () {
        $keep = Patient::factory()->create();
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        app(MergePatients::class)->handle($this->patient, $keep, 'Same person registered twice');

        expect($this->order->fresh()->patient_id)->toBe($keep->id);
    });
});

describe('the labs page', function () {
    it('adds and edits labs', function () {
        Volt::test('lab.labs')
            ->assertSee('No labs yet.')
            ->call('create')
            ->set('form.name', 'Smile Dental Lab')
            ->set('form.phone', '01711222333')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Smile Dental Lab saved.')
            ->call('edit', Lab::sole()->id)
            ->set('form.is_active', false)
            ->call('save')
            ->assertSee('Not in use');
    });

    it('is read-only for those who only view lab work', function () {
        $this->save->handle(null, ['name' => 'Smile Dental Lab']);
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('lab.labs'))->assertOk()->assertSee('Smile Dental Lab')->assertDontSee('Add lab');

        $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
        $this->get(route('lab.labs'))->assertForbidden();
    });
});
