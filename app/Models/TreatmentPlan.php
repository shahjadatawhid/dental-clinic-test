<?php

namespace App\Models;

use App\Enums\PlanItemStatus;
use App\Enums\TreatmentPlanStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A proposed course of treatment with a price estimate (M05-11).
 *
 * @property int $id
 * @property int $patient_id
 * @property int $doctor_id
 * @property string $title
 * @property string|null $notes
 * @property TreatmentPlanStatus $status
 * @property string $estimated_total
 * @property Carbon|null $decided_at
 * @property int|null $decided_by
 * @property string|null $decision_note
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 * @property-read Patient $patient
 * @property-read Doctor $doctor
 * @property-read User|null $decider
 * @property-read User|null $creator
 * @property-read Collection<int, TreatmentPlanItem> $items
 */
class TreatmentPlan extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['patient_id', 'doctor_id', 'title', 'notes'];

    protected $attributes = ['status' => 'proposed', 'estimated_total' => '0.00'];

    protected function casts(): array
    {
        return [
            'status' => TreatmentPlanStatus::class,
            'estimated_total' => 'decimal:2',
            'decided_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return HasMany<TreatmentPlanItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(TreatmentPlanItem::class)->orderBy('sequence')->orderBy('id');
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [TreatmentPlanStatus::Proposed->value, TreatmentPlanStatus::Accepted->value, TreatmentPlanStatus::InProgress->value]);
    }

    /**
     * Items done / items still counted, and the estimate of the work done.
     *
     * @return array{done: int, total: int, percent: int, done_amount: string}
     */
    public function progress(): array
    {
        $counted = $this->items->where('status', '!=', PlanItemStatus::Cancelled);
        $done = $counted->where('status', PlanItemStatus::Done);
        $total = $counted->count();

        return [
            'done' => $done->count(),
            'total' => $total,
            'percent' => $total === 0 ? 0 : intdiv($done->count() * 100, $total),
            'done_amount' => Money::add('0', ...$done->pluck('estimated_price')->map(fn ($p) => (string) $p)->all()),
        ];
    }
}
