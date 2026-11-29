<?php

use App\Actions\Schedules\AddClinicHolidays;
use App\Actions\Schedules\AddTimeOff;
use App\Actions\Schedules\SaveDoctorSchedule;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Chair;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Room;
use App\Models\Staff;
use App\Models\User;
use App\Services\AffectedAppointments;
use App\Services\AvailabilityService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

const DAY = '2026-11-30'; // a Monday

beforeEach(function () {
    Carbon::setTestNow('2026-11-29 08:00'); // the day before
    $this->slots = app(AvailabilityService::class);
    $this->doctor = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create(['default_slot_minutes' => 15]);
    $this->room = Room::factory()->create();
});

afterEach(fn () => Carbon::setTestNow());

/** Monday 17:00–19:00 (optionally in one chair). */
function workMonday(Doctor $doctor, ?int $chairId = null, string $from = '17:00', string $to = '19:00'): void
{
    app(SaveDoctorSchedule::class)->handle($doctor, '2026-11-01', [
        ['weekday' => CarbonInterface::MONDAY, 'start_time' => $from, 'end_time' => $to, 'chair_id' => $chairId],
    ]);
}

/** @return list<string> "HH:MM" start times */
function starts(array $slots): array
{
    return array_map(fn ($s) => $s['start']->format('H:i'), $slots);
}

function book(Doctor $doctor, string $at, int $minutes = 30, ?int $chairId = null): Appointment
{
    return Appointment::factory()->for($doctor)->at(DAY.' '.$at, $minutes)->create(['chair_id' => $chairId]);
}

describe('free slots', function () {
    it('offers start times on the doctor\'s grid that fit the appointment length', function () {
        workMonday($this->doctor);

        expect(starts($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30)))
            ->toBe(['17:00', '17:15', '17:30', '17:45', '18:00', '18:15', '18:30'])
            ->and(starts($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 60, step: 30)))
            ->toBe(['17:00', '17:30', '18:00']);
    });

    it('leaves out times the doctor is already booked', function () {
        workMonday($this->doctor);
        book($this->doctor, '17:30', 30);

        expect(starts($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30)))
            ->toBe(['17:00', '18:00', '18:15', '18:30']);
    });

    it('offers the time again when a booking is cancelled or missed', function (AppointmentStatus $status) {
        workMonday($this->doctor);
        book($this->doctor, '17:00', 120)->forceFill(['status' => $status])->save();

        expect($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30))->toHaveCount(7);
    })->with([AppointmentStatus::Cancelled, AppointmentStatus::NoShow]);

    it('has nothing on days off, leave or clinic holidays', function () {
        workMonday($this->doctor);

        expect($this->slots->freeSlots($this->doctor, Carbon::parse('2026-12-01'), 30))->toBe([]); // Tuesday: no routine

        app(AddTimeOff::class)->handle($this->doctor, ['type' => 'leave', 'from_date' => DAY]);
        expect($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30))->toBe([]);

        workMonday($other = Doctor::factory()->create(['default_slot_minutes' => 15]));
        app(AddClinicHolidays::class)->handle(['name' => 'Closed', 'from_date' => DAY]);
        expect($this->slots->freeSlots($other, Carbon::parse(DAY), 30))->toBe([]);
    });

    it('works around blocked time', function () {
        workMonday($this->doctor);
        app(AddTimeOff::class)->handle($this->doctor, ['type' => 'blocked', 'from_date' => DAY, 'start_time' => '17:30', 'end_time' => '18:15']);

        expect(starts($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30)))
            ->toBe(['17:00', '18:15', '18:30']);
    });

    it('does not offer times that have already passed today', function () {
        workMonday($this->doctor);
        Carbon::setTestNow(DAY.' 17:40');

        expect(starts($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30)))
            ->toBe(['17:45', '18:00', '18:15', '18:30']);
    });
});

describe('chairs', function () {
    it('uses the chair from the doctor\'s routine, unless someone else is in it', function () {
        $chair = Chair::factory()->for($this->room)->create();
        workMonday($this->doctor, $chair->id);
        book(Doctor::factory()->create(), '17:00', 60, $chair->id); // another doctor in that chair

        $slots = $this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30);

        expect(starts($slots))->toBe(['18:00', '18:15', '18:30'])
            ->and(collect($slots)->pluck('chair_id')->unique()->all())->toBe([$chair->id]);
    });

    it('picks any free chair when the routine names none', function () {
        $first = Chair::factory()->for($this->room)->create(['sort_order' => 1]);
        $second = Chair::factory()->for($this->room)->create(['sort_order' => 2]);
        Chair::factory()->for($this->room)->inactive()->create(['sort_order' => 0]);
        workMonday($this->doctor);
        book(Doctor::factory()->create(), '17:00', 30, $first->id);
        book(Doctor::factory()->create(), '17:00', 60, $second->id);

        $byStart = collect($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30))
            ->mapWithKeys(fn ($s) => [$s['start']->format('H:i') => $s['chair_id']]);

        expect($byStart->has('17:00'))->toBeFalse()          // both chairs taken
            ->and($byStart['17:30'])->toBe($first->id)       // first chair free again
            ->and($byStart['18:00'])->toBe($first->id);
    });

    it('books without a chair when the clinic has none set up', function () {
        workMonday($this->doctor);

        expect(collect($this->slots->freeSlots($this->doctor, Carbon::parse(DAY), 30))->pluck('chair_id')->unique()->all())->toBe([null]);
    });
});

describe('other doctors and working hours', function () {
    it('suggests other bookable doctors who still have time that day', function () {
        workMonday($this->doctor);
        workMonday($free = Doctor::factory()->create(['default_slot_minutes' => 15]));
        workMonday($full = Doctor::factory()->create(['default_slot_minutes' => 15]));
        book($full, '17:00', 120);
        workMonday($notBookable = Doctor::factory()->create(['is_bookable' => false]));

        $others = $this->slots->otherDoctors(Carbon::parse(DAY), 30, exceptDoctorId: $this->doctor->id);

        expect($others->pluck('doctor.id')->all())->toBe([$free->id])
            ->and($others->first()['slots'])->toHaveCount(7);
    });

    it('knows whether a time is inside the doctor\'s working hours', function () {
        workMonday($this->doctor);
        $at = fn (string $from, string $to) => $this->slots->withinWorkingHours($this->doctor, Carbon::parse(DAY.' '.$from), Carbon::parse(DAY.' '.$to));

        expect($at('17:00', '17:30'))->toBeTrue()
            ->and($at('18:30', '19:00'))->toBeTrue()
            ->and($at('18:45', '19:15'))->toBeFalse()
            ->and($at('16:45', '17:15'))->toBeFalse();
    });
});

describe('appointments affected by new leave or holidays', function () {
    beforeEach(function () {
        workMonday($this->doctor);
        $this->nusrat = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
        $this->open = Appointment::factory()->for($this->doctor)->for($this->nusrat)->at(DAY.' 17:30')->create();
        book($this->doctor, '18:00')->forceFill(['status' => AppointmentStatus::Cancelled])->save();
        book(Doctor::factory()->create(), '17:30');
    });

    it('lists the doctor\'s open appointments in the period', function () {
        $affected = app(AffectedAppointments::class)->forDoctor($this->doctor->id, Carbon::parse(DAY), Carbon::parse(DAY)->addDay());

        expect($affected->pluck('id')->all())->toBe([$this->open->id])
            ->and(AffectedAppointments::describe($affected->first()))->toBe('Mon 30 Nov 17:30 · Nusrat Jahan · Dr. Farhana Islam');
    });

    it('lists every doctor\'s open appointments on a clinic holiday', function () {
        expect(app(AffectedAppointments::class)->forClinic(Carbon::parse(DAY), Carbon::parse(DAY)->addDay()))->toHaveCount(2);
    });

    it('warns on the hours page after adding leave', function () {
        $this->artisan('app:sync-permissions');
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('schedules.edit', ['doctor' => $this->doctor])
            ->set('off.type', 'leave')->set('off.from_date', DAY)
            ->call('addTimeOff')
            ->assertHasNoErrors()
            ->assertSee('1 appointment falls in this time')
            ->assertSee('Mon 30 Nov 17:30 · Nusrat Jahan');
    });

    it('stays quiet when nothing is affected', function () {
        $this->artisan('app:sync-permissions');
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('schedules.edit', ['doctor' => $this->doctor])
            ->set('off.type', 'leave')->set('off.from_date', '2026-12-07')
            ->call('addTimeOff')
            ->assertDontSee('falls in this time');
    });

    it('warns on the holidays page after adding a holiday', function () {
        $this->artisan('app:sync-permissions');
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        Volt::test('schedules.holidays')
            ->set('name', 'Closed')->set('fromDate', DAY)
            ->call('add')
            ->assertSee('2 appointments fall on these days')
            ->assertSee('Nusrat Jahan');
    });
});
