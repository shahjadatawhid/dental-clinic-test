<?php

namespace App\Models;

use App\Enums\BillingStatus;
use App\Enums\TreatmentStatus;
use App\Enums\VisitStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\VisitFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A clinical visit. Notes are clinical data: shown only with visits.view; every change
 * is in the (restricted) audit log. Never deleted.
 *
 * @property int $id
 * @property int $patient_id
 * @property int|null $appointment_id
 * @property int $doctor_id
 * @property Carbon $visit_date
 * @property string|null $chief_complaint
 * @property string|null $examination
 * @property string|null $diagnosis
 * @property string|null $notes
 * @property VisitStatus $status
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property BillingStatus|null $billing_status
 * @property int|null $created_by
 * @property-read Patient $patient
 * @property-read Appointment|null $appointment
 * @property-read Doctor $doctor
 */
class Visit extends Model
{
    /** @use HasFactory<VisitFactory> */
    use Auditable, HasFactory, HasUserstamps;

    /** Status and closing are changed by the M05 actions only. */
    protected $fillable = ['patient_id', 'appointment_id', 'doctor_id', 'visit_date', 'chief_complaint', 'examination', 'diagnosis', 'notes'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return [
            'visit_date' => 'date',
            'status' => VisitStatus::class,
            'closed_at' => 'datetime',
            'billing_status' => BillingStatus::class,
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return HasMany<Treatment, $this> all, including voided */
    public function treatments(): HasMany
    {
        return $this->hasMany(Treatment::class);
    }

    /** @return HasMany<Prescription, $this> drafts, issued, cancelled and replaced */
    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class);
    }

    /** @return HasMany<Treatment, $this> what counts (not voided) */
    public function doneTreatments(): HasMany
    {
        return $this->hasMany(Treatment::class)->where('status', TreatmentStatus::Done->value);
    }

    /**
     * Closed visits waiting for reception to make the bill (M07).
     *
     * @param  Builder<self>  $query
     */
    public function scopeReadyForBilling(Builder $query): void
    {
        $query->where('billing_status', BillingStatus::Ready->value);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function isOpen(): bool
    {
        return $this->status === VisitStatus::Open;
    }
}
