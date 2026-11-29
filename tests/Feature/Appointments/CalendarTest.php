<?php

use App\Actions\Schedules\SaveDoctorSchedule;
use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Chair;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Staff;
use App\Models\User;
use App\Services\AppointmentCalendar;
use Carbon\CarbonInterface;
use Database\Seeders\AppointmentSeeder;
use Database\Seeders\PatientSeeder;
use Database\Seeders\StaffSeeder;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

const CAL_DAY = '2026-11-30'; // Monday

beforeEach(function () {
    Carbon::setTestNow(CAL_DAY.' 09:00');
    $this->artisan('app:sync-permissions');

    $this->doctorUser = User::factory()->withRole(RoleName::Doctor)->create();
    $this->farhana = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam', 'user_id' => $this->doctorUser->id]))->create();
    $this->kamal = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create();
    $this->idle = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Idle']))->create(); // no hours on Monday

    app(SaveDoctorSchedule::class)->handle($this->farhana, '2026-11-01', [['weekday' => CarbonInterface::MONDAY, 'start_time' => '17:00', 'end_time' => '21:00']]);
    app(SaveDoctorSchedule::class)->handle($this->kamal, '2026-11-01', [['weekday' => CarbonInterface::MONDAY, 'start_time' => '10:00', 'end_time' => '13:00']]);

    $this->chair = Chair::factory()->create();
    $this->nusrat = Appointment::factory()->for($this->farhana)->for(Patient::factory()->state(['full_name' => 'Nusrat Jahan']))
        ->at(CAL_DAY.' 17:30')->create(['chair_id' => $this->chair->id]);
    $this->rakib = Appointment::factory()->for($this->kamal)->for(Patient::factory()->state(['full_name' => 'Rakib Hasan']))
        ->at(CAL_DAY.' 10:00', 45)->create();
    $this->gone = Appointment::factory()->for($this->kamal)->for(Patient::factory()->state(['full_name' => 'Cancelled Person']))
        ->at(CAL_DAY.' 11:00')->status(AppointmentStatus::Cancelled)->create();

    $this->calendar = app(AppointmentCalendar::class);
});

afterEach(fn () => Carbon::setTestNow());

describe('building the grid', function () {
    it('has a column per doctor working or booked that day, with their hours', function () {
        $grid = $this->calendar->day(Carbon::parse(CAL_DAY));

        expect(collect($grid['columns'])->pluck('label')->all())->toBe(['Dr. Farhana Islam', 'Dr. Kamal Hossain'])
            ->and($grid['columns'][0]['periods'])->toBe([[17 * 60, 21 * 60]])
            ->and($grid['columns'][0]['appointments']->pluck('id')->all())->toBe([$this->nusrat->id])
            ->and($grid['columns'][1]['appointments']->pluck('id')->all())->toBe([$this->rakib->id])
            ->and([$grid['from'], $grid['to']])->toBe([9 * 60, 21 * 60]);
    });

    it('shows cancelled appointments only when asked', function () {
        expect($this->calendar->day(Carbon::parse(CAL_DAY), withCancelled: true)['columns'][1]['appointments'])->toHaveCount(2);
    });

    it('widens the hours to fit early or late bookings', function () {
        Appointment::factory()->for($this->farhana)->at(CAL_DAY.' 21:30')->create();
        Appointment::factory()->for($this->kamal)->at(CAL_DAY.' 07:45')->create();

        $grid = $this->calendar->day(Carbon::parse(CAL_DAY));

        expect([$grid['from'], $grid['to']])->toBe([7 * 60, 22 * 60]);
    });

    it('can group by chair, with a column for bookings without one', function () {
        $grid = $this->calendar->day(Carbon::parse(CAL_DAY), by: 'chair');

        expect(collect($grid['columns'])->pluck('key')->all())->toBe(['chair-'.$this->chair->id, 'chair-none'])
            ->and($grid['columns'][0]['appointments']->pluck('id')->all())->toBe([$this->nusrat->id])
            ->and($grid['columns'][1]['appointments']->pluck('id')->all())->toBe([$this->rakib->id]);
    });

    it('shows a doctor\'s week Saturday to Friday', function () {
        Appointment::factory()->for($this->farhana)->at('2026-12-04 18:00')->create(); // Friday
        Appointment::factory()->for($this->farhana)->at('2026-12-05 18:00')->create(); // next Saturday

        $grid = $this->calendar->week(Carbon::parse(CAL_DAY), $this->farhana);

        expect(collect($grid['columns'])->pluck('date')->all())->toBe(['2026-11-28', '2026-11-29', '2026-11-30', '2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'])
            ->and($grid['columns'][2]['periods'])->toBe([[17 * 60, 21 * 60]])
            ->and(collect($grid['columns'])->sum(fn ($c) => $c['appointments']->count()))->toBe(2);
    });
});

describe('the calendar page', function () {
    it('shows reception everyone\'s appointments', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('appointments.calendar', ['date' => CAL_DAY]))
            ->assertOk()
            ->assertSee('Dr. Farhana Islam')
            ->assertSee('17:30 Nusrat Jahan')
            ->assertSee('10:00 Rakib Hasan')
            ->assertDontSee('Cancelled Person'); // Dr. Idle (no hours today) has no column: see the grid tests
    });

    it('shows a doctor only their own appointments', function () {
        $this->actingAs($this->doctorUser);

        $this->get(route('appointments.calendar', ['date' => CAL_DAY]))
            ->assertOk()
            ->assertSee('Nusrat Jahan')
            ->assertDontSee('Rakib Hasan'); // (other doctors' names can appear in the move dialog's doctor list)

        Volt::test('appointments.calendar')->call('select', $this->rakib->id)->assertNotFound();
        Volt::test('appointments.book')->call('open', appointmentId: $this->rakib->id)->assertNotFound();
        Volt::test('appointments.book')->call('open', appointmentId: $this->nusrat->id)->assertSee('Move appointment');
    });

    it('tells a doctor whose login is not linked why the calendar is empty', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

        $this->get(route('appointments.calendar'))->assertOk()->assertSee('not linked to a doctor profile');
    });

    it('moves between days and switches to a week', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        Volt::test('appointments.calendar')
            ->assertSet('date', CAL_DAY)
            ->call('move', 1)->assertSet('date', '2026-12-01')
            ->set('view', 'week')->call('move', -1)->assertSet('date', '2026-11-24')
            ->call('today')->assertSet('date', CAL_DAY)
            ->set('doctor', $this->farhana->id)
            ->assertSee('Mon 30 Nov')
            ->assertSee('Nusrat Jahan')
            ->assertDontSee('Rakib Hasan');
    });

    it('opens an appointment and lets reception cancel it with a reason', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        Volt::test('appointments.calendar')
            ->call('select', $this->nusrat->id)
            ->assertSee('Nusrat Jahan')
            ->assertSee(__('Cancel appointment'))
            ->call('cancelSelected')->assertHasErrors('cancelReason')
            ->set('cancelReason', 'Patient is travelling')
            ->call('cancelSelected')->assertHasNoErrors();

        expect($this->nusrat->fresh()->status)->toBe(AppointmentStatus::Cancelled);
    });

    it('does not let a doctor cancel', function () {
        $this->actingAs($this->doctorUser);

        Volt::test('appointments.calendar')
            ->call('select', $this->nusrat->id)
            ->assertDontSee(__('Cancel appointment'))
            ->set('cancelReason', 'x x x')
            ->call('cancelSelected')->assertForbidden();
    });

    it('is in the menu for reception and doctors', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        $this->get(route('dashboard'))->assertSee(route('appointments.calendar'));

        $this->actingAs($this->doctorUser);
        $this->get(route('dashboard'))->assertSee(route('appointments.calendar'));
    });
});

it('seeds two weeks of demo appointments around today without double-booking', function () {
    config(['demo.patients' => 80]);
    Appointment::query()->delete();
    $this->seed([StaffSeeder::class, PatientSeeder::class, AppointmentSeeder::class]);

    $all = Appointment::holdingSlot()->get();
    expect($all)->not->toBeEmpty()
        ->and(Appointment::where('starts_at', '<', now())->where('status', AppointmentStatus::Confirmed)->count())->toBe(0)
        ->and(Appointment::where('starts_at', '>', now())->where('status', AppointmentStatus::Completed)->count())->toBe(0);

    foreach (['doctor_id', 'patient_id', 'chair_id'] as $owner) {
        $all->whereNotNull($owner)->groupBy($owner)->each(function ($list) use ($owner) {
            $sorted = $list->sortBy('starts_at')->values();
            for ($i = 1; $i < $sorted->count(); $i++) {
                expect($sorted[$i]->starts_at->gte($sorted[$i - 1]->ends_at))->toBeTrue("{$owner} double-booked");
            }
        });
    }

    $count = Appointment::count();
    $this->seed(AppointmentSeeder::class);
    expect(Appointment::count())->toBe($count);
});
