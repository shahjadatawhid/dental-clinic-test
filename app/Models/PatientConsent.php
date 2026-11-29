<?php

namespace App\Models;

use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A consent the patient or their guardian gave (M03-10).
 *
 * @property int $id
 * @property int $patient_id
 * @property ConsentType $type
 * @property string|null $details
 * @property Carbon $given_on
 * @property string $given_by_name
 * @property string|null $given_by_relation
 * @property ConsentMethod $method
 * @property int|null $patient_file_id
 * @property int|null $treatment_plan_id
 * @property Carbon|null $withdrawn_on
 * @property string|null $withdraw_reason
 * @property-read Patient $patient
 * @property-read PatientFile|null $document
 * @property-read TreatmentPlan|null $plan
 * @property-read User|null $creator
 */
class PatientConsent extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['patient_id', 'type', 'details', 'given_on', 'given_by_name', 'given_by_relation', 'method', 'treatment_plan_id'];

    protected function casts(): array
    {
        return [
            'type' => ConsentType::class,
            'method' => ConsentMethod::class,
            'given_on' => 'date',
            'withdrawn_on' => 'date',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<PatientFile, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(PatientFile::class, 'patient_file_id');
    }

    /** @return BelongsTo<TreatmentPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlan::class, 'treatment_plan_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeInForce(Builder $query): void
    {
        $query->whereNull('withdrawn_on');
    }

    /** "Mother (Rehana Akter)" or the patient's own name. */
    public function givenBy(): string
    {
        return $this->given_by_relation === null
            ? $this->given_by_name
            : __(ucfirst($this->given_by_relation)).' ('.$this->given_by_name.')';
    }
}
