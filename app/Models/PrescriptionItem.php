<?php

namespace App\Models;

use App\Enums\MedicineRoute;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One medicine line of a prescription. The medicine is copied into medicine_snapshot
 * when the line is written; the line always shows the copy, never the live catalog.
 *
 * @property int $id
 * @property int $prescription_id
 * @property int|null $medicine_id
 * @property array{generic_name: string, brand_name: string|null, strength: string|null, form: string, route: string|null, label: string} $medicine_snapshot
 * @property string|null $dose
 * @property string|null $frequency
 * @property string|null $duration
 * @property string|null $quantity
 * @property MedicineRoute|null $route
 * @property string|null $instructions
 * @property int $sort
 * @property-read Prescription $prescription
 * @property-read Medicine|null $medicine
 */
class PrescriptionItem extends Model
{
    use Auditable;

    protected $fillable = ['prescription_id', 'medicine_id', 'medicine_snapshot', 'dose', 'frequency', 'duration', 'quantity', 'route', 'instructions', 'sort'];

    protected function casts(): array
    {
        return [
            'medicine_snapshot' => 'array',
            'route' => MedicineRoute::class,
        ];
    }

    /** The copy kept on the line. @return array{generic_name: string, brand_name: string|null, strength: string|null, form: string, route: string|null, label: string} */
    public static function snapshotOf(Medicine $medicine): array
    {
        return [
            'generic_name' => $medicine->generic_name,
            'brand_name' => $medicine->brand_name,
            'strength' => $medicine->strength,
            'form' => $medicine->form->value,
            'route' => $medicine->route?->value,
            'label' => $medicine->label(),
        ];
    }

    /** @return BelongsTo<Prescription, $this> */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    /** @return BelongsTo<Medicine, $this> */
    public function medicine(): BelongsTo
    {
        return $this->belongsTo(Medicine::class);
    }

    /** "Cap. Amoxicillin 500 mg" — as written, from the snapshot. */
    public function medicineLabel(): string
    {
        return $this->medicine_snapshot['label'];
    }

    /** "1 capsule · 1+1+1 · 5 days · after meals" */
    public function directions(): string
    {
        return collect([$this->dose, $this->frequency, $this->duration, $this->route && $this->route->value !== $this->medicine_snapshot['route'] ? $this->route->label() : null, $this->instructions])
            ->filter()->implode(' · ');
    }
}
