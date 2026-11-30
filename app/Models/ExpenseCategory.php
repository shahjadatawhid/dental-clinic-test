<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What money is spent on (M08). Two levels at most.
 *
 * @property int $id
 * @property string $name
 * @property int|null $parent_id
 * @property string|null $code
 * @property bool $is_active
 * @property int $sort_order
 * @property-read ExpenseCategory|null $parent
 * @property-read Collection<int, ExpenseCategory> $children
 */
class ExpenseCategory extends Model
{
    use Auditable, HasUserstamps;

    /** Categories other modules file vouchers under; their code never changes. */
    public const REFUND = 'refund';

    public const SETTLEMENT = 'settlement';

    public const LAB = 'lab';

    public const PURCHASE = 'purchase';

    protected $fillable = ['name', 'parent_id', 'is_active', 'sort_order'];

    protected $attributes = ['is_active' => true, 'sort_order' => 0];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /** @return BelongsTo<ExpenseCategory, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<ExpenseCategory, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('name');
    }

    /** "Utilities › Electricity" */
    public function fullName(): string
    {
        return $this->parent ? $this->parent->name.' › '.$this->name : $this->name;
    }

    public static function forCode(string $code): ?self
    {
        return self::query()->where('code', $code)->first();
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
