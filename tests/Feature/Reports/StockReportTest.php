<?php

use App\Actions\Inventory\SaveItem;
use App\Actions\Inventory\StockMovements;
use App\Enums\RoleName;
use App\Models\StockBatch;
use App\Models\User;
use App\Models\Visit;
use App\Services\StockReport;
use Illuminate\Support\Carbon;

// Gloves: 20 received in October; in November 10 more, 6 used (2 on a visit), count found
// 1 short. Lidocaine: one batch received in November that has since expired.
beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $stock = app(StockMovements::class);
    $this->gloves = app(SaveItem::class)->handle(null, ['name' => 'Nitrile gloves (M)', 'category' => 'ppe', 'unit' => 'box', 'reorder_level' => '25']);
    $this->lido = app(SaveItem::class)->handle(null, ['name' => 'Lidocaine 2% cartridge', 'category' => 'anaesthetic', 'unit' => 'cartridge', 'track_expiry' => true]);
    $visit = Visit::factory()->create();

    Carbon::setTestNow('2026-10-05 10:00');
    $stock->receive($this->gloves, ['qty' => '20', 'unit_cost' => '450']);
    Carbon::setTestNow('2026-11-03 10:00');
    $stock->receive($this->gloves, ['qty' => '10', 'unit_cost' => '500']);
    $stock->receive($this->lido, ['qty' => '30', 'unit_cost' => '35', 'expiry_on' => '2026-11-30']);
    Carbon::setTestNow('2026-11-10 10:00');
    $stock->use($this->gloves, '4');
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
    $stock->useOnVisit($visit, $this->gloves, '2');
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    Carbon::setTestNow('2026-11-28 10:00');
    $stock->adjust($this->gloves, '-1', 'Monthly count');
    Carbon::setTestNow('2026-12-08 10:00');
});

afterEach(fn () => Carbon::setTestNow());

it('balances opening, movements and closing for the period', function () {
    $r = app(StockReport::class)->between(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
    $rows = collect($r['items'])->keyBy(fn ($row) => $row['item']->name);
    $g = $rows['Nitrile gloves (M)'];

    expect($g['opening'])->toBe(20.0)
        ->and($g['received'])->toBe(10.0)
        ->and($g['used'])->toBe(6.0)
        ->and($g['on_visits'])->toBe(2.0)
        ->and($g['adjusted'])->toBe(-1.0)
        ->and($g['closing'])->toBe(23.0)
        ->and($g['opening'] + $g['received'] - $g['used'] + $g['adjusted'] - $g['expired'])->toBe($g['closing'])
        // FEFO with no expiry takes the oldest batch first: 13 left at 450, 10 at 500.
        ->and($g['value'])->toBe('10850.00')
        ->and($rows['Lidocaine 2% cartridge']['opening'])->toBe(0.0)
        ->and($rows['Lidocaine 2% cartridge']['expired_now'])->toBe(30.0)
        ->and($r['totals']['expired_now_items'])->toBe(1)
        ->and($r['totals']['value'])->toBe('11900.00');
});

it('counts write-offs and starts the next period where the last one ended', function () {
    app(StockMovements::class)->expire(StockBatch::where('inventory_item_id', $this->lido->id)->sole());

    $r = app(StockReport::class)->between(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'), 'anaesthetic');

    expect($r['items'])->toHaveCount(1)
        ->and($r['items'][0]['opening'])->toBe(30.0)
        ->and($r['items'][0]['expired'])->toBe(30.0)
        ->and($r['items'][0]['closing'])->toBe(0.0)
        ->and($r['totals']['value'])->toBe('0.00');
});

describe('the page', function () {
    it('shows the report to whoever may see stock', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('reports.stock', ['from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()
            ->assertSee('Nitrile gloves (M)')->assertSee('2 on visits')->assertSee('30 expired')->assertSee('11,900');
    });

    it('is closed to the receptionist', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());

        $this->get(route('reports.stock'))->assertForbidden();
    });
});
