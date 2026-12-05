<?php

namespace Database\Factories;

use App\Models\Procedure;
use App\Models\Treatment;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Patient and doctor come from the visit, the price from the procedure.
 *
 * @extends Factory<Treatment>
 */
class TreatmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'visit_id' => Visit::factory(),
            'procedure_id' => Procedure::factory(),
            'patient_id' => fn (array $a) => Visit::findOrFail($a['visit_id'])->patient_id,
            'doctor_id' => fn (array $a) => Visit::findOrFail($a['visit_id'])->doctor_id,
            'catalog_price' => fn (array $a) => Procedure::findOrFail($a['procedure_id'])->default_price,
            'price' => fn (array $a) => $a['catalog_price'],
        ];
    }
}
