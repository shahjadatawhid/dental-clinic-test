<?php

namespace Database\Factories;

use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Models\Medicine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Medicine> */
class MedicineFactory extends Factory
{
    public function definition(): array
    {
        return [
            'generic_name' => fake()->randomElement(['Amoxicillin', 'Metronidazole', 'Paracetamol', 'Ibuprofen', 'Chlorhexidine']).' '.fake()->unique()->numberBetween(1, 99999),
            'strength' => fake()->randomElement(['250 mg', '400 mg', '500 mg', null]),
            'form' => MedicineForm::Tablet,
            'route' => MedicineRoute::Oral,
        ];
    }
}
