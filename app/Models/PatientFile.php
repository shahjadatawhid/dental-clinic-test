<?php

namespace App\Models;

use App\Enums\FileKind;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One X-ray, photo or document of a patient (M05-14). The file is its single media item
 * in the "file" collection, on the private disk; images also get a "thumb".
 *
 * @property int $id
 * @property int $patient_id
 * @property int|null $visit_id
 * @property FileKind $kind
 * @property string|null $caption
 * @property Carbon $taken_on
 * @property string|null $tooth_number
 * @property Carbon|null $removed_at
 * @property string|null $remove_reason
 * @property-read Patient $patient
 * @property-read Visit|null $visit
 * @property-read User|null $creator
 */
class PatientFile extends Model implements HasMedia
{
    use Auditable, HasUserstamps, InteractsWithMedia;

    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    protected $fillable = ['patient_id', 'visit_id', 'kind', 'caption', 'taken_on', 'tooth_number'];

    protected function casts(): array
    {
        return [
            'kind' => FileKind::class,
            'taken_on' => 'date',
            'removed_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('file')->singleFile()->acceptsMimeTypes(self::MIMES);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->nonQueued()->fit(Fit::Max, 480, 480);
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

    /** The stored file. */
    public function stored(): ?Media
    {
        return $this->getFirstMedia('file');
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->stored()?->mime_type, 'image/');
    }

    /** @param  Builder<self>  $query */
    public function scopeListed(Builder $query): void
    {
        $query->whereNull('removed_at');
    }
}
