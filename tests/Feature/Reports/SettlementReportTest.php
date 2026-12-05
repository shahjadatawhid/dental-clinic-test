<?php

use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Settlement;
use App\Models\User;
use App\Services\SettlementReport;
use Illuminate\Support\Carbon;

// Dr. Rahman: January paid, February approved but unpaid, March still a draft, a void one.
// Dr. Sultana: January paid. One statement ends outside the dates asked for.
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->rahman = Doctor::factory()->create();
    $this->rahman->staff->forceFill(['full_name' => 'Dr. Rahman'])->save();
    $this->sultana = Doctor::factory()->create();
    $this->sultana->staff->forceFill(['full_name' => 'Dr. Sultana'])->save();
    $n = 0;
    $make = function (Doctor $d, string $start, string $end, string $status, string $payable, string $income = '0', string $share = '0', string $costs = '0', string $adjust = '0') use (&$n) {
        Settlement::query()->forceCreate(['settlement_no' => 'ST-2025-'.str_pad((string) ++$n, 5, '0', STR_PAD_LEFT), 'doctor_id' => $d->id,
            'period_start' => $start, 'period_end' => $end, 'status' => $status, 'payable' => $payable, 'income' => $income, 'share' => $share,
            'deductions_doctor' => $costs, 'adjustments' => $adjust, 'clinic_part' => (string) ((float) $income - (float) $payable)]);
    };
    $make($this->rahman, '2025-01-01', '2025-01-31', 'paid', '3000', '10000', '5000', '-1500', '-500');
    $make($this->rahman, '2025-02-01', '2025-02-28', 'approved', '2500', '8000', '2500');
    $make($this->rahman, '2025-03-01', '2025-03-31', 'draft', '1800', '6000', '1800');
    $make($this->rahman, '2025-03-01', '2025-03-31', 'void', '9999', '9999', '9999');
    $make($this->sultana, '2025-01-01', '2025-01-31', 'paid', '4000', '9000', '4000');
    $make($this->sultana, '2025-04-01', '2025-04-30', 'paid', '7777', '7777', '7777');
});

it('sums each doctor\'s statements and splits them into paid, unpaid and draft', function () {
    $r = app(SettlementReport::class)->between(Carbon::parse('2025-01-01'), Carbon::parse('2025-03-31'));

    [$rahman, $sultana] = $r['doctors'];
    expect($rahman['doctor']->name)->toBe('Dr. Rahman')
        ->and($rahman)->toMatchArray(['statements' => 3, 'income' => '24000.00', 'share' => '9300.00', 'doctor_costs' => '-1500.00',
            'adjustments' => '-500.00', 'payable' => '7300.00', 'paid' => '3000.00', 'unpaid' => '2500.00', 'draft' => '1800.00'])
        ->and($sultana)->toMatchArray(['statements' => 1, 'payable' => '4000.00', 'paid' => '4000.00', 'unpaid' => '0.00'])
        ->and($r['totals'])->toMatchArray(['statements' => 4, 'payable' => '11300.00', 'paid' => '7000.00', 'unpaid' => '2500.00', 'draft' => '1800.00']);
});

it('narrows to one doctor', function () {
    $r = app(SettlementReport::class)->between(Carbon::parse('2025-01-01'), Carbon::parse('2025-12-31'), $this->sultana->id);

    expect($r['doctors'])->toHaveCount(1)->and($r['totals']['payable'])->toBe('11777.00');
});

describe('the page', function () {
    it('shows the summary to those who see settlements', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());

        $this->get(route('reports.settlements', ['from' => '2025-01-01', 'to' => '2025-03-31']))->assertOk()
            ->assertSee('Dr. Rahman')->assertSee('৳7,300')->assertSee('৳1,800 in draft')->assertSee('Approved, not paid yet');
    });

    it('is closed to the receptionist', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('reports.settlements'))->assertForbidden();
    });
});
