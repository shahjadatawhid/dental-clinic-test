<?php

/*
 * Helper for tests/Concurrency: one person taking stock for use, starting at <go-at>.
 * Prints the item's balance after, or exits 1 when the stock is not enough.
 *
 *   php tests/Support/stock-use-worker.php <user_id> <item_id> <qty> <go-at>
 */

use App\Actions\Inventory\StockMovements;
use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $userId, $itemId, $qty, $goAt] = $argv;

Auth::setUser(User::findOrFail((int) $userId));
DB::connection()->getPdo();
while (microtime(true) < (float) $goAt) {
    usleep(500);
}

try {
    $moves = $app->make(StockMovements::class)->use(InventoryItem::findOrFail((int) $itemId), $qty, 'concurrency test');
    echo end($moves)->balance_after, PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(1);
}
