<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Visit> */
class VisitFactory extends Factory
{
    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'doctor_id' => Doctor::factory(),
            'visit_date' => today(),
            'chief_complaint' => fake()->randomElement(['Pain in lower left tooth', 'Bleeding gums', 'Broken filling', 'Routine check-up', 'Sensitivity to cold']),
        ];
    }
}
