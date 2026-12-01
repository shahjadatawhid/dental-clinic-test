<?php

use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-12-08 10:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::LabCoordinator)->create());
    $this->lab = app(SaveLab::class)->handle(null, ['name' => 'Smile Dental Lab']);
    $this->doctor = Doctor::factory()->create();
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $orders = app(LabOrders::class);
    $this->crown = $orders->receive($orders->send($orders->create($this->patient, ['lab_id' => $this->lab->id, 'work_type' => 'crown', 'tooth_numbers' => '36', 'shade' => 'A2', 'doctor_id' => $this->doctor->id]), '2026-12-01'));
    $this->remake = $orders->remake($this->crown, 'Shade too light');
    $orders->create(Patient::factory()->create(), ['lab_id' => $this->lab->id, 'work_type' => 'retainer', 'doctor_id' => $this->doctor->id]); // someone else's

    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
});

afterEach(fn () => Carbon::setTestNow());

it('lists only this patient\'s lab work, newest first, with remakes linked', function () {
    Volt::test('lab.patient-orders', ['patient' => $this->patient])
        ->assertSeeInOrder([$this->remake->order_no, $this->crown->order_no])
        ->assertSee('remake of '.$this->crown->order_no.' (Shade too light)')
        ->assertSee('Crown · 36 · A2')
        ->assertSee('Smile Dental Lab')
        ->assertDontSee('Retainer')
        ->assertDontSee('Lab charge');
});

it('sends new work to the lab with the patient already chosen', function () {
    Volt::test('lab.order-form')->call('open', patientId: $this->patient->id)->assertSee('Nusrat Jahan')
        ->set('form.lab_id', (string) $this->lab->id)->set('form.doctor_id', (string) $this->doctor->id)
        ->call('save')->assertHasNoErrors();

    expect($this->patient->labOrders()->count())->toBe(3);
    Volt::test('lab.patient-orders', ['patient' => $this->patient])->assertSee('Send to lab');
});

it('shows charges to those who may see them', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    app(LabOrders::class)->setCost($this->crown, '3500');

    Volt::test('lab.patient-orders', ['patient' => $this->patient])->assertSee('Lab charge')->assertSee('৳3,500 · unpaid');
});

it('is a tab on the profile for those who see lab work', function () {
    Volt::test('patients.show', ['patient' => $this->patient])->set('tab', 'lab')->assertSeeLivewire('lab.patient-orders');

    $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());
    expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->instance()->tabs()))->toContain('lab');

    // Someone who may see patients but not lab work gets no Lab tab.
    $this->actingAs(User::factory()->create()->givePermissionTo('patients.view'));
    expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->instance()->tabs()))->not->toContain('lab');
});
