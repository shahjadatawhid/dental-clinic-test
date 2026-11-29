<?php

use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\VoidBilling;
use App\Models\Patient;
use App\Models\User;
use App\Services\DaySummary;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-11-30 20:00');
    $this->artisan('app:sync-sequences');
    $this->actingAs(User::factory()->create());
    $this->patient = Patient::factory()->create();
    $this->pay = fn (array $methods, string $date = '2026-11-30') => app(RecordPayment::class)
        ->handle($this->patient, ['methods' => $methods, 'receipt_date' => $date]);
});

afterEach(fn () => Carbon::setTestNow());

it('adds up the day\'s money per method', function () {
    ($this->pay)([['method' => 'cash', 'amount' => '1000'], ['method' => 'bkash', 'amount' => '500', 'reference' => 'T1']]);
    ($this->pay)([['method' => 'cash', 'amount' => '250.50']]);
    ($this->pay)([['method' => 'card', 'amount' => '2000', 'reference' => 'SLIP9']]);

    $day = app(DaySummary::class)->for(Carbon::parse('2026-11-30'));

    expect($day['expected'])->toBe(['cash' => '1250.50', 'bkash' => '500.00', 'nagad' => '0.00', 'card' => '2000.00', 'bank' => '0.00'])
        ->and($day['expected_total'])->toBe('3750.50')
        ->and($day['receipt_count'])->toBe(3)
        ->and($day['receipts'])->toHaveCount(3);
});

it('leaves out other days and voided receipts, but lists the voided ones', function () {
    ($this->pay)([['method' => 'cash', 'amount' => '1000']], '2026-11-29');
    $wrong = ($this->pay)([['method' => 'cash', 'amount' => '700']]);
    ($this->pay)([['method' => 'cash', 'amount' => '300']]);
    app(VoidBilling::class)->receipt($wrong, 'Entered twice');

    $day = app(DaySummary::class)->for(Carbon::parse('2026-11-30'));

    expect($day['expected']['cash'])->toBe('300.00')
        ->and($day['receipt_count'])->toBe(1)
        ->and($day['void_count'])->toBe(1)
        ->and($day['receipts'])->toHaveCount(2);
});

it('is all zero on a day with no money', function () {
    $day = app(DaySummary::class)->for(Carbon::parse('2026-11-30'));

    expect($day['expected_total'])->toBe('0.00')->and(array_unique(array_values($day['expected'])))->toBe(['0.00']);
});
