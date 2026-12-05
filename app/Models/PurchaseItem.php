<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a purchase (M12-03) and the batch it was received into.
 *
 * @property int $id
 * @property int $purchase_id
 * @property int $inventory_item_id
 * @property int|null $stock_batch_id
 * @property string $qty
 * @property string $unit_cost
 * @property string $line_total
 * @property string|null $batch_no
 * @property Carbon|null $expiry_on
 * @property-read Purchase $purchase
 * @property-read InventoryItem $item
 * @property-read StockBatch|null $batch
 */
class PurchaseItem extends Model
{
    protected $fillable = ['purchase_id', 'inventory_item_id', 'stock_batch_id', 'qty', 'unit_cost', 'line_total', 'batch_no', 'expiry_on'];

    protected function casts(): array
    {
        return ['qty' => 'decimal:2', 'unit_cost' => 'decimal:2', 'line_total' => 'decimal:2', 'expiry_on' => 'date'];
    }

    /** @return BelongsTo<Purchase, $this> */
    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }
}
