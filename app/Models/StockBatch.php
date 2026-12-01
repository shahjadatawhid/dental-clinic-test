<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One delivery of an item (M12): batch no., expiry, what is left of it.
 *
 * @property int $id
 * @property int $inventory_item_id
 * @property string|null $batch_no
 * @property Carbon|null $expiry_on
 * @property Carbon $received_on
 * @property string|null $unit_cost
 * @property string $qty_on_hand
 * @property-read InventoryItem $item
 */
class StockBatch extends Model
{
    protected $fillable = ['inventory_item_id', 'batch_no', 'expiry_on', 'received_on', 'unit_cost'];

    protected $attributes = ['qty_on_hand' => '0.00'];

    protected function casts(): array
    {
        return ['expiry_on' => 'date', 'received_on' => 'date', 'unit_cost' => 'decimal:2', 'qty_on_hand' => 'decimal:2'];
    }

    /** @return BelongsTo<InventoryItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function isExpired(?Carbon $today = null): bool
    {
        return $this->expiry_on !== null && $this->expiry_on->lt($today ?? today());
    }
}
