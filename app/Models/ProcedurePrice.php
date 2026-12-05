<?php

namespace App\Models;

use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One price of a procedure from a date on. Rows are only added, never changed.
 *
 * @property int $id
 * @property int $procedure_id
 * @property string $price
 * @property Carbon $effective_from
 * @property string|null $reason
 * @property int|null $created_by
 * @property-read User|null $creator
 */
class ProcedurePrice extends Model
{
    use HasUserstamps;

    protected $table = 'procedure_price_history';

    protected $fillable = ['procedure_id', 'price', 'effective_from', 'reason'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'effective_from' => 'date'];
    }

    /** @return BelongsTo<Procedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }
}
