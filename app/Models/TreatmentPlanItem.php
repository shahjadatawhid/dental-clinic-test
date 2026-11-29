<?php

namespace App\Models;

use App\Enums\PlanItemStatus;
use App\Enums\TreatmentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * One step of a treatment plan: a procedure, maybe on a tooth, with its estimate.
 *
 * @property int $id
 * @property int $treatment_plan_id
 * @property int $procedure_id
 * @property string|null $tooth_number
 * @property string|null $surface
 * @property string|null $notes
 * @property string $estimated_price
 * @property int $sequence
 * @property PlanItemStatus $status
 * @property Carbon|null $completed_at
 * @property string|null $cancel_reason
 * @property-read TreatmentPlan $plan
 * @property-read Procedure $procedure
 * @property-read Treatment|null $treatment
 */
class TreatmentPlanItem extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['treatment_plan_id', 'procedure_id', 'tooth_number', 'surface', 'notes', 'estimated_price', 'sequence'];

    protected $attributes = ['status' => 'planned'];

    protected function casts(): array
    {
        return [
            'status' => PlanItemStatus::class,
            'estimated_price' => 'decimal:2',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TreatmentPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlan::class, 'treatment_plan_id');
    }

    /** @return BelongsTo<Procedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }

    /** The treatment (not removed) that carried this item out. @return HasOne<Treatment, $this> */
    public function treatment(): HasOne
    {
        return $this->hasOne(Treatment::class)->where('status', TreatmentStatus::Done->value)->latest('id');
    }

    /** "Root canal treatment · 36 MO" */
    public function describe(): string
    {
        return collect([$this->procedure->name, trim(($this->tooth_number ?? '').' '.($this->surface ?? ''))])
            ->filter()->implode(' · ');
    }
}
