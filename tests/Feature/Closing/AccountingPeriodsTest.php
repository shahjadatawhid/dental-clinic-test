<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Closing\AccountingPeriods;
use App\Actions\Closing\CloseDay;
use App\Enums\RoleName;
use App\Models\AccountingPeriod;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;
use Spatie\Activitylog\Models\Activity;

// Today is 6 Dec. November had money on 3 and 20 Nov.
beforeEach(function () {
    Carbon::setTestNow('2026-12-06 10:00');
    $this->artisan('app:sync-permissions');
    $this->artisan('app:sync-sequences');
    $this->accountant = User::factory()->withRole(RoleName::Accountant)->create(['name' => 'Ayesha']);
    $this->manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->actingAs($this->manager);
    $patient = Patient::factory()->create();
    foreach (['2026-11-03', '2026-11-20'] as $d) {
        app(RecordPayment::class)->handle($patient, ['methods' => [['method' => 'cash', 'amount' => '500']], 'as_advance' => true, 'receipt_date' => $d]);
    }
    $this->actingAs($this->accountant);
    $this->periods = app(AccountingPeriods::class);
});

afterEach(fn () => Carbon::setTestNow());

function closeNovDays(): void
{
    $me = auth()->user();
    test()->actingAs(test()->manager);
    foreach (['2026-11-03', '2026-11-20'] as $d) {
        app(CloseDay::class)->handle($d, ['cash' => '500']);
    }
    test()->actingAs($me);
}

describe('defining', function () {
    it('adds a calendar month, once', function () {
        $nov = $this->periods->defineMonth(Carbon::parse('2026-11-15'));

        expect($nov->name)->toBe('November 2026')
            ->and($nov->starts_on->toDateString())->toBe('2026-11-01')
            ->and($nov->ends_on->toDateString())->toBe('2026-11-30')
            ->and($nov->isClosed())->toBeFalse()
            ->and($this->periods->defineMonth(Carbon::parse('2026-11-02'))->id)->toBe($nov->id);
    });

    it('takes a custom cutoff but never overlapping periods', function () {
        $this->periods->define('Nov cycle', '2026-10-26', '2026-11-25');

        expect(fn () => $this->periods->defineMonth(Carbon::parse('2026-11-10')))->toThrow(ValidationException::class, 'overlaps Nov cycle')
            ->and(fn () => $this->periods->define('Backwards', '2026-12-10', '2026-12-01'))->toThrow(ValidationException::class, 'ends before')
            ->and($this->periods->define('Dec cycle', '2026-11-26', '2026-12-25')->name)->toBe('Dec cycle');
    });

    it('is for the accountant', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        expect(fn () => $this->periods->defineMonth(today()))->toThrow(AuthorizationException::class);
    });
});

describe('🧪 closing and reopening', function () {
    it('closes only when every day with money in it is closed', function () {
        $nov = $this->periods->defineMonth(Carbon::parse('2026-11-01'));

        expect($this->periods->openDaysWithMoney($nov))->toBe(['2026-11-03', '2026-11-20'])
            ->and(fn () => $this->periods->close($nov))->toThrow(ValidationException::class, 'Close these days first: 3 Nov, 20 Nov');

        closeNovDays();
        $closed = $this->periods->close($nov, 'Books checked against the bank statement');

        expect($closed->isClosed())->toBeTrue()
            ->and($closed->closed_by)->toBe($this->accountant->id)
            ->and(AccountingPeriod::closedOn(Carbon::parse('2026-11-15'))?->id)->toBe($nov->id)
            ->and(Activity::where('event', 'period_closed')->exists())->toBeTrue();
    });

    it('does not close a period that has not ended', function () {
        $dec = $this->periods->defineMonth(today());

        expect(fn () => $this->periods->close($dec))->toThrow(ValidationException::class, 'has not ended');
    });

    it('reopens with a reason, by the accountant or the manager', function () {
        $nov = $this->periods->defineMonth(Carbon::parse('2026-11-01'));
        closeNovDays();
        $this->periods->close($nov);

        expect(fn () => $this->periods->reopen($nov, ''))->toThrow(ValidationException::class);

        $this->actingAs($this->manager);
        $this->periods->reopen($nov, 'Late bank charge to record');
        expect($nov->fresh())->isClosed()->toBeFalse()->reopen_reason->toBe('Late bank charge to record')
            ->and(Activity::where('event', 'period_reopened')->exists())->toBeTrue();

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        expect(fn () => $this->periods->reopen($nov->fresh(), 'No reason'))->toThrow(AuthorizationException::class);
    });
});

describe('the periods page', function () {
    it('adds recent months, shows days still open, closes and reopens', function () {
        Volt::test('closing.periods')
            ->assertSee('No periods yet')
            ->call('addMonth', '2026-11')
            ->assertSee('November 2026')
            ->assertSee('Days still open: 3 Nov, 20 Nov')
            ->call('ask', 'close', AccountingPeriod::sole()->id)
            ->call('confirm')
            ->assertSee('Close these days first');

        closeNovDays();
        Volt::test('closing.periods')
            ->call('ask', 'close', AccountingPeriod::sole()->id)->set('note', 'Checked')->call('confirm')
            ->assertSee('November 2026 closed.')
            ->assertSee('Closed by Ayesha');
    });

    it('is visible to the owner, read-only', function () {
        $this->periods->defineMonth(Carbon::parse('2026-11-01'));
        $this->actingAs(User::factory()->withRole(RoleName::Owner)->create());

        $this->get(route('closing.periods'))->assertOk()->assertSee('November 2026')->assertDontSee('Custom period');
    });
});
