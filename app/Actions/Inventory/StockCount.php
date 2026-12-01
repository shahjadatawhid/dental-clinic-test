<?php

namespace App\Actions\Inventory;

use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A stock count (M12-04; inventory.adjust): what was counted on the shelf, item by item.
 * Only differences become adjustments, all with the same reason, and all or nothing — one
 * bad count saves none. Blank counts are skipped (not counted this time).
 */
class StockCount
{
    public function __construct(private StockMovements $stock) {}

    /**
     * @param  array<int|string, string|null>  $counted  item id => counted quantity
     * @return list<array{item: InventoryItem, from: string, to: string}> the items that changed
     */
    public function apply(array $counted, ?string $reason): array
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('inventory.adjust')) {
            throw new AuthorizationException;
        }
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => __('Say what this count was, e.g. "Monthly count, store room".')]);
        }

        $wanted = [];
        foreach ($counted as $id => $raw) {
            $v = str_replace(',', '', trim((string) $raw));
            if ($v === '') {
                continue;
            }
            if (! is_numeric($v) || (float) $v < 0 || (float) $v > 999999) {
                throw ValidationException::withMessages(["counted.{$id}" => __('Enter what is on the shelf, e.g. 7 (0 if none).')]);
            }
            $wanted[(int) $id] = round((float) $v, 2);
        }
        if ($wanted === []) {
            throw ValidationException::withMessages(['counted' => __('Enter at least one count.')]);
        }

        return DB::transaction(function () use ($wanted, $reason) {
            $changed = [];
            foreach (InventoryItem::query()->whereIn('id', array_keys($wanted))->orderBy('id')->lockForUpdate()->get() as $item) {
                $from = (float) $item->qty_on_hand;
                $diff = round($wanted[$item->id] - $from, 2);
                if (abs($diff) < 0.005) {
                    continue;
                }
                try {
                    // Counting finds what is there, expired or not: minus takes from any batch.
                    $this->stock->adjust($item, (string) $diff, $reason);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(["counted.{$item->id}" => collect($e->errors())->flatten()->first()]);
                }
                $changed[] = ['item' => $item, 'from' => number_format($from, 2, '.', ''), 'to' => number_format($wanted[$item->id], 2, '.', '')];
            }

            return $changed;
        });
    }
}
