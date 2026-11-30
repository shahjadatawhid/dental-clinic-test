<?php

use App\Actions\Billing\ApplyCredit;
use App\Actions\Billing\Discounts;
use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\OpeningBalances;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Staff;
use App\Models\User;
use App\Services\IncomeReport;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;

// December: Dr. Farhana bills an RCT ৳8,000 (৳500 discount) + X-ray ৳500; Dr. Kamal a
// scaling ৳2,000. Payments: ৳4,000 cash and ৳1,000 bKash on Farhana's bill, ৳2,000 on
// Kamal's; a ৳3,000 advance not yet used; ৳700 on an old due.
beforeEach(function () {
    Carbon::setTestNow('2026-12-10 12:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    $this->farhana = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Farhana Islam']))->create();
    $this->kamal = Doctor::factory()->for(Staff::factory()->doctor()->state(['full_name' => 'Dr. Kamal Hossain']))->create();
    $rct = Procedure::factory()->create(['name' => 'Root canal', 'default_price' => '8000']);
    $xray = Procedure::factory()->create(['name' => 'X-ray', 'default_price' => '500']);
    $scaling = Procedure::factory()->create(['name' => 'Scaling', 'default_price' => '2000']);
    $drafts = app(InvoiceDrafts::class);
    $pay = app(RecordPayment::class);

    $nusrat = Patient::factory()->create();
    $b1 = $drafts->standalone($nusrat, $this->farhana);
    $line = $drafts->addItem($b1, ['procedure_id' => $rct->id]);
    $drafts->addItem($b1, ['procedure_id' => $xray->id]);
    app(Discounts::class)->onLine($line, ['amount' => '500', 'reason' => 'Second visit']);
    $drafts->issue($b1);
    $pay->handle($nusrat, ['methods' => [['method' => 'cash', 'amount' => '4000'], ['method' => 'bkash', 'amount' => '1000', 'reference' => 'TX1']]]);

    $rahim = Patient::factory()->create();
    $b2 = $drafts->standalone($rahim, $this->kamal);
    $drafts->addItem($b2, ['procedure_id' => $scaling->id]);
    $drafts->issue($b2);
    $pay->handle($rahim, ['methods' => [['method' => 'cash', 'amount' => '2000']]]);
    $pay->handle($rahim, ['methods' => [['method' => 'cash', 'amount' => '3000']], 'as_advance' => true]);

    $old = Patient::factory()->create();
    app(OpeningBalances::class)->record($old, ['amount' => '700', 'as_of' => '2025-06-30']);
    $pay->handle($old, ['methods' => [['method' => 'cash', 'amount' => '700']]]);

    $this->report = app(IncomeReport::class)->between(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
});

afterEach(fn () => Carbon::setTestNow());

it('totals billed, discounts, collected and money received', function () {
    $r = $this->report;

    expect($r['billed'])->toBe('10000.00')            // 7,500 + 500 + 2,000
        ->and($r['discounts'])->toBe('500.00')
        ->and($r['collected'])->toBe('7000.00')       // 5,000 + 2,000
        ->and($r['opening_collected'])->toBe('700.00')
        ->and($r['received'])->toBe('10700.00')
        ->and($r['by_method'])->toBe(['cash' => '9700.00', 'bkash' => '1000.00'])
        ->and($r['advances'])->toBe('3000.00');
});

it('splits by doctor', function () {
    expect(collect($this->report['by_doctor'])->map(fn ($r) => [$r['label'], $r['billed'], $r['collected'], $r['lines']])->all())->toBe([
        ['Dr. Farhana Islam', '8000.00', '5000.00', 2],
        ['Dr. Kamal Hossain', '2000.00', '2000.00', 1],
    ]);
});

it('splits collections over a bill\'s lines in proportion, to the paisa', function () {
    $by = collect($this->report['by_procedure'])->keyBy('label');

    // ৳5,000 over RCT 7,500 and X-ray 500 → 4,687.50 and 312.50
    expect($by['Root canal']['collected'])->toBe('4687.50')
        ->and($by['X-ray']['collected'])->toBe('312.50')
        ->and($by['Scaling']['collected'])->toBe('2000.00')
        ->and($by['Root canal']['billed'])->toBe('7500.00');
});

it('counts an advance as collected on the day it is used', function () {
    Carbon::setTestNow('2027-01-05 10:00');
    $patient = Invoice::where('doctor_id', $this->kamal->id)->sole()->patient;
    $drafts = app(InvoiceDrafts::class);
    $bill = $drafts->standalone($patient, $this->kamal);
    $drafts->addItem($bill, ['description' => 'Filling', 'unit_price' => '1500']);
    $drafts->issue($bill);
    app(ApplyCredit::class)->handle($patient);

    $jan = app(IncomeReport::class)->between(Carbon::parse('2027-01-01'), Carbon::parse('2027-01-31'));
    expect($jan['collected'])->toBe('1500.00')->and($jan['received'])->toBe('0.00');
});

it('leaves out void bills and void receipts', function () {
    $rahim = Invoice::where('doctor_id', $this->kamal->id)->sole()->patient;
    app(VoidBilling::class)->receipt($rahim->receipts()->oldest('id')->first(), 'Entered on the wrong patient');

    $r = app(IncomeReport::class)->between(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
    expect($r['collected'])->toBe('5000.00')->and($r['received'])->toBe('8700.00');
});

describe('the page', function () {
    it('shows the totals and switches between doctor and procedure', function () {
        Volt::test('reports.income')
            ->assertSee('৳10,000')
            ->assertSee('৳7,000')
            ->assertSeeInOrder(['Dr. Farhana Islam', '৳8,000', '৳5,000', 'Dr. Kamal Hossain'])
            ->set('by', 'procedure')
            ->assertSee('Root canal')
            ->assertSee('৳4,687.50');
    });

    it('is for owner, manager and accountant', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('reports.income'))->assertForbidden();
    });
});
