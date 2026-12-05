<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InvoiceItem> */
class InvoiceItemFactory extends Factory
{
    public function definition(): array
    {
        $price = (string) (fake()->numberBetween(5, 100) * 100).'.00';

        return [
            'invoice_id' => Invoice::factory(),
            'description' => fake()->randomElement(['Consultation', 'Scaling', 'Filling', 'Extraction']),
            'qty' => 1,
            'unit_price' => $price,
            'line_total' => $price,
        ];
    }
}
