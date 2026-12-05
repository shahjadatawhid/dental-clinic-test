<?php

namespace App\Models;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Carbon\CarbonInterface;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A booked time with a doctor (and usually a chair). ends_at is exclusive.
 * Book, move and cancel through the M04 actions so the double-booking guard and the
 * status rules (AppointmentStatus::next()) are applied; never delete.
 *
 * @property int $id
 * @property int|null $patient_id
 * @property string|null $requested_name
 * @property string|null $requested_phone
 * @property int $doctor_id
 * @property int|null $chair_id
 * @property int $appointment_type_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property AppointmentStatus $status
 * @property AppointmentSource $source
 * @property string|null $reason
 * @property Carbon|null $checked_in_at
 * @property int|null $queue_no
 * @property Carbon|null $queue_date
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancelled_reason
 * @property int|null $created_by
 * @property-read Patient|null $patient
 * @property-read Doctor $doctor
 * @property-read Chair|null $chair
 * @property-read AppointmentType $type
 */
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use Auditable, HasFactory, HasUserstamps;

    /** Status, queue and timestamps are changed by the M04 actions only. */
    protected $fillable = [
        'patient_id', 'requested_name', 'requested_phone', 'doctor_id', 'chair_id',
        'appointment_type_id', 'starts_at', 'ends_at', 'source', 'reason',
    ];

    protected $attributes = [
        'status' => 'confirmed',
        'source' => 'phone',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'status' => AppointmentStatus::class,
            'source' => AppointmentSource::class,
            'checked_in_at' => 'datetime',
            'queue_no' => 'integer',
            'queue_date' => 'date',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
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

    /** @return BelongsTo<Chair, $this> */
    public function chair(): BelongsTo
    {
        return $this->belongsTo(Chair::class);
    }

    /** @return HasOne<Visit, $this> the clinical visit opened for this appointment (M05) */
    public function visit(): HasOne
    {
        return $this->hasOne(Visit::class);
    }

    /** @return BelongsTo<AppointmentType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(AppointmentType::class, 'appointment_type_id');
    }

    /**
     * Appointments that still hold their time (not cancelled / no-show).
     *
     * @param  Builder<self>  $query
     */
    public function scopeHoldingSlot(Builder $query): void
    {
        $query->whereIn('status', AppointmentStatus::slotHoldingValues());
    }

    /**
     * Appointments that overlap [from, to). Touching ends (10:00–10:30, 10:30–11:00) don't.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOverlapping(Builder $query, CarbonInterface $from, CarbonInterface $to): void
    {
        $query->where('starts_at', '<', $to)->where('ends_at', '>', $from);
    }

    /** @param  Builder<self>  $query */
    public function scopeOnDate(Builder $query, CarbonInterface $day): void
    {
        $query->where('starts_at', '>=', $day->copy()->startOfDay())
            ->where('starts_at', '<', $day->copy()->addDay()->startOfDay());
    }

    /** Who the appointment is for: the patient, or the name taken on the phone. */
    public function displayName(): string
    {
        return $this->patient->full_name ?? $this->requested_name ?? __('Unknown');
    }

    public function minutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }
}
