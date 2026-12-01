<?php

namespace App\Models;

use App\Enums\InventoryCategory;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A supply the clinic keeps (M12). Stock changes only through stock movements (M12-02).
 *
 * @property int $id
 * @property string|null $sku
 * @property string $name
 * @property InventoryCategory $category
 * @property string $unit
 * @property string $reorder_level
 * @property bool $track_expiry
 * @property string $qty_on_hand
 * @property string|null $notes
 * @property bool $is_active
 */
class InventoryItem extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['sku', 'name', 'category', 'unit', 'reorder_level', 'track_expiry', 'notes', 'is_active'];

    protected $attributes = ['is_active' => true, 'track_expiry' => false, 'qty_on_hand' => '0.00', 'reorder_level' => '0.00'];

    protected function casts(): array
    {
        return [
            'category' => InventoryCategory::class,
            'reorder_level' => 'decimal:2',
            'qty_on_hand' => 'decimal:2',
            'track_expiry' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<StockBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class)->orderByRaw('expiry_on is null')->orderBy('expiry_on')->orderBy('id');
    }

    /** @return HasMany<StockMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class)->orderByDesc('moved_at')->orderByDesc('id');
    }

    /** At or under the reorder level (and a level is set). */
    public function isLow(): bool
    {
        return (float) $this->reorder_level > 0 && (float) $this->qty_on_hand <= (float) $this->reorder_level;
    }

    /** "12 box" / "2.5 ml" */
    public function qty(string|float|null $qty = null): string
    {
        $n = (float) ($qty ?? $this->qty_on_hand);

        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.').' '.$this->unit;
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** @param  Builder<self>  $query */
    public function scopeLow(Builder $query): void
    {
        $query->where('reorder_level', '>', 0)->whereColumn('qty_on_hand', '<=', 'reorder_level');
    }
}
