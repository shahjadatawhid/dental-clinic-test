<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\StockBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * What needs attention in the store (M12-05): items at or under their reorder level,
 * batches expiring within setting('inventory.expiry_warning_days'), and batches already
 * expired with stock left. Only active items, only batches that still have stock.
 */
class StockAlerts
{
    public function warningDays(): int
    {
        return max(1, (int) setting('inventory.expiry_warning_days'));
    }

    /** @return Collection<int, InventoryItem> */
    public function low(): Collection
    {
        return InventoryItem::query()->active()->low()->orderBy('name')->get();
    }

    /** @return Collection<int, StockBatch> soonest first */
    public function expiringSoon(?Carbon $today = null): Collection
    {
        $today ??= today();

        return $this->batches()->whereDate('expiry_on', '>=', $today->toDateString())
            ->whereDate('expiry_on', '<=', $today->copy()->addDays($this->warningDays())->toDateString())
            ->orderBy('expiry_on')->orderBy('id')->get();
    }

    /** @return Collection<int, StockBatch> oldest first */
    public function expired(?Carbon $today = null): Collection
    {
        return $this->batches()->whereDate('expiry_on', '<', ($today ?? today())->toDateString())
            ->orderBy('expiry_on')->orderBy('id')->get();
    }

    /** @return array{low: int, expiring: int, expired: int} */
    public function counts(?Carbon $today = null): array
    {
        return ['low' => $this->low()->count(), 'expiring' => $this->expiringSoon($today)->count(), 'expired' => $this->expired($today)->count()];
    }

    /** @return Builder<StockBatch> */
    private function batches(): Builder
    {
        return StockBatch::query()->with('item')->whereNotNull('expiry_on')->where('qty_on_hand', '>', 0)
            ->whereHas('item', fn ($q) => $q->where('is_active', true));
    }
}
