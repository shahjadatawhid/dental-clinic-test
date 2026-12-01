<?php

use App\Actions\Lab\LabOrders;
use App\Actions\Lab\SaveLab;
use App\Enums\LabOrderStatus;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Services\LabReport;
use Illuminate\Support\Carbon;

// Smile Dental Lab: two crowns came back in November (5 and 9 days; the second late), one
// bridge still out past its due date. Pearl Lab: one crown back in 3 days.
beforeEach(function () {
    Carbon::setTestNow('2026-12-08 10:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::LabCoordinator)->create());
    $this->smile = app(SaveLab::class)->handle(null, ['name' => 'Smile Dental Lab']);
    $this->pearl = app(SaveLab::class)->handle(null, ['name' => 'Pearl Lab']);
    $doctor = Doctor::factory()->create();
    $make = function ($lab, string $status, string $sent, ?string $due, ?string $back, ?string $cost = null, string $paid = '0') use ($doctor) {
        $o = app(LabOrders::class)->create(Patient::factory()->create(), ['lab_id' => $lab->id, 'work_type' => 'crown', 'doctor_id' => $doctor->id]);
        $o->forceFill(['status' => $status, 'sent_on' => $sent, 'due_on' => $due, 'received_on' => $back, 'cost' => $cost, 'paid_total' => $paid,
            'payment_status' => $cost === null || (float) $paid <= 0 ? 'unpaid' : ((float) $paid >= (float) $cost ? 'paid' : 'partial')])->save();

        return $o;
    };
    $make($this->smile, LabOrderStatus::Fitted->value, '2026-11-02', '2026-11-09', '2026-11-07', '3500', '3500');
    $make($this->smile, LabOrderStatus::Received->value, '2026-11-10', '2026-11-15', '2026-11-19', '4000', '1000');
    $make($this->smile, LabOrderStatus::Sent->value, '2026-11-25', '2026-12-02', null, '6000');
    $make($this->pearl, LabOrderStatus::Fitted->value, '2026-11-20', '2026-11-25', '2026-11-23');
    $make($this->pearl, LabOrderStatus::Cancelled->value, '2026-11-21', '2026-11-25', '2026-11-22', '9999');
});

afterEach(fn () => Carbon::setTestNow());

it('works out turnaround, lateness and what is owed per lab', function () {
    $r = app(LabReport::class)->between(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

    [$pearl, $smile] = $r['labs'];
    expect($smile['lab']->name)->toBe('Smile Dental Lab')
        ->and($smile['sent'])->toBe(3)
        ->and($smile['back'])->toBe(2)
        ->and($smile['avg_days'])->toBe(7.0)
        ->and($smile['max_days'])->toBe(9)
        ->and($smile['late'])->toBe(1)
        ->and($smile['overdue_now'])->toBe(1)
        ->and($smile['charged'])->toBe('13500.00')
        ->and($smile['paid'])->toBe('4500.00')
        ->and($smile['due'])->toBe('9000.00')
        ->and($smile['oldest_unpaid']->toDateString())->toBe('2026-11-10')
        ->and($pearl['back'])->toBe(1)       // the cancelled order is left out
        ->and($pearl['avg_days'])->toBe(3.0)
        ->and($pearl['due'])->toBe('0.00')
        ->and($r['totals'])->toMatchArray(['sent' => 4, 'back' => 3, 'avg_days' => 5.7, 'late' => 1, 'overdue_now' => 1, 'due' => '9000.00']);
});

it('limits turnaround to work that came back in the period', function () {
    $r = app(LabReport::class)->between(Carbon::parse('2026-11-15'), Carbon::parse('2026-11-30'), $this->smile->id);

    expect($r['labs'])->toHaveCount(1)
        ->and($r['labs'][0]['back'])->toBe(1)
        ->and($r['labs'][0]['avg_days'])->toBe(9.0)
        ->and($r['labs'][0]['due'])->toBe('9000.00'); // bills are as of today
});

describe('the page', function () {
    it('shows bills to the accountant', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());

        $this->get(route('reports.labs', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()
            ->assertSee('Smile Dental Lab')->assertSee('Owed to labs now')->assertSee('9,000')->assertSee('since 10 Nov 2026');
    });

    it('shows turnaround but no money to the lab coordinator', function () {
        $this->get(route('reports.labs', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()
            ->assertSee('Smile Dental Lab')->assertSee('days on average')->assertDontSee('Owed to labs now')->assertDontSee('9,000');
    });

    it('is closed to those without lab access', function () {
        $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());

        $this->get(route('reports.labs'))->assertForbidden();
    });
});
