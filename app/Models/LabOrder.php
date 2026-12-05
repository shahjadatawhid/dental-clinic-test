<?php

namespace App\Models;

use App\Enums\LabOrderStatus;
use App\Enums\LabWorkType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Work sent to a dental lab for a patient (M11). Changed only through the M11 actions.
 *
 * @property int $id
 * @property string $order_no
 * @property int $patient_id
 * @property int $doctor_id
 * @property int|null $visit_id
 * @property int|null $treatment_id
 * @property int $lab_id
 * @property LabWorkType $work_type
 * @property string|null $tooth_numbers
 * @property string|null $shade
 * @property string|null $instructions
 * @property LabOrderStatus $status
 * @property Carbon|null $sent_on
 * @property Carbon|null $due_on
 * @property Carbon|null $received_on
 * @property Carbon|null $fitted_on
 * @property string|null $cost
 * @property string $paid_total
 * @property string $payment_status unpaid | partial | paid
 * @property int|null $remake_of_id
 * @property string|null $remake_reason
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property Carbon $created_at
 * @property-read Patient $patient
 * @property-read Doctor $doctor
 * @property-read Visit|null $visit
 * @property-read Treatment|null $treatment
 * @property-read Lab $lab
 * @property-read LabOrder|null $remakeOf
 * @property-read LabOrder|null $remake
 * @property-read User|null $creator
 */
class LabOrder extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['patient_id', 'doctor_id', 'visit_id', 'treatment_id', 'lab_id', 'work_type', 'tooth_numbers', 'shade', 'instructions', 'due_on', 'cost'];

    protected $attributes = ['status' => 'created', 'paid_total' => '0.00', 'payment_status' => 'unpaid'];

    protected function casts(): array
    {
        return [
            'work_type' => LabWorkType::class,
            'status' => LabOrderStatus::class,
            'sent_on' => 'date',
            'due_on' => 'date',
            'received_on' => 'date',
            'fitted_on' => 'date',
            'cost' => 'decimal:2',
            'paid_total' => 'decimal:2',
            'cancelled_at' => 'datetime',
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

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /** @return BelongsTo<Treatment, $this> */
    public function treatment(): BelongsTo
    {
        return $this->belongsTo(Treatment::class);
    }

    /** @return BelongsTo<Lab, $this> */
    public function lab(): BelongsTo
    {
        return $this->belongsTo(Lab::class);
    }

    /** The order this one redoes. @return BelongsTo<LabOrder, $this> */
    public function remakeOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'remake_of_id');
    }

    /** @return HasOne<LabOrder, $this> */
    public function remake(): HasOne
    {
        return $this->hasOne(self::class, 'remake_of_id');
    }

    /** At the lab past its due date. */
    public function isOverdue(?Carbon $today = null): bool
    {
        return $this->status === LabOrderStatus::Sent && $this->due_on !== null && $this->due_on->lt($today ?? today());
    }

    /** @param  Builder<self>  $query */
    public function scopeOverdue(Builder $query): void
    {
        $query->where('status', LabOrderStatus::Sent->value)->whereNotNull('due_on')->whereDate('due_on', '<', today()->toDateString());
    }
}
