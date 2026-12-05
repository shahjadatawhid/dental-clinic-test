<?php

namespace App\Models;

use App\Enums\ProcedureCategory;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Carbon\CarbonInterface;
use Database\Factories\ProcedureFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A treatment the clinic offers, with its current price. Change prices through
 * SaveProcedure so the history is kept; never delete (deactivate).
 *
 * @property int $id
 * @property string $code
 * @property string $name
 * @property ProcedureCategory $category
 * @property string $default_price decimal string, BDT
 * @property bool $is_tooth_specific
 * @property bool $is_settlement_eligible
 * @property bool $is_active
 * @property string|null $notes
 */
class Procedure extends Model
{
    /** @use HasFactory<ProcedureFactory> */
    use Auditable, HasFactory, HasUserstamps;

    protected $fillable = ['code', 'name', 'category', 'default_price', 'is_tooth_specific', 'is_settlement_eligible', 'is_active', 'notes'];

    protected $attributes = ['is_tooth_specific' => false, 'is_settlement_eligible' => true, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'category' => ProcedureCategory::class,
            'default_price' => 'decimal:2',
            'is_tooth_specific' => 'boolean',
            'is_settlement_eligible' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<ProcedurePrice, $this> newest first */
    public function prices(): HasMany
    {
        return $this->hasMany(ProcedurePrice::class)->orderByDesc('effective_from')->orderByDesc('id');
    }

    /** The catalog price on a date (for back-dated records); the current price if no history covers it. */
    public function priceOn(CarbonInterface $date): string
    {
        return $this->prices()->where('effective_from', '<=', $date->toDateString())->value('price')
            ?? $this->default_price;
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
