<?php

namespace Database\Factories;

use App\Enums\ProcedureCategory;
use App\Models\Procedure;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Procedure> */
class ProcedureFactory extends Factory
{
    public function definition(): array
    {
        return [
            'code' => 'T-'.fake()->unique()->numerify('####'),
            'name' => fake()->randomElement(['Scaling', 'Filling', 'Extraction', 'Root canal', 'Crown', 'X-ray']).' '.fake()->unique()->numberBetween(1, 9999),
            'category' => fake()->randomElement(ProcedureCategory::cases()),
            'default_price' => (string) (fake()->numberBetween(5, 200) * 100),
        ];
    }

    public function toothSpecific(): static
    {
        return $this->state(fn () => ['is_tooth_specific' => true]);
    }
}
