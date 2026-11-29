<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Actions\Closing\CloseDay;
use App\Actions\Closing\ReopenDay;
use App\Enums\ClosingStatus;
use App\Enums\ReceiptStatus;
use App\Enums\RoleName;
use App\Models\DailyClosing;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 20:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->receptionist = User::factory()->withRole(RoleName::Receptionist)->create();
    $this->manager = User::factory()->withRole(RoleName::Manager)->create(['name' => 'Manager Mina']);
    $this->actingAs($this->receptionist);

    $this->patient = Patient::factory()->create();
    $this->receipt = app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '1000']]]);
    $this->closing = app(CloseDay::class)->handle('2026-11-30', ['cash' => '1000']);
});

afterEach(fn () => Carbon::setTestNow());

it('stops the receptionist voiding a receipt of a closed day; the manager can after reopening', function () {
    expect(fn () => app(VoidBilling::class)->receipt($this->receipt, 'Entered twice'))
        ->toThrow(ValidationException::class, '30 Nov 2026 is closed');

    $this->actingAs($this->manager);
    expect(fn () => app(VoidBilling::class)->receipt($this->receipt, 'Entered twice'))->toThrow(ValidationException::class, 'is closed');

    app(ReopenDay::class)->handle($this->closing, 'Receipt was entered twice');
    app(VoidBilling::class)->receipt($this->receipt, 'Entered twice');

    expect($this->receipt->fresh()->status)->toBe(ReceiptStatus::Void);
});

it('takes no new money dated on a closed day', function () {
    expect(fn () => app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '500']]]))
        ->toThrow(ValidationException::class, 'is closed');

    // Back-dating to an open day is still fine.
    expect(app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '500']], 'receipt_date' => '2026-11-29'])->exists)->toBeTrue();
});

describe('reopening', function () {
    it('needs a reason and keeps it, then the day is closed again on the same row', function () {
        $this->actingAs($this->manager);

        expect(fn () => app(ReopenDay::class)->handle($this->closing, 'no'))->toThrow(ValidationException::class);
        app(ReopenDay::class)->handle($this->closing, 'Receipt was entered twice');

        $c = $this->closing->fresh();
        expect($c->status)->toBe(ClosingStatus::Reopened)
            ->and($c->reopened_by)->toBe($this->manager->id)
            ->and($c->reopen_reason)->toBe('Receipt was entered twice')
            ->and(DailyClosing::isDayClosed(Carbon::parse('2026-11-30')))->toBeFalse()
            ->and(Activity::where('event', 'day_reopened')->sole()->properties['reason'])->toBe('Receipt was entered twice');

        app(RecordPayment::class)->handle($this->patient, ['methods' => [['method' => 'cash', 'amount' => '200']]]);
        app(CloseDay::class)->handle('2026-11-30', ['cash' => '1200']);

        expect(DailyClosing::count())->toBe(1)
            ->and(DailyClosing::sole()->expected_total)->toBe('1200.00')
            ->and(DailyClosing::sole()->isClosed())->toBeTrue();
    });

    it('only reopens a closed day', function () {
        $this->actingAs($this->manager);
        app(ReopenDay::class)->handle($this->closing, 'First reopen');

        app(ReopenDay::class)->handle($this->closing->fresh(), 'Second reopen');
    })->throws(ValidationException::class, 'not closed');

    it('is on the closing screen for managers only', function () {
        Volt::test('closing.index')->assertDontSee(__('Reopen day'))
            ->set('reopenReason', 'Trying anyway')->call('reopen')->assertForbidden();

        $this->actingAs($this->manager);
        Volt::test('closing.index')
            ->assertSee(__('Reopen day'))
            ->call('reopen')->assertHasErrors('reopenReason')
            ->set('reopenReason', 'Receipt entered on the wrong day')
            ->call('reopen')->assertHasNoErrors()
            ->assertSee('Reopened: Receipt entered on the wrong day');
    });
});
