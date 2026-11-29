<?php

use App\Enums\AppointmentStatus as S;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Staff;
use App\Models\User;
use App\Services\AppointmentsReport;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 20:00');
    $this->artisan('app:sync-permissions');
    $farhana = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create();
    $kamal = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create();

    $make = fn (Doctor $d, string $at, S $s) => Appointment::factory()->for($d)->at($at)->status($s)->create();
    foreach (['2026-11-10 10:00', '2026-11-11 10:00', '2026-11-12 10:00'] as $at) {
        $make($farhana, $at, S::Completed);
    }
    $make($farhana, '2026-11-13 10:00', S::NoShow);
    $make($farhana, '2026-11-14 10:00', S::Cancelled);
    $make($kamal, '2026-11-15 10:00', S::Completed);
    $make($kamal, '2026-12-05 10:00', S::Confirmed); // outside the range
});

afterEach(fn () => Carbon::setTestNow());

it('counts appointments per doctor and status with the no-show rate', function () {
    $r = app(AppointmentsReport::class)->between(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

    expect(collect($r['rows'])->map(fn ($row) => [$row['doctor']->staff->full_name, $row['total'], $row['no_show_rate']])->all())->toBe([
        ['Dr. Farhana Islam', 5, 25],  // 1 no-show out of 4 due
        ['Dr. Kamal Hossain', 1, 0],
    ])
        ->and($r['rows'][0]['counts']['cancelled'])->toBe(1)
        ->and($r['totals']['completed'])->toBe(4)
        ->and($r['total'])->toBe(6)
        ->and($r['no_show_rate'])->toBe(20);
});

it('shows the report to reception', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    Volt::test('reports.appointments')
        ->assertSee('Dr. Farhana Islam')->assertSee('25%')->assertSee('20%')
        ->set('from', '2026-12-01')->set('to', '2026-12-31')->assertSee('Dr. Kamal Hossain')->assertDontSee('Dr. Farhana Islam');
});

it('is not for roles without the daily reports', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

    $this->get(route('reports.appointments'))->assertForbidden();
});

it('opens for the accountant too (counts only, no patient details)', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

    $this->get(route('reports.appointments'))->assertOk()->assertSee('Dr. Kamal Hossain');
});
