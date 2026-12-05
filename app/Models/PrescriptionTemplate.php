<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A doctor's saved prescription lines (M06-07).
 *
 * @property int $id
 * @property int $doctor_id
 * @property string $name
 * @property list<array{medicine_id: int, dose: string|null, frequency: string|null, duration: string|null, quantity: string|null, route: string|null, instructions: string|null}> $lines
 * @property string|null $advice
 * @property int $times_used
 * @property-read Doctor $doctor
 */
class PrescriptionTemplate extends Model
{
    protected $fillable = ['doctor_id', 'name', 'lines', 'advice'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'times_used' => 'integer'];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }
}
