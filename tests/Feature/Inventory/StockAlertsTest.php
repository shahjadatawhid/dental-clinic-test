<?php

use App\Actions\Inventory\SaveItem;
use App\Actions\Inventory\StockMovements;
use App\Enums\RoleName;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\User;
use App\Notifications\StockAlertsDigest;
use App\Services\StockAlerts;
use App\Settings\Settings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Notification;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->staff = User::factory()->withRole(RoleName::InventoryStaff)->create();
    $this->actingAs($this->staff);
    $this->alerts = app(StockAlerts::class);
    $this->lido = app(SaveItem::class)->handle(null, ['name' => 'Lidocaine 2% cartridge', 'category' => 'anaesthetic', 'unit' => 'cartridge', 'track_expiry' => true, 'reorder_level' => '20']);
});

function oldBatch(InventoryItem $item, string $qty, string $no = 'OLD-1'): StockBatch
{
    $b = StockBatch::create(['inventory_item_id' => $item->id, 'batch_no' => $no, 'expiry_on' => today()->subDays(3)->toDateString(), 'received_on' => today()->subYear()->toDateString()]);
    $b->forceFill(['qty_on_hand' => $qty])->save();
    $item->forceFill(['qty_on_hand' => number_format((float) $item->fresh()->qty_on_hand + (float) $qty, 2, '.', '')])->save();

    return $b;
}

it('shows 10 units expiring next month as expiring soon (acceptance)', function () {
    app(StockMovements::class)->receive($this->lido, ['qty' => '10', 'batch_no' => 'L-301', 'expiry_on' => today()->addMonth()->toDateString()]);

    $expiry = today()->addMonth();
    $warn = $this->alerts->warningDays(); // 30 by default

    // Shows once the expiry is within the warning window, not before.
    expect($this->alerts->expiringSoon($expiry->copy()->subDays($warn))->pluck('batch_no')->all())->toBe(['L-301'])
        ->and($this->alerts->expiringSoon($expiry->copy()->subDays($warn + 1)))->toHaveCount(0)
        ->and($this->alerts->expired())->toHaveCount(0);

    // A wider window shows it today; a narrower one leaves it out until it is closer.
    app(Settings::class)->setMany(['inventory.expiry_warning_days' => 45]);
    expect($this->alerts->expiringSoon()->pluck('batch_no')->all())->toBe(['L-301']);
    app(Settings::class)->setMany(['inventory.expiry_warning_days' => 14]);
    expect($this->alerts->expiringSoon())->toHaveCount(0)
        ->and($this->alerts->expiringSoon($expiry->copy()->subDays(10)))->toHaveCount(1);
});

it('lists expired batches with stock, and items under their reorder level', function () {
    oldBatch($this->lido, '6');
    app(StockMovements::class)->receive($this->lido, ['qty' => '100', 'expiry_on' => today()->addYear()->toDateString()]);
    $empty = oldBatch($this->lido, '0', 'EMPTY');

    expect($this->alerts->expired()->pluck('batch_no')->all())->toBe(['OLD-1'])
        ->and($this->alerts->low())->toHaveCount(0)
        ->and($this->alerts->counts())->toBe(['low' => 0, 'expiring' => 0, 'expired' => 1]);

    app(StockMovements::class)->use($this->lido, '90');
    expect($this->alerts->low()->pluck('name')->all())->toBe(['Lidocaine 2% cartridge']);

    $this->lido->forceFill(['is_active' => false])->save();
    expect($this->alerts->counts())->toBe(['low' => 0, 'expiring' => 0, 'expired' => 0]);
});

it('emails inventory staff each morning, and says nothing when all is well', function () {
    Notification::fake();
    $this->lido->forceFill(['reorder_level' => '0'])->save();

    $this->artisan('app:stock-alerts')->expectsOutput('Nothing to report.')->assertSuccessful();
    Notification::assertNothingSent();

    oldBatch($this->lido, '6');
    $manager = User::factory()->withRole(RoleName::Manager)->create();
    $this->artisan('app:stock-alerts')->assertSuccessful();

    Notification::assertSentTo($this->staff, StockAlertsDigest::class, function (StockAlertsDigest $n) {
        $mail = $n->toMail($this->staff);

        return $n->expired === ['Lidocaine 2% cartridge, batch OLD-1: 6 cartridge, expired '.today()->subDays(3)->format('j M Y')]
            && str_contains($mail->subject, '1 expired');
    });
    Notification::assertNotSentTo($manager, StockAlertsDigest::class);
});

it('is on the schedule', function () {
    $events = collect(app(Schedule::class)->events())->map->command->implode(' ');

    expect($events)->toContain('app:stock-alerts');
});

describe('screens', function () {
    it('shows the alerts and writes off an expired batch', function () {
        $b = oldBatch($this->lido, '6');
        app(StockMovements::class)->receive($this->lido, ['qty' => '10', 'batch_no' => 'L-301', 'expiry_on' => today()->addDays(12)->toDateString()]);

        Volt::test('inventory.alerts')
            ->assertSee('Expired (1)')
            ->assertSee('OLD-1')
            ->assertSee('Expiring soon (1)')
            ->assertSee('in 12 days')
            ->assertSee('Running low (1)')
            ->call('writeOff', $b->id)
            ->assertSee('Lidocaine 2% cartridge: 6 cartridge written off.')
            ->assertSee('Expired (0)');

        expect($this->lido->fresh()->qty_on_hand)->toBe('10.00');
    });

    it('puts a stock callout on the dashboard', function () {
        oldBatch($this->lido, '6');

        $this->get(route('dashboard'))->assertOk()->assertSee('Stock needs attention')->assertSee('1 batch expired')->assertSee('1 item running low');

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        $this->get(route('dashboard'))->assertDontSee('Stock needs attention');
    });

    it('lets the manager see the alerts but not write off', function () {
        oldBatch($this->lido, '6');
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('inventory.alerts'))->assertOk()->assertSee('OLD-1')->assertDontSee('Write off');
    });
});
