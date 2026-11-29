<?php

namespace App\Models;

use App\Enums\InfoSource;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a patient's medical history. Corrections are edits (audited); an entry
 * made by mistake is removed with a reason (kept, hidden from the normal list).
 *
 * @property int $id
 * @property int $patient_id
 * @property string $condition
 * @property string|null $details
 * @property string|null $since
 * @property bool $is_current
 * @property InfoSource $source
 * @property Carbon $recorded_on
 * @property Carbon|null $removed_at
 * @property int|null $removed_by
 * @property string|null $remove_reason
 * @property int|null $created_by
 * @property-read Patient $patient
 * @property-read User|null $creator
 */
class MedicalHistoryEntry extends Model
{
    use Auditable, HasUserstamps;

    protected $table = 'patient_medical_history';

    protected $fillable = ['patient_id', 'condition', 'details', 'since', 'is_current', 'source', 'recorded_on'];

    protected $attributes = ['is_current' => true];

    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'source' => InfoSource::class,
            'recorded_on' => 'date',
            'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeListed(Builder $query): void
    {
        $query->whereNull('removed_at');
    }
}
