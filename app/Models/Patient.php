<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A patient. Register through App\Actions\Patients\RegisterPatient so the patient code
 * is assigned correctly; never delete (deactivate or merge instead).
 *
 * @property int $id
 * @property string $patient_code
 * @property string|null $legacy_code
 * @property Carbon $registered_on
 * @property string $full_name
 * @property string|null $gender
 * @property Carbon|null $date_of_birth
 * @property int|null $age_years
 * @property Carbon|null $age_recorded_on
 * @property string|null $phone
 * @property string|null $alt_phone
 * @property string|null $email
 * @property string|null $address
 * @property string|null $occupation
 * @property string $preferred_language
 * @property string|null $emergency_contact_name
 * @property string|null $emergency_contact_phone
 * @property string|null $guardian_name
 * @property string|null $guardian_relation
 * @property string|null $referred_by
 * @property string|null $notes
 * @property bool $is_active
 * @property int|null $merged_into_id
 * @property-read Patient|null $mergedInto
 */
class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use Auditable, HasFactory, HasUserstamps;

    /** patient_code, registered_on and merged_into_id are set by actions only. */
    protected $fillable = [
        'legacy_code', 'full_name', 'gender', 'date_of_birth', 'age_years', 'age_recorded_on',
        'phone', 'alt_phone', 'email', 'address', 'occupation', 'preferred_language',
        'emergency_contact_name', 'emergency_contact_phone', 'guardian_name', 'guardian_relation',
        'referred_by', 'notes', 'is_active',
    ];

    /** Who may bring a child or sign for them. */
    public const GUARDIAN_RELATIONS = ['mother', 'father', 'grandparent', 'sibling', 'spouse', 'other'];

    /** Below this age the form asks for a parent or guardian. */
    public const ADULT_AGE = 18;

    protected $attributes = [
        'is_active' => true,
        'preferred_language' => 'bn',
    ];

    protected function casts(): array
    {
        return [
            'registered_on' => 'date',
            'date_of_birth' => 'date',
            'age_recorded_on' => 'date',
            'age_years' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'merged_into_id');
    }

    /** @return HasMany<Appointment, $this> */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /** @return HasMany<Visit, $this> */
    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    /** @return HasMany<Treatment, $this> */
    public function treatments(): HasMany
    {
        return $this->hasMany(Treatment::class);
    }

    /** @return HasMany<PatientAlert, $this> */
    public function alerts(): HasMany
    {
        return $this->hasMany(PatientAlert::class);
    }

    /** @return HasMany<PatientAlert, $this> unresolved alerts (eager-load on lists: patient.activeAlerts) */
    public function activeAlerts(): HasMany
    {
        return $this->hasMany(PatientAlert::class)->whereNull('resolved_at');
    }

    /** @return HasMany<MedicalHistoryEntry, $this> */
    public function medicalHistory(): HasMany
    {
        return $this->hasMany(MedicalHistoryEntry::class);
    }

    /** @return HasMany<ToothRecord, $this> */
    public function toothRecords(): HasMany
    {
        return $this->hasMany(ToothRecord::class);
    }

    /** @return HasMany<LabOrder, $this> */
    public function labOrders(): HasMany
    {
        return $this->hasMany(LabOrder::class);
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** @return HasMany<OpeningBalance, $this> */
    public function openingBalances(): HasMany
    {
        return $this->hasMany(OpeningBalance::class);
    }

    /** @return HasMany<Prescription, $this> */
    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class);
    }

    /** @return HasMany<PatientConsent, $this> */
    public function consents(): HasMany
    {
        return $this->hasMany(PatientConsent::class);
    }

    /** @return HasMany<PatientFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(PatientFile::class);
    }

    /** @return HasMany<TreatmentPlan, $this> */
    public function treatmentPlans(): HasMany
    {
        return $this->hasMany(TreatmentPlan::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** @return HasMany<Receipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    /**
     * Age today: from date of birth, or from the age given at registration plus the
     * years since. Null if neither is known.
     */
    public function age(?Carbon $on = null): ?int
    {
        $on ??= today();

        if ($this->date_of_birth !== null) {
            return (int) $this->date_of_birth->diffInYears($on);
        }

        if ($this->age_years !== null) {
            $since = $this->age_recorded_on ?? $this->registered_on;

            return $this->age_years + (int) $since->diffInYears($on);
        }

        return null;
    }

    /** "Nusrat Jahan · F · 34y" for headers and pickers. */
    public function summary(): string
    {
        $gender = match ($this->gender) {
            'female' => 'F',
            'male' => 'M',
            'other' => 'O',
            default => null,
        };
        $age = $this->age();

        return collect([$this->full_name, $gender, $age !== null ? "{$age}y" : null])->filter()->implode(' · ');
    }

    /** "Nusrat Jahan (Mother)", or null when no guardian is recorded. */
    public function guardianLabel(): ?string
    {
        if ($this->guardian_name === null) {
            return null;
        }

        return $this->guardian_relation
            ? $this->guardian_name.' ('.__(ucfirst($this->guardian_relation)).')'
            : $this->guardian_name;
    }

    /**
     * Records that can be used: active and not merged away.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true)->whereNull('merged_into_id');
    }
}
