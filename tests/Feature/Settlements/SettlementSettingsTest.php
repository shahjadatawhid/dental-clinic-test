<?php

use App\Actions\Settlements\SettlementSetup;
use App\Enums\RoleName;
use App\Models\SettlementSharedCost;
use App\Models\User;
use App\Settings\Definitions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::Accountant)->create());
    $this->setup = app(SettlementSetup::class);
});

it('starts monthly, with the week starting on Saturday and no payment charges', function () {
    expect(setting('settlements.period'))->toBe('monthly')
        ->and(setting('settlements.week_starts'))->toBe(6)
        ->and(setting('settlements.charge_bkash'))->toBe('0.00')
        ->and(setting('settlements.doctors_see_own'))->toBeFalse();
});

it('saves the clinic\'s choices and checks them', function () {
    $this->setup->saveSettings(['settlements.period' => 'weekly', 'settlements.week_starts' => 2, 'settlements.charge_bkash' => '1.85', 'settlements.doctors_see_own' => true]);

    expect(setting('settlements.period'))->toBe('weekly')
        ->and(setting('settlements.week_starts'))->toBe(2)
        ->and(setting('settlements.charge_bkash'))->toBe('1.85')
        ->and(setting('settlements.doctors_see_own'))->toBeTrue()
        ->and(fn () => $this->setup->saveSettings(['settlements.period' => 'yearly']))->toThrow(ValidationException::class)
        ->and(fn () => $this->setup->saveSettings(['settlements.charge_card' => '25']))->toThrow(ValidationException::class);
});

it('keeps settlement settings off the admin settings screen', function () {
    expect(collect(Definitions::grouped())->keys()->all())->not->toContain('Doctor settlements');
});

describe('shared clinic costs', function () {
    it('adds and edits a cost', function () {
        $cost = $this->setup->saveSharedCost(null, ['name' => "Director's fixed share", 'amount' => '2,162.50', 'per' => 'week', 'split' => 'equal']);
        $this->setup->saveSharedCost($cost, ['name' => "Director's fixed share", 'amount' => '2200', 'per' => 'week', 'split' => 'by_income', 'is_active' => false]);

        expect($cost->fresh()->amount)->toBe('2200.00')
            ->and($cost->fresh()->split)->toBe('by_income')
            ->and($cost->fresh()->is_active)->toBeFalse()
            ->and(fn () => $this->setup->saveSharedCost(null, ['name' => 'Rent', 'amount' => '0', 'per' => 'month', 'split' => 'equal']))->toThrow(ValidationException::class);
    });

    it('works out the cost for any period', function () {
        $weekly = new SettlementSharedCost(['amount' => '2162.50', 'per' => 'week']);
        $monthly = new SettlementSharedCost(['amount' => '30000', 'per' => 'month']);

        expect($weekly->forPeriod(Carbon::parse('2025-01-04'), Carbon::parse('2025-01-10')))->toBe('2162.50')
            ->and($weekly->forPeriod(Carbon::parse('2025-01-01'), Carbon::parse('2025-01-31')))->toBe('9576.79')   // 31 days ÷ 7
            ->and($monthly->forPeriod(Carbon::parse('2025-02-01'), Carbon::parse('2025-02-28')))->toBe('30000.00')  // a whole month
            ->and($monthly->forPeriod(Carbon::parse('2025-02-01'), Carbon::parse('2025-02-07')))->toBe('7000.00');  // 7 of 30 days
    });
});

describe('the screen', function () {
    it('lets the accountant change settings and costs', function () {
        Volt::test('settlements.settings')
            ->set('form.settlements__period', 'weekly')->set('form.settlements__charge_card', '2')->call('save')->assertSee('Settings saved.')
            ->call('newCost')->set('cost.name', 'Rent share')->set('cost.amount', '5000')->set('cost.per', 'month')->call('saveCost')
            ->assertSee('Rent share');

        expect(setting('settlements.charge_card'))->toBe('2.00')->and(SettlementSharedCost::query()->count())->toBe(1);
    });

    it('shows the manager the settings without letting them change them', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('settlements.settings'))->assertOk()->assertDontSee('Save settings');
        expect(fn () => app(SettlementSetup::class)->saveSettings(['settlements.period' => 'weekly']))->toThrow(AuthorizationException::class);
    });

    it('is closed to the receptionist', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('settlements.settings'))->assertForbidden();
    });
});
