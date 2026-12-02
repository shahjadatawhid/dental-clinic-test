<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One line of a settlement statement (M10-04): income, a cost, part of the doctor's share,
 * or an adjustment made by hand. Calculated lines are replaced when a draft is
 * recalculated; adjustments stay.
 *
 * @property int $id
 * @property int $settlement_id
 * @property string $section income|deduction|share|adjustment
 * @property string $kind
 * @property string|null $bearer
 * @property string|null $source_type
 * @property int|null $source_id
 * @property Carbon $occurred_on
 * @property string $description
 * @property string|null $base
 * @property string|null $rate
 * @property string $amount
 * @property int|null $settlement_plan_id
 * @property int|null $created_by
 */
class SettlementLine extends Model
{
    protected $fillable = ['section', 'kind', 'bearer', 'source_type', 'source_id', 'occurred_on', 'description', 'base', 'rate', 'amount', 'settlement_plan_id', 'created_by'];

    protected function casts(): array
    {
        return ['occurred_on' => 'date', 'base' => 'decimal:2', 'rate' => 'decimal:2', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Settlement, $this> */
    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }

    /** @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
