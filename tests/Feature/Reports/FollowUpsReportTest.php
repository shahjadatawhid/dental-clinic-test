<?php

use App\Enums\AppointmentStatus;
use App\Enums\PrescriptionStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Staff;
use App\Models\User;
use App\Models\Visit;
use App\Services\FollowUpsReport;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

// Today is Wed 9 Dec. Dr. Farhana saw four patients on 1 Dec and asked each to come back.
beforeEach(function () {
    Carbon::setTestNow('2026-12-09 10:00');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    $this->farhana = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create();
    $this->kamal = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create();
    $this->report = app(FollowUpsReport::class);

    $this->missed = followUpFor('Missed Mina', '2026-12-05');
    $this->due = followUpFor('Due Dalia', '2026-12-12');
    $this->booked = followUpFor('Booked Bina', '2026-12-08');
    Appointment::factory()->for($this->farhana)->for($this->booked->patient)->at('2026-12-15 17:00')->create();
    $this->came = followUpFor('Came Cyrus', '2026-12-08');
    Visit::factory()->for($this->came->patient)->for($this->farhana)->create(['visit_date' => '2026-12-08']);
});

afterEach(fn () => Carbon::setTestNow());

function followUpFor(string $name, string $followUp, ?Doctor $doctor = null, PrescriptionStatus $status = PrescriptionStatus::Issued): Prescription
{
    $doctor ??= test()->farhana;
    $patient = Patient::factory()->create(['full_name' => $name, 'phone' => '0171'.fake()->numerify('#######')]);
    $visit = Visit::factory()->for($patient)->for($doctor)->create(['visit_date' => '2026-12-01']);
    $rx = Prescription::factory()->create(['visit_id' => $visit->id]);
    $rx->forceFill(['status' => $status, 'issued_at' => '2026-12-01 17:30', 'follow_up_on' => $followUp, 'prescription_no' => 'RX-'.$rx->id])->save();

    return $rx->fresh();
}

describe('follow-ups', function () {
    it('sorts each into missed, due, booked or came', function () {
        $rows = collect($this->report->followUps(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')));

        expect($rows->map(fn ($r) => [$r['prescription']->patient->full_name, $r['status']])->all())->toBe([
            ['Missed Mina', 'missed'],
            ['Due Dalia', 'due'],
            ['Booked Bina', 'booked'],
            ['Came Cyrus', 'came'],
        ])
            ->and($rows[2]['next']->starts_at->format('j M H:i'))->toBe('15 Dec 17:00')
            ->and($rows[3]['came_on']->toDateString())->toBe('2026-12-08');
    });

    it('ignores cancelled and replaced prescriptions, and dates outside the range', function () {
        followUpFor('Cancelled Rx', '2026-12-05', status: PrescriptionStatus::Cancelled);
        followUpFor('Replaced Rx', '2026-12-05', status: PrescriptionStatus::Replaced);

        $names = collect($this->report->followUps(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-10')))->map(fn ($r) => $r['prescription']->patient->full_name);

        expect($names->all())->toBe(['Missed Mina', 'Booked Bina', 'Came Cyrus']);
    });

    it('does not count a cancelled booking or the visit the prescription was written in', function () {
        $a = Appointment::factory()->for($this->farhana)->for($this->missed->patient)->at('2026-12-10 17:00')->create();
        $a->forceFill(['status' => AppointmentStatus::Cancelled])->save();

        $row = collect($this->report->followUps(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31')))->first(fn ($r) => $r['prescription']->is($this->missed));
        expect($row['status'])->toBe('missed');
    });

    it('filters by doctor', function () {
        followUpFor('Kamal Patient', '2026-12-05', $this->kamal);

        expect(collect($this->report->followUps(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'), $this->kamal->id))->map(fn ($r) => $r['prescription']->patient->full_name)->all())
            ->toBe(['Kamal Patient']);
    });
});

describe('no-shows', function () {
    it('lists patients who missed an appointment and have not been back or booked', function () {
        $p1 = Patient::factory()->create(['full_name' => 'Gone Gita']);
        $p2 = Patient::factory()->create(['full_name' => 'Rebooked Rumi']);
        $p3 = Patient::factory()->create(['full_name' => 'Walked-in Wasim']);
        foreach ([$p1, $p2, $p3] as $p) {
            Appointment::factory()->for($this->farhana)->for($p)->at('2026-12-03 17:00')->create()->forceFill(['status' => AppointmentStatus::NoShow])->save();
        }
        Appointment::factory()->for($this->farhana)->for($p2)->at('2026-12-16 17:00')->create();
        Visit::factory()->for($p3)->for($this->farhana)->create(['visit_date' => '2026-12-07']);

        expect($this->report->noShows(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-09'))->map(fn ($a) => $a->patient->full_name)->all())
            ->toBe(['Gone Gita']);
    });

    it('shows a patient once, for their latest missed appointment', function () {
        $p = Patient::factory()->create(['full_name' => 'Twice Tania']);
        Appointment::factory()->for($this->farhana)->for($p)->at('2026-12-02 17:00')->create()->forceFill(['status' => AppointmentStatus::NoShow])->save();
        Appointment::factory()->for($this->farhana)->for($p)->at('2026-12-04 17:00')->create()->forceFill(['status' => AppointmentStatus::NoShow])->save();

        $rows = $this->report->noShows(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-09'));
        expect($rows)->toHaveCount(1)->and($rows->first()->starts_at->format('j M'))->toBe('4 Dec');
    });
});

describe('the page', function () {
    it('shows who to call, with phone numbers and a Book button', function () {
        Volt::test('reports.follow-ups')
            ->assertSee('Missed Mina')
            ->assertSee($this->missed->patient->phone)
            ->assertSee('4 days late')
            ->assertSee('Due Dalia')
            ->assertDontSee('Booked Bina')
            ->assertDontSee('Came Cyrus')
            ->assertSee('To call (missed + due) — 2')
            ->set('status', 'booked')->assertSee('Booked Bina')->assertSee('Tue 15 Dec, 17:00')
            ->set('status', 'all')->assertSee('Came Cyrus');
    });

    it('opens the booking form for the patient and doctor', function () {
        Volt::test('reports.follow-ups')
            ->call('book', $this->missed->patient_id, $this->farhana->id)
            ->assertDispatched('open-booking', patientId: $this->missed->patient_id, doctorId: $this->farhana->id);
    });

    it('checks the dates', function () {
        Volt::test('reports.follow-ups')->set('from', '2026-12-10')->set('to', '2026-12-01')->assertSee('The end date is before the start date.');
    });

    it('shows no clinical detail', function () {
        Volt::test('reports.follow-ups')->assertDontSee('Amoxicillin')->assertDontSee($this->missed->prescription_no);
    });

    it('is for the front desk and managers, from the Reports menu', function () {
        $this->get(route('reports.follow-ups'))->assertOk();

        $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
        $this->get(route('reports.follow-ups'))->assertForbidden();
    });
});
