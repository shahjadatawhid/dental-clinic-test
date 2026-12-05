<?php

namespace App\Models;

use App\Enums\TimeOfDay;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\WaitlistEntryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Someone waiting for an appointment within a date range (optionally a doctor and a
 * time of day). Closed by booking (status booked + appointment_id) or removing.
 *
 * @property int $id
 * @property int|null $patient_id
 * @property string|null $requested_name
 * @property string|null $requested_phone
 * @property int|null $doctor_id
 * @property int $appointment_type_id
 * @property Carbon $preferred_from
 * @property Carbon $preferred_to
 * @property TimeOfDay $preferred_time
 * @property string|null $notes
 * @property string $status
 * @property int|null $appointment_id
 * @property string|null $removed_reason
 * @property Carbon|null $closed_at
 * @property-read Patient|null $patient
 * @property-read Doctor|null $doctor
 * @property-read AppointmentType $type
 * @property-read Appointment|null $appointment
 */
class WaitlistEntry extends Model
{
    /** @use HasFactory<WaitlistEntryFactory> */
    use Auditable, HasFactory, HasUserstamps;

    public const WAITING = 'waiting';

    public const BOOKED = 'booked';

    public const REMOVED = 'removed';

    protected $fillable = [
        'patient_id', 'requested_name', 'requested_phone', 'doctor_id', 'appointment_type_id',
        'preferred_from', 'preferred_to', 'preferred_time', 'notes',
    ];

    protected $attributes = ['status' => self::WAITING, 'preferred_time' => 'any'];

    protected function casts(): array
    {
        return [
            'preferred_from' => 'date',
            'preferred_to' => 'date',
            'preferred_time' => TimeOfDay::class,
            'closed_at' => 'datetime',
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

    /** @return BelongsTo<AppointmentType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(AppointmentType::class, 'appointment_type_id');
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeWaiting(Builder $query): void
    {
        $query->where('status', self::WAITING);
    }

    public function displayName(): string
    {
        return $this->patient->full_name ?? $this->requested_name ?? __('Unknown');
    }

    public function isExpired(): bool
    {
        return $this->preferred_to->lt(today());
    }
}
