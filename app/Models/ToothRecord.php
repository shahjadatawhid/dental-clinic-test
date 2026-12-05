<?php

namespace App\Models;

use App\Enums\ToothCondition;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One finding on one tooth (dental chart). The latest valid finding per tooth is its
 * current state; voided findings are kept but ignored.
 *
 * @property int $id
 * @property int $patient_id
 * @property string $tooth_number
 * @property ToothCondition $condition
 * @property string|null $surfaces
 * @property string|null $notes
 * @property int|null $visit_id
 * @property Carbon $recorded_on
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property int|null $created_by
 * @property-read Patient $patient
 * @property-read Visit|null $visit
 * @property-read User|null $creator
 */
class ToothRecord extends Model
{
    use Auditable, HasUserstamps;

    protected $fillable = ['patient_id', 'tooth_number', 'condition', 'surfaces', 'notes', 'visit_id', 'recorded_on'];

    protected function casts(): array
    {
        return [
            'condition' => ToothCondition::class,
            'recorded_on' => 'date',
            'voided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Visit, $this> */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeValid(Builder $query): void
    {
        $query->whereNull('voided_at');
    }
}
