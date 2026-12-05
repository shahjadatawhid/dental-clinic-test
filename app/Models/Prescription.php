<?php

namespace App\Models;

use App\Enums\PrescriptionStatus;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Database\Factories\PrescriptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A prescription written in a visit (M06). Changed only through the M06 actions.
 *
 * @property int $id
 * @property string|null $prescription_no
 * @property int $patient_id
 * @property int $visit_id
 * @property int $doctor_id
 * @property PrescriptionStatus $status
 * @property Carbon|null $issued_at
 * @property int|null $replaces_id
 * @property string|null $replace_reason
 * @property string|null $advice
 * @property Carbon|null $follow_up_on
 * @property bool $wants_print
 * @property Carbon|null $printed_at
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property Carbon $created_at
 * @property-read Patient $patient
 * @property-read Visit $visit
 * @property-read Doctor $doctor
 * @property-read Prescription|null $replaces
 * @property-read Prescription|null $replacement
 * @property-read Collection<int, PrescriptionItem> $items
 * @property-read Collection<int, PrescriptionShare> $shares
 * @property-read User|null $creator
 */
class Prescription extends Model
{
    /** @use HasFactory<PrescriptionFactory> */
    use Auditable, HasFactory, HasUserstamps;

    protected $fillable = ['patient_id', 'visit_id', 'doctor_id', 'advice', 'follow_up_on', 'wants_print'];

    protected $attributes = ['status' => 'draft', 'wants_print' => false];

    protected function casts(): array
    {
        return [
            'status' => PrescriptionStatus::class,
            'issued_at' => 'datetime',
            'follow_up_on' => 'date',
            'wants_print' => 'boolean',
            'printed_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return HasMany<PrescriptionItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class)->orderBy('sort')->orderBy('id');
    }

    /** The prescription this one corrected. @return BelongsTo<Prescription, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }

    /** The prescription that corrected this one. @return HasOne<Prescription, $this> */
    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }

    /** Prints and shared links, oldest first. @return HasMany<PrescriptionShare, $this> */
    public function shares(): HasMany
    {
        return $this->hasMany(PrescriptionShare::class)->orderBy('id');
    }

    public function isDraft(): bool
    {
        return $this->status === PrescriptionStatus::Draft;
    }

    /** @param  Builder<self>  $query */
    public function scopeIssued(Builder $query): void
    {
        $query->where('status', PrescriptionStatus::Issued->value);
    }

    /** Everything but drafts: what is in the patient's history. @param  Builder<self>  $query */
    public function scopeInHistory(Builder $query): void
    {
        $query->where('status', '!=', PrescriptionStatus::Draft->value);
    }
}
