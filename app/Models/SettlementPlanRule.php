<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One rule of a settlement plan (M10-02): a percentage (the plan's default, or an override
 * for a category or a procedure), or a fixed amount per visit, per procedure or per period.
 * Saved with its plan version and never changed afterwards.
 *
 * @property int $id
 * @property int $settlement_plan_id
 * @property string $type percent|per_visit|per_procedure|per_period
 * @property string|null $category
 * @property int|null $procedure_id
 * @property string|null $rate
 * @property string|null $amount
 * @property string|null $per week|month
 * @property-read Procedure|null $procedure
 */
class SettlementPlanRule extends Model
{
    public const TYPES = ['percent', 'per_visit', 'per_procedure', 'per_period'];

    protected $fillable = ['type', 'category', 'procedure_id', 'rate', 'amount', 'per'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:2', 'amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Procedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }
}
