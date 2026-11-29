<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\AlertType;
use App\Enums\InfoSource;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A safety alert on a patient (allergy, condition, medication…). Active until resolved
 * with a reason; never deleted.
 *
 * @property int $id
 * @property int $patient_id
 * @property AlertType $type
 * @property string $title
 * @property AlertSeverity $severity
 * @property string|null $notes
 * @property InfoSource $source
 * @property Carbon $recorded_on
 * @property Carbon|null $resolved_at
 * @property int|null $resolved_by
 * @property string|null $resolve_reason
 * @property int|null $created_by
 * @property-read Patient $patient
 * @property-read User|null $creator
 * @property-read User|null $resolver
 */
class PatientAlert extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['patient_id', 'type', 'title', 'severity', 'notes', 'source', 'recorded_on'];

    protected function casts(): array
    {
        return [
            'type' => AlertType::class,
            'severity' => AlertSeverity::class,
            'source' => InfoSource::class,
            'recorded_on' => 'date',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** @param  Builder<self>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('resolved_at');
    }

    public function isActive(): bool
    {
        return $this->resolved_at === null;
    }
}
