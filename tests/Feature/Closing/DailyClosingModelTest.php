<?php

use App\Authorization\AuditLogAccess;
use App\Enums\ClosingStatus;
use App\Enums\RoleName;
use App\Models\DailyClosing;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

function closingFor(string $date, array $attrs = []): DailyClosing
{
    $c = new DailyClosing([
        'closing_date' => $date, 'expected' => ['cash' => '5000.00'], 'counted' => ['cash' => '4900.00'],
        'expected_total' => '5000', 'counted_total' => '4900', 'difference' => '-100', ...$attrs,
    ]);
    $c->status = ClosingStatus::Closed;
    $c->save();

    return $c;
}

it('keeps one closing per day with amounts per method', function () {
    $c = closingFor('2026-11-30')->fresh();

    expect($c->expected)->toBe(['cash' => '5000.00'])
        ->and($c->difference)->toBe('-100.00')
        ->and($c->isClosed())->toBeTrue();

    closingFor('2026-11-30');
})->throws(QueryException::class);

it('knows whether a day is locked', function () {
    closingFor('2026-11-29');
    closingFor('2026-11-28')->forceFill(['status' => ClosingStatus::Reopened])->save();

    expect(DailyClosing::isDayClosed(Carbon::parse('2026-11-29')))->toBeTrue()
        ->and(DailyClosing::isDayClosed(Carbon::parse('2026-11-28')))->toBeFalse()
        ->and(DailyClosing::isDayClosed(Carbon::parse('2026-11-30')))->toBeFalse();
});

it('links the day\'s receipts', function () {
    $c = closingFor('2026-11-30');
    Receipt::factory()->create(['closing_id' => $c->id]);

    expect($c->receipts)->toHaveCount(1);
});

it('shows closing audit entries only to those who may see closings', function () {
    $this->artisan('app:sync-permissions');

    expect(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::SystemAdmin)->create()))->toContain('daily_closings')
        ->and(AuditLogAccess::hiddenFor(User::factory()->withRole(RoleName::Accountant)->create()))->not->toContain('daily_closings');
});
