<?php

namespace Database\Factories;

use App\Models\Patient;
use App\Models\Receipt;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Bare receipts with a TEST- number (no methods or allocations): use RecordPayment for
 * real ones.
 *
 * @extends Factory<Receipt>
 */
class ReceiptFactory extends Factory
{
    public function definition(): array
    {
        return [
            'voucher_no' => 'TEST-RV-'.fake()->unique()->numerify('######'),
            'patient_id' => Patient::factory(),
            'receipt_date' => today(),
            'amount' => '1000.00',
        ];
    }
}
