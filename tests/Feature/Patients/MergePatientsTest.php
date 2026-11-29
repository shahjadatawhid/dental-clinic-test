<?php

use App\Actions\Billing\InvoiceDrafts;
use App\Actions\Billing\RecordPayment;
use App\Actions\Patients\MedicalRecords;
use App\Actions\Patients\MergePatients;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\User;
use App\Models\Visit;
use App\Services\BalanceService;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 10:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->actingAs($this->manager = User::factory()->withRole(RoleName::Manager)->create());

    $this->keep = Patient::factory()->create(['patient_code' => 'FD-01-26-000010', 'full_name' => 'Nusrat Jahan', 'phone' => null, 'date_of_birth' => '1992-01-15', 'email' => null]);
    $this->duplicate = Patient::factory()->create(['patient_code' => 'FD-11-26-000050', 'full_name' => 'Nusrat Jahan', 'phone' => '01711000000', 'email' => 'nj@example.com']);

    // The duplicate has a history of its own.
    Appointment::factory()->for($this->duplicate)->count(2)->create();
    Visit::factory()->for($this->duplicate)->create();
    app(MedicalRecords::class)->addAlert($this->duplicate, ['type' => 'allergy', 'title' => 'Penicillin', 'severity' => 'high', 'source' => 'patient']);
    $drafts = app(InvoiceDrafts::class);
    $bill = $drafts->standalone($this->duplicate);
    $drafts->addItem($bill, ['description' => 'Scaling', 'unit_price' => '2000']);
    $drafts->issue($bill);
    app(RecordPayment::class)->handle($this->duplicate, ['methods' => [['method' => 'cash', 'amount' => '500']]]);
});

afterEach(fn () => Carbon::setTestNow());

it('moves everything to the kept record and closes the duplicate', function () {
    $moved = app(MergePatients::class)->handle($this->duplicate, $this->keep, 'Registered twice, same phone');

    expect($moved)->toBe(['appointments' => 2, 'visits' => 1, 'invoices' => 1, 'receipts' => 1, 'patient_alerts' => 1])
        ->and($this->keep->appointments()->count())->toBe(2)
        ->and($this->keep->activeAlerts()->pluck('title')->all())->toBe(['Penicillin'])
        ->and(app(BalanceService::class)->forPatient($this->keep)['due'])->toBe('1500.00')
        ->and($this->duplicate->fresh()->merged_into_id)->toBe($this->keep->id)
        ->and($this->duplicate->fresh()->is_active)->toBeFalse()
        ->and($this->duplicate->fresh()->patient_code)->toBe('FD-11-26-000050'); // never reused
});

it('fills empty details on the kept record from the duplicate, keeping what it has', function () {
    app(MergePatients::class)->handle($this->duplicate, $this->keep, 'Registered twice');

    expect($this->keep->fresh())
        ->phone->toBe('01711000000')
        ->email->toBe('nj@example.com')
        ->date_of_birth->toDateString()->toBe('1992-01-15');
});

it('records one audited entry with what moved and why', function () {
    app(MergePatients::class)->handle($this->duplicate, $this->keep, 'Registered twice');

    $log = Activity::where('event', 'merged')->sole();
    expect($log->description)->toBe('FD-11-26-000050 merged into FD-01-26-000010')
        ->and($log->properties['reason'])->toBe('Registered twice')
        ->and($log->properties['moved']['appointments'])->toBe(2)
        ->and($log->properties['filled'])->toContain('phone');
});

it('refuses without a reason, with itself, or with an already merged record', function () {
    $merge = app(MergePatients::class);

    expect(fn () => $merge->handle($this->duplicate, $this->keep, ''))->toThrow(ValidationException::class)
        ->and(fn () => $merge->handle($this->keep, $this->keep, 'Same person'))->toThrow(ValidationException::class);

    $merge->handle($this->duplicate, $this->keep, 'Registered twice');
    expect(fn () => $merge->handle($this->duplicate->fresh(), $this->keep, 'Again please'))->toThrow(ValidationException::class, 'already been merged');
});

it('opening the old record leads to the kept one', function () {
    app(MergePatients::class)->handle($this->duplicate, $this->keep, 'Registered twice');

    Volt::test('patients.show', ['patient' => $this->duplicate->fresh()])->assertRedirect(route('patients.show', $this->keep));
});

it('merges from the profile, showing what will move', function () {
    Volt::test('patients.merge', ['duplicate' => $this->duplicate])
        ->assertSee('2 appointments')->assertSee('1 bills')
        ->set('search', 'FD-01-26-000010')
        ->assertSee('FD-01-26-000010')
        ->set('keepId', $this->keep->id)
        ->call('merge')->assertHasErrors('reason')
        ->set('reason', 'Registered twice')
        ->call('merge')->assertHasNoErrors()
        ->assertRedirect(route('patients.show', $this->keep));
});

it('is for managers only', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

    $this->get(route('patients.show', $this->duplicate))->assertDontSee(__('Merge duplicate'));
    Volt::test('patients.merge', ['duplicate' => $this->duplicate])->set('keepId', $this->keep->id)->set('reason', 'Registered twice')
        ->call('merge')->assertForbidden();
});
