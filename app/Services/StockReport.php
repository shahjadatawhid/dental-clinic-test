<?php

namespace App\Services;

use App\Enums\InventoryCategory;
use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Stock report (M13-11), per item for a period: opening stock (balance after the last
 * movement before the period), received, used (on visits and otherwise), adjusted (net),
 * written off as expired, returned, closing stock (balance after the last movement in the
 * period) — opening + movements = closing. Also, as of today: value on hand (batch qty ×
 * batch cost; batches without a cost are counted as unknown) and stock past its expiry.
 */
class StockReport
{
    public const MAX_DAYS = 366;

    /**
     * @return array{
     *   items: list<array{item: InventoryItem, opening: float, received: float, used: float, on_visits: float, adjusted: float, expired: float, returned: float, closing: float, value: string, uncosted: bool, expired_now: float}>,
     *   totals: array{value: string, expired_now_items: int}
     * }
     */
    public function between(CarbonInterface $from, CarbonInterface $to, ?string $category = null, ?int $itemId = null): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->addDay()->startOfDay();
        $rows = [];
        $items = InventoryItem::query()
            ->when(InventoryCategory::tryFrom((string) $category), fn ($q, $c) => $q->where('category', $c->value))
            ->when($itemId, fn ($q) => $q->whereKey($itemId))
            ->orderBy('name')->get();

        foreach ($items as $item) {
            $balanceAt = fn (CarbonInterface $before) => (float) (StockMovement::query()->where('inventory_item_id', $item->id)->where('moved_at', '<', $before)
                ->orderByDesc('moved_at')->orderByDesc('id')->value('balance_after') ?? 0);
            $moves = StockMovement::query()->where('inventory_item_id', $item->id)->where('moved_at', '>=', $start)->where('moved_at', '<', $end)->get(['type', 'qty', 'visit_id']);
            $sum = fn (StockMovementType $t) => round((float) $moves->where('type', $t)->sum(fn ($m) => (float) $m->qty), 2);

            $batches = StockBatch::query()->where('inventory_item_id', $item->id)->where('qty_on_hand', '>', 0)->get();
            $value = $batches->sum(fn (StockBatch $b) => $b->unit_cost === null ? 0 : (int) round((float) $b->qty_on_hand * Money::toPaisa((string) $b->unit_cost)));

            $row = [
                'item' => $item,
                'opening' => $balanceAt($start),
                'received' => $sum(StockMovementType::Receive),
                'used' => -$sum(StockMovementType::Use),
                'on_visits' => -round((float) $moves->where('type', StockMovementType::Use)->whereNotNull('visit_id')->sum(fn ($m) => (float) $m->qty), 2),
                'adjusted' => $sum(StockMovementType::Adjust),
                'expired' => -$sum(StockMovementType::Expire),
                'returned' => -$sum(StockMovementType::Return),
                'closing' => $balanceAt($end),
                'value' => Money::fromPaisa($value),
                'uncosted' => $batches->contains(fn (StockBatch $b) => $b->unit_cost === null),
                'expired_now' => round((float) $batches->filter(fn (StockBatch $b) => $b->isExpired())->sum(fn (StockBatch $b) => (float) $b->qty_on_hand), 2),
            ];
            if ($item->is_active || $moves->isNotEmpty() || $row['closing'] > 0) {
                $rows[] = $row;
            }
        }

        return [
            'items' => $rows,
            'totals' => [
                'value' => Money::add('0.00', ...array_column($rows, 'value')),
                'expired_now_items' => count(array_filter($rows, fn ($r) => $r['expired_now'] > 0)),
            ],
        ];
    }
}
