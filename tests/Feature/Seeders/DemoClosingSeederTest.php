<?php

use App\Actions\Billing\RecordPayment;
use App\Enums\RoleName;
use App\Models\DailyClosing;
use App\Models\Patient;
use App\Models\User;
use Database\Seeders\DemoClosingSeeder;
use Illuminate\Support\Carbon;

it('closes the demo\'s past days with a float, leaving yesterday and today open', function () {
    Carbon::setTestNow('2026-12-05 20:00');
    $this->artisan('app:sync-sequences');
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    $patient = Patient::factory()->create();
    foreach (['2026-12-01' => '5000', '2026-12-03' => '1500', '2026-12-04' => '900', '2026-12-05' => '700'] as $date => $amount) {
        app(RecordPayment::class)->handle($patient, ['methods' => [['method' => 'cash', 'amount' => $amount]], 'receipt_date' => $date, 'as_advance' => true]);
    }
    auth()->logout();

    $this->seed(DemoClosingSeeder::class);
    $this->seed(DemoClosingSeeder::class);

    $closings = DailyClosing::query()->orderBy('closing_date')->get();
    expect($closings->map(fn ($c) => $c->closing_date->toDateString())->all())->toBe(['2026-12-01', '2026-12-03'])
        ->and($closings->pluck('cash_left')->all())->toBe(['2000.00', '2000.00'])
        ->and($closings[1]->opening_cash)->toBe('2000.00')
        ->and($closings[1]->counted['cash'])->toBe('3500.00')   // ৳2,000 float + ৳1,500
        ->and($closings->pluck('difference')->unique()->all())->toBe(['0.00'])
        ->and(DailyClosing::isDayClosed(Carbon::parse('2026-12-04')))->toBeFalse()
        ->and(auth()->check())->toBeFalse();
    Carbon::setTestNow();
});
