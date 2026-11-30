<?php

use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\StartTreatment;
use App\Actions\Prescriptions\Prescriptions;
use App\Actions\Settings\UpdateSettings;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Medicine;
use App\Models\Patient;
use App\Models\PrescriptionShare;
use App\Models\Staff;
use App\Models\User;
use App\Settings\Settings;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

// Nusrat has three prescriptions from Dr. Farhana: RX-1 (replaced by RX-2), RX-2 (current)
// and RX-3 (cancelled). Another patient has one too.
beforeEach(function () {
    Carbon::setTestNow('2026-11-30 17:05');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->actingAs($this->doctorUser);

    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $a = Appointment::factory()->for($this->doctor)->for($this->patient)->at('2026-11-30 17:00')->create();
    $this->visit = app(StartTreatment::class)->handle(app(CheckInAppointment::class)->handle($a))->fresh()->visit;

    $amox = Medicine::create(['generic_name' => 'Amoxicillin', 'strength' => '500 mg', 'form' => 'capsule']);
    $para = Medicine::create(['generic_name' => 'Paracetamol', 'strength' => '500 mg', 'form' => 'tablet']);
    $rx = app(Prescriptions::class);

    $d = $rx->draftFor($this->visit);
    $rx->addItem($d, ['medicine_id' => $amox->id, 'frequency' => '1+1+1']);
    $first = $rx->issue($d);
    Carbon::setTestNow('2026-11-30 17:10');
    $copy = $rx->replace($first, 'Dose corrected');
    $rx->updateItem($copy->items[0], ['medicine_id' => $amox->id, 'frequency' => '1+0+1']);
    $rx->updateDetails($copy, ['wants_print' => true, 'follow_up_on' => '2026-12-07']);
    $this->current = $rx->issue($copy);
    Carbon::setTestNow('2026-11-30 17:15');
    $d = $rx->draftFor($this->visit);
    $rx->addItem($d, ['medicine_id' => $para->id]);
    $rx->cancel($rx->issue($d), 'Not needed');
    $rx->addItem($rx->draftFor($this->visit), ['medicine_id' => $para->id]); // a draft: not in the history
});

afterEach(fn () => Carbon::setTestNow());

it('lists every issued prescription newest first, with clear statuses and links', function () {
    Volt::test('prescriptions.history', ['patient' => $this->patient])
        ->assertSeeInOrder([
            'RX-2026-000003', 'Cancelled', 'Cancelled: Not needed',
            'RX-2026-000002', 'Issued', 'Replaces RX-2026-000001 — Dose corrected', 'Cap. Amoxicillin 500 mg', '1+0+1', 'Follow-up: Mon 7 Dec 2026',
            'RX-2026-000001', 'Replaced', 'Replaced by RX-2026-000002', '1+1+1',
        ])
        ->assertViewHas('prescriptions', fn ($list) => $list->count() === 3);
});

it('filters to the current prescription', function () {
    Volt::test('prescriptions.history', ['patient' => $this->patient])
        ->set('show', 'current')
        ->assertViewHas('prescriptions', fn ($list) => $list->pluck('prescription_no')->all() === ['RX-2026-000002'])
        ->assertSee('Replaces RX-2026-000001') // the link back is still shown
        ->assertDontSee('RX-2026-000003');
});

it('lets the front desk print and share the current one, without visit links', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Shirin']));

    $component = Volt::test('prescriptions.history', ['patient' => $this->patient])
        ->assertSee(route('prescriptions.print', $this->current), false)
        ->assertDontSee(route('visits.show', $this->visit), false)
        ->call('share', $this->current->id)
        ->assertSee('Link by Shirin');

    $this->get($component->get('newLink')['url'])->assertOk()->assertSee('Cap. Amoxicillin 500 mg');
    expect(PrescriptionShare::where('channel', 'link')->sole()->shared_by)->toBe(auth()->id());
});

it('offers no print or share on prescriptions that are no longer current', function () {
    Volt::test('prescriptions.history', ['patient' => $this->patient])
        ->assertDontSee(route('prescriptions.print', $this->patient->prescriptions()->where('prescription_no', 'RX-2026-000001')->sole()), false)
        ->call('share', $this->patient->prescriptions()->where('prescription_no', 'RX-2026-000003')->sole()->id)
        ->assertHasErrors('rx');
});

it('hides print when printing is off', function () {
    app(UpdateSettings::class)->handle(['prescriptions__printing_enabled' => false]);
    app(Settings::class)->flush();

    Volt::test('prescriptions.history', ['patient' => $this->patient])->assertDontSee(route('prescriptions.print', $this->current), false);
});

it('cannot reach another patient\'s prescriptions', function () {
    $other = Patient::factory()->create();

    Volt::test('prescriptions.history', ['patient' => $other])
        ->assertSee('No prescriptions yet.')
        ->call('share', $this->current->id)->assertNotFound();
});

it('is a tab on the profile for those who see prescriptions', function () {
    Volt::test('patients.show', ['patient' => $this->patient])->set('tab', 'prescriptions')->assertSeeLivewire('prescriptions.history');

    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    expect(array_keys(Volt::test('patients.show', ['patient' => $this->patient])->instance()->tabs()))->not->toContain('prescriptions');
});
