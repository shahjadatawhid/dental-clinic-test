<?php

namespace Database\Factories;

use App\Models\Prescription;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft prescription; patient and doctor come from the visit.
 *
 * @extends Factory<Prescription>
 */
class PrescriptionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'patient_id' => fn (array $a) => Visit::findOrFail($a['visit_id'])->patient_id,
            'doctor_id' => fn (array $a) => Visit::findOrFail($a['visit_id'])->doctor_id,
        ];
    }
}
