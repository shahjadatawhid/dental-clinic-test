<?php

namespace App\Settlements;

/**
 * Ready-made settlement arrangements (M10-02). Picking one fills the plan form; every
 * value can then be changed. Amounts are placeholders the clinic edits.
 */
final class Presets
{
    /**
     * @return array<string, array{label: string, description: string, form: array<string, mixed>}>
     */
    public static function all(): array
    {
        $none = ['lab_cost' => 'clinic', 'materials' => 'clinic', 'payment_charges' => 'clinic', 'shared_costs' => 'clinic',
            'percent' => null, 'overrides' => [], 'per_visit' => null, 'per_procedure' => [], 'salary' => null, 'salary_per' => 'month',
            'minimum_amount' => null, 'minimum_per' => 'month', 'basis' => 'collected', 'scope' => 'all', 'scope_categories' => []];

        return [
            'half_after_costs' => [
                'label' => __('Half after costs'),
                'description' => __('50% of what is collected after lab work, materials and shared clinic costs; doctor and clinic bear the costs alike.'),
                'form' => [...$none, 'percent' => '50', 'lab_cost' => 'shared', 'materials' => 'shared', 'shared_costs' => 'shared'],
            ],
            'commission' => [
                'label' => __('Commission'),
                'description' => __('30% of what is collected; the doctor pays for their own lab work.'),
                'form' => [...$none, 'percent' => '30', 'lab_cost' => 'doctor'],
            ],
            'salary' => [
                'label' => __('Salary'),
                'description' => __('A fixed amount each month, whatever the income.'),
                'form' => [...$none, 'salary' => '40000', 'salary_per' => 'month'],
            ],
            'salary_or_commission' => [
                'label' => __('Salary or commission'),
                'description' => __('30% commission, but never less than the monthly salary.'),
                'form' => [...$none, 'percent' => '30', 'minimum_amount' => '40000', 'minimum_per' => 'month'],
            ],
            'per_procedure' => [
                'label' => __('Per procedure'),
                'description' => __('A fixed amount for each procedure done; choose the procedures and amounts.'),
                'form' => [...$none, 'per_procedure' => [['procedure_id' => '', 'amount' => '']]],
            ],
        ];
    }
}
