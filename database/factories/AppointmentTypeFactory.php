<?php

namespace Database\Factories;

use App\Models\AppointmentType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AppointmentType> */
class AppointmentTypeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->randomElement(['Consultation', 'Scaling', 'Filling', 'Root canal', 'Extraction', 'Follow-up', 'Crown fitting', 'Braces check', 'Whitening', 'X-ray'])
                .' '.fake()->unique()->numberBetween(1, 99999),
            'default_minutes' => fake()->randomElement([15, 30, 45, 60]),
            'color' => fake()->hexColor(),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
