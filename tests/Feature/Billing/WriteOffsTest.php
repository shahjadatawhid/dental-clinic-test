<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\WriteOffs;
use App\Enums\InvoiceStatus;
use App\Enums\RoleName;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\User;
use App\Models\WriteOff;
use App\Services\BalanceService;
use App\Services\DuesReport;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// A ৳3,000 bill; the patient paid ৳2,000 and will not pay the rest.
beforeEach(function () {
    Carbon::setTestNow('2026-12-05 11:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->reception = User::factory()->withRole(RoleName::Receptionist)->create(['name' => 'Shirin']);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Mitu']);
    $this->actingAs($this->reception);
    $this->patient = Patient::factory()->create(['full_name' => 'Nusrat Jahan']);
    $drafts = app(InvoiceDrafts::class);
    $bill = $drafts->standalone($this->patient);
    $drafts->addItem($bill, ['description' => 'Root canal', 'unit_price' => '3000']);
    $this->bill = $drafts->issue($bill);
    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '2000']]]);
    $this->bill->refresh();
    $this->writeOffs = app(WriteOffs::class);
});

afterEach(fn () => Carbon::setTestNow());

it('🧪 writes off the rest of a bill only once approved, marking it written off', function () {
    $w = $this->writeOffs->request($this->bill, '1000', 'Patient moved abroad, cannot be reached');

    expect($w->status)->toBe(WriteOff::REQUESTED)
        ->and($this->bill->fresh()->balance)->toBe('1000.00'); // nothing changes yet

    expect(fn () => $this->writeOffs->approve($w))->toThrow(AuthorizationException::class);

    $this->actingAs($this->manager);
    $this->writeOffs->approve($w);

    $bill = $this->bill->fresh();
    expect($bill)->balance->toBe('0.00')->written_off_total->toBe('1000.00')->paid_total->toBe('2000.00')
        ->and($bill->status)->toBe(InvoiceStatus::WrittenOff)
        ->and($bill->status->label())->toBe('Written off')
        ->and(app(BalanceService::class)->forPatient($this->patient)['due'])->toBe('0.00')
        ->and(collect(app(DuesReport::class)->asOf(today())['rows']))->toBeEmpty()
        ->and(Activity::whereIn('event', ['write_off_requested', 'write_off_approved'])->count())->toBe(2);
});

it('writes off part of a bill, leaving the rest due', function () {
    $w = $this->writeOffs->request($this->bill, '300', 'Small balance not worth chasing');
    $this->actingAs($this->manager);
    $this->writeOffs->approve($w);

    expect($this->bill->fresh())->balance->toBe('700.00')->status->toBe(InvoiceStatus::PartiallyPaid);
});

it('never asks for more than is due, counting requests already waiting', function () {
    expect(fn () => $this->writeOffs->request($this->bill, '1500', 'Hardship case here'))->toThrow(ValidationException::class, 'At most ৳1,000');

    $this->writeOffs->request($this->bill, '600', 'Hardship case here');
    expect(fn () => $this->writeOffs->request($this->bill, '500', 'Hardship case here'))->toThrow(ValidationException::class, 'At most ৳400');
});

it('checks again on approval if money came in meanwhile', function () {
    $w = $this->writeOffs->request($this->bill, '1000', 'Patient moved abroad');
    app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '500']]]);

    $this->actingAs($this->manager);
    expect(fn () => $this->writeOffs->approve($w))->toThrow(ValidationException::class, 'now has only ৳500 due');
});

it('is rejected with a reason, and decided once', function () {
    $w = $this->writeOffs->request($this->bill, '1000', 'Patient moved abroad');
    $this->actingAs($this->manager);

    expect(fn () => $this->writeOffs->reject($w, ''))->toThrow(ValidationException::class);
    $this->writeOffs->reject($w, 'Call them again first');

    expect($w->fresh()->status)->toBe(WriteOff::REJECTED)
        ->and($this->bill->fresh()->balance)->toBe('1000.00')
        ->and(fn () => $this->writeOffs->approve($w))->toThrow(ValidationException::class, 'already rejected');
});

it('needs a reason and an amount', function () {
    expect(fn () => $this->writeOffs->request($this->bill, '100', 'no'))->toThrow(ValidationException::class, 'Say why')
        ->and(fn () => $this->writeOffs->request($this->bill, '0', 'Patient moved abroad'))->toThrow(ValidationException::class);
});

it('is not for roles without refunds', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());

    expect(fn () => $this->writeOffs->request($this->bill, '100', 'Patient moved abroad'))->toThrow(AuthorizationException::class);
});

describe('screens', function () {
    it('asks from the bill, and the manager approves there', function () {
        Volt::test('billing.invoice', ['invoice' => $this->bill])
            ->call('openWriteOff')
            ->assertSet('writeOffAmount', '1000.00')
            ->set('writeOffReason', 'Patient moved abroad')
            ->call('requestWriteOff')
            ->assertHasNoErrors()
            ->assertSee('Patient moved abroad')
            ->assertDontSee('wire:click="approveWriteOff(', false);

        $this->actingAs($this->manager);
        Volt::test('billing.invoice', ['invoice' => $this->bill->fresh()])
            ->call('approveWriteOff', WriteOff::sole()->id)
            ->assertSee('Written off');
    });

    it('lists write-offs waiting on the Refunds & write-offs page', function () {
        $this->writeOffs->request($this->bill, '1000', 'Patient moved abroad');
        $this->actingAs($this->manager);

        Volt::test('billing.refunds')
            ->assertSee('Write-offs waiting (1)')
            ->call('approveWriteOff', WriteOff::sole()->id)
            ->assertSee('৳1,000 written off.');

        expect(Invoice::sole()->status)->toBe(InvoiceStatus::WrittenOff);
    });
});
