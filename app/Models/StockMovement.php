<?php

namespace App\Models;

use App\Enums\StockMovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One change in stock (M12): the record of truth, never edited or deleted.
 *
 * @property int $id
 * @property int $inventory_item_id
 * @property int|null $stock_batch_id
 * @property StockMovementType $type
 * @property string $qty
 * @property string $balance_after
 * @property string|null $reason
 * @property int|null $visit_id
 * @property int|null $purchase_id
 * @property int|null $moved_by
 * @property Carbon $moved_at
 * @property-read InventoryItem $item
 * @property-read StockBatch|null $batch
 * @property-read User|null $mover
 */
class StockMovement extends Model
{
    protected $fillable = ['inventory_item_id', 'stock_batch_id', 'type', 'qty', 'balance_after', 'reason', 'visit_id', 'purchase_id', 'moved_by', 'moved_at'];

    protected function casts(): array
    {
        return ['type' => StockMovementType::class, 'qty' => 'decimal:2', 'balance_after' => 'decimal:2', 'moved_at' => 'datetime'];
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

    /** @return BelongsTo<User, $this> */
    public function mover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moved_by');
    }
}
