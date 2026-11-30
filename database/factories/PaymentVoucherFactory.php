<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Models\ExpenseCategory;
use App\Models\PaymentVoucher;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A draft voucher with a made-up number (tests); real ones are numbered by PaymentVouchers.
 *
 * @extends Factory<PaymentVoucher>
 */
class PaymentVoucherFactory extends Factory
{
    public function definition(): array
    {
        return [
            'voucher_no' => 'PV-TEST-'.fake()->unique()->numerify('######'),
            'voucher_date' => today(),
            'payee_name' => fake()->randomElement(['Smile Dental Lab', 'DESCO', 'Office rent']),
            'expense_category_id' => fn () => ExpenseCategory::query()->value('id') ?? ExpenseCategory::create(['name' => 'Miscellaneous '.fake()->unique()->numberBetween(1, 9999)])->id,
            'amount' => (string) (fake()->numberBetween(1, 50) * 100),
            'method' => PaymentMethod::Cash,
            'description' => 'Test expense',
        ];
    }
}
