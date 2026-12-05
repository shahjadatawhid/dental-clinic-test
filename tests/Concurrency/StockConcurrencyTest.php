<?php

/*
 * Two people take 6 boxes each from the same 10 at the same moment: one gets them, the
 * other is told only 4 are left — stock never goes below zero. No RefreshDatabase (see
 * DoubleBookingTest): the test removes what it made.
 */

use App\Actions\Inventory\SaveItem;
use App\Actions\Inventory\StockMovements;
use App\Enums\RoleName;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->artisan('migrate')->assertSuccessful();
    $this->artisan('app:sync-permissions')->assertSuccessful();
    $this->activityBefore = (int) Activity::max('id');

    $this->user = User::factory()->withRole(RoleName::InventoryStaff)->create();
    $this->actingAs($this->user);
    $this->item = app(SaveItem::class)->handle(null, ['name' => 'Concurrency gloves '.uniqid(), 'category' => 'ppe', 'unit' => 'box']);
    app(StockMovements::class)->receive($this->item, ['qty' => '10']);
});

afterEach(function () {
    StockMovement::where('inventory_item_id', $this->item->id)->delete();
    StockBatch::where('inventory_item_id', $this->item->id)->delete();
    InventoryItem::whereKey($this->item->id)->delete();
    $this->user->roles()->detach();
    $this->user->delete();
    Activity::where('id', '>', $this->activityBefore)->delete();
});

it('never lets stock go below zero when two people take the last boxes at once', function () {
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => config('database.default'),
        'DB_DATABASE' => config('database.connections.'.config('database.default').'.database'),
    ];
    $goAt = (string) (microtime(true) + 3);

    $results = Process::pool(function (Pool $pool) use ($env, $goAt) {
        foreach (range(1, 2) as $i) {
            $pool->path(base_path())->env($env)->timeout(120)
                ->command([PHP_BINARY, 'tests/Support/stock-use-worker.php', (string) $this->user->id, (string) $this->item->id, '6', $goAt]);
        }
    })->start()->wait();

    $ok = collect($results->collect())->filter(fn ($r) => $r->successful());
    $failed = collect($results->collect())->reject(fn ($r) => $r->successful());

    expect($ok)->toHaveCount(1)
        ->and(trim($ok->first()->output()))->toBe('4.00')
        ->and($failed->first()->errorOutput())->toContain('Only 4 box left')
        ->and($this->item->fresh()->qty_on_hand)->toBe('4.00')
        ->and(StockBatch::where('inventory_item_id', $this->item->id)->sum('qty_on_hand'))->toEqual(4)
        ->and(StockMovement::where('inventory_item_id', $this->item->id)->count())->toBe(2);
})->group('concurrency');
