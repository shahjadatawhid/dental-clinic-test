<?php

namespace App\Models;

use App\Enums\TreatmentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\TreatmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A procedure done in a visit, at a price. Voided (with a reason) instead of deleted.
 *
 * @property int $id
 * @property int $visit_id
 * @property int $patient_id
 * @property int $doctor_id
 * @property int $procedure_id
 * @property string|null $tooth_number FDI, e.g. "36"
 * @property string|null $surface e.g. "MO"
 * @property string|null $notes
 * @property string $catalog_price
 * @property string $price
 * @property TreatmentStatus $status
 * @property string|null $void_reason
 * @property Carbon|null $voided_at
 * @property-read Visit $visit
 * @property-read Patient $patient
 * @property-read Doctor $doctor
 * @property-read Procedure $procedure
 * @property int|null $treatment_plan_item_id
 * @property-read TreatmentPlanItem|null $planItem
 */
class Treatment extends Model
{
    /** @use HasFactory<TreatmentFactory> */
    use Auditable, HasFactory, HasUserstamps;

    /** Status and voiding are changed by the M05 actions only. */
    protected $fillable = ['visit_id', 'patient_id', 'doctor_id', 'procedure_id', 'tooth_number', 'surface', 'notes', 'catalog_price', 'price'];

    protected $attributes = ['status' => 'done'];

    protected function casts(): array
    {
        return [
            'catalog_price' => 'decimal:2',
            'price' => 'decimal:2',
            'status' => TreatmentStatus::class,
            'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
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

    /** @return BelongsTo<Procedure, $this> */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(Procedure::class);
    }

    /** The treatment plan item this treatment carried out (M05-12). @return BelongsTo<TreatmentPlanItem, $this> */
    public function planItem(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlanItem::class, 'treatment_plan_item_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeDone(Builder $query): void
    {
        $query->where('status', TreatmentStatus::Done->value);
    }

    /** Charged a different price than the catalog (needs a reason, audited). */
    public function isPriceOverridden(): bool
    {
        return $this->price !== $this->catalog_price;
    }

    /** "Root canal (back tooth) · 36 MO" */
    public function describe(): string
    {
        return collect([$this->procedure->name, trim(($this->tooth_number ?? '').' '.($this->surface ?? ''))])
            ->filter()->implode(' · ');
    }
}
