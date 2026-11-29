<?php

use App\Actions\Appointments\Waitlist;
use App\Actions\Schedules\SaveDoctorSchedule;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use App\Models\WaitlistEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

// Today Sunday 29 Nov. Dr. Farhana works Mondays 10:00–11:00 and 17:00–18:00;
// Dr. Kamal works Tuesdays 17:00–18:00.
beforeEach(function () {
    Carbon::setTestNow('2026-11-29 09:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    $this->farhana = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create(['default_slot_minutes' => 30]);
    $this->kamal = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create(['default_slot_minutes' => 30]);
    app(SaveDoctorSchedule::class)->handle($this->farhana, '2026-11-01', [
        ['weekday' => CarbonInterface::MONDAY, 'start_time' => '10:00', 'end_time' => '11:00'],
        ['weekday' => CarbonInterface::MONDAY, 'start_time' => '17:00', 'end_time' => '18:00'],
    ]);
    app(SaveDoctorSchedule::class)->handle($this->kamal, '2026-11-01', [['weekday' => CarbonInterface::TUESDAY, 'start_time' => '17:00', 'end_time' => '18:00']]);

    $this->type = AppointmentType::factory()->create(['name' => 'Scaling', 'default_minutes' => 30, 'sort_order' => 1]);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $this->waitlist = app(Waitlist::class);
});

afterEach(fn () => Carbon::setTestNow());

function waitFor(array $input = []): WaitlistEntry
{
    return test()->waitlist->add([
        'patient_id' => test()->patient->id,
        'appointment_type_id' => test()->type->id,
        'preferred_from' => '2026-11-29',
        'preferred_to' => '2026-12-05',
        ...$input,
    ]);
}

describe('finding a slot', function () {
    it('finds the earliest free slot with any doctor', function () {
        $slot = $this->waitlist->firstFreeSlot(waitFor());

        expect($slot['start']->format('D H:i'))->toBe('Mon 10:00')
            ->and($slot['doctor']->is($this->farhana))->toBeTrue();
    });

    it('respects the doctor, the time of day and the dates', function () {
        expect($this->waitlist->firstFreeSlot(waitFor(['doctor_id' => $this->kamal->id]))['start']->format('D H:i'))->toBe('Tue 17:00')
            ->and($this->waitlist->firstFreeSlot(waitFor(['preferred_time' => 'evening']))['start']->format('D H:i'))->toBe('Mon 17:00')
            ->and($this->waitlist->firstFreeSlot(waitFor(['preferred_from' => '2026-12-01']))['start']->format('D H:i'))->toBe('Tue 17:00')
            ->and($this->waitlist->firstFreeSlot(waitFor(['preferred_time' => 'afternoon'])))->toBeNull();
    });

    it('skips booked times and notices when one is cancelled', function () {
        $taken = Appointment::factory()->for($this->farhana)->at('2026-11-30 10:00', 60)->create();
        $entry = waitFor(['doctor_id' => $this->farhana->id, 'preferred_to' => '2026-11-30']);

        expect($this->waitlist->firstFreeSlot($entry)['start']->format('H:i'))->toBe('17:00');

        $taken->forceFill(['status' => AppointmentStatus::Cancelled])->save();
        expect($this->waitlist->firstFreeSlot($entry)['start']->format('H:i'))->toBe('10:00');
    });
});

describe('adding, booking and removing', function () {
    it('takes a caller who is not registered yet', function () {
        $entry = $this->waitlist->add([
            'requested_name' => 'Rahim Uddin', 'requested_phone' => '+880 1811-000000',
            'appointment_type_id' => $this->type->id, 'preferred_from' => '2026-11-30', 'preferred_to' => '2026-12-02',
        ]);

        expect($entry->patient_id)->toBeNull()->and($entry->requested_phone)->toBe('01811000000');
    });

    it('refuses dates in the past or the wrong way round', function () {
        expect(fn () => waitFor(['preferred_from' => '2026-11-20']))->toThrow(ValidationException::class)
            ->and(fn () => waitFor(['preferred_to' => '2026-11-28']))->toThrow(ValidationException::class);
    });

    it('books the slot and closes the entry', function () {
        $entry = waitFor(['notes' => 'Prefers Dr. Farhana']);

        $appointment = $this->waitlist->book($entry, $this->farhana->id, '2026-11-30 10:00');

        expect($appointment->patient_id)->toBe($this->patient->id)
            ->and($appointment->reason)->toBe('Prefers Dr. Farhana')
            ->and($entry->fresh()->status)->toBe(WaitlistEntry::BOOKED)
            ->and($entry->fresh()->appointment_id)->toBe($appointment->id)
            ->and(fn () => $this->waitlist->book($entry->fresh(), $this->farhana->id, '2026-11-30 17:00'))
            ->toThrow(ValidationException::class, 'no longer on the waitlist');
    });

    it('books a caller as a request', function () {
        $entry = $this->waitlist->add([
            'requested_name' => 'Rahim Uddin', 'requested_phone' => '01811000000',
            'appointment_type_id' => $this->type->id, 'preferred_from' => '2026-11-30', 'preferred_to' => '2026-12-02',
        ]);

        expect($this->waitlist->book($entry, $this->farhana->id, '2026-11-30 10:00')->status)->toBe(AppointmentStatus::Requested);
    });

    it('stays on the list when the slot was taken meanwhile', function () {
        Appointment::factory()->for($this->farhana)->at('2026-11-30 10:00')->create();
        $entry = waitFor();

        expect(fn () => $this->waitlist->book($entry, $this->farhana->id, '2026-11-30 10:00'))->toThrow(ValidationException::class);
        expect($entry->fresh()->status)->toBe(WaitlistEntry::WAITING);
    });

    it('removes with a reason', function () {
        $entry = waitFor();

        expect(fn () => $this->waitlist->remove($entry, ''))->toThrow(ValidationException::class);
        $this->waitlist->remove($entry, 'Booked at another clinic');

        expect($entry->fresh())->status->toBe(WaitlistEntry::REMOVED)->removed_reason->toBe('Booked at another clinic');
    });
});

describe('the waitlist page', function () {
    it('lists waiting people with their first free slot and books it in one click', function () {
        $entry = waitFor();

        Volt::test('appointments.waitlist')
            ->assertSee('Nusrat Jahan')
            ->assertSee('Mon 30 Nov, 10:00')
            ->assertSee('Dr. Farhana Islam')
            ->call('bookSlot', $entry->id, $this->farhana->id, '2026-11-30 10:00')
            ->assertSee('Nusrat Jahan booked for Mon 30 Nov, 10:00.')
            ->assertDontSee('Prefers');

        expect($entry->fresh()->status)->toBe(WaitlistEntry::BOOKED);
    });

    it('adds someone from the form', function () {
        Volt::test('appointments.waitlist')
            ->call('openAdd')
            ->set('patientSearch', 'nusrat')
            ->assertSee($this->patient->patient_code)
            ->set('form.patient_id', $this->patient->id)
            ->set('form.preferred_time', 'evening')
            ->call('add')
            ->assertHasNoErrors()
            ->assertSee('Nusrat Jahan added to the waitlist.');

        expect(WaitlistEntry::sole()->preferred_time->value)->toBe('evening');
    });

    it('asks for a patient', function () {
        Volt::test('appointments.waitlist')->call('openAdd')->call('add')->assertHasErrors('form.patient_id');
    });

    it('shows booked and removed entries separately', function () {
        $this->waitlist->remove(waitFor(), 'No longer needed');

        Volt::test('appointments.waitlist')->assertSee('Nobody on the waitlist.')
            ->set('show', 'closed')->assertSee('Removed')->assertSee('No longer needed');
    });

    it('marks entries whose dates have passed', function () {
        $entry = waitFor(['preferred_to' => '2026-11-30']);
        Carbon::setTestNow('2026-12-02 09:00');

        Volt::test('appointments.waitlist')->assertSee('Dates have passed')->assertDontSee('wire:click="bookSlot('.$entry->id, false);
    });

    it('is for the front desk', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

        $this->get(route('appointments.waitlist'))->assertForbidden();
    });
});

it('shows the note under what the person wants', function () {
    waitFor(['notes' => 'Only after office hours']);

    Volt::test('appointments.waitlist')->assertSee('Any doctor · Only after office hours');
});
