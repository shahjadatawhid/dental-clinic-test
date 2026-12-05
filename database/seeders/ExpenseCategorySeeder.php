<?php

namespace Database\Seeders;

use App\Models\ExpenseCategory;
use Illuminate\Database\Seeder;

/**
 * Starting list of expense categories (every environment) — a proposal until the clinic
 * confirms its list (Q12). Edited on the Expense categories screen; running again never
 * overwrites changes, and the system categories (with a code) are always there.
 */
class ExpenseCategorySeeder extends Seeder
{
    /** name => [code|null, children] */
    public const DEFAULTS = [
        'Rent' => [null, []],
        'Utilities' => [null, ['Electricity', 'Water', 'Gas', 'Internet & phone']],
        'Salary & wages' => [null, []],
        'Lab bills' => [ExpenseCategory::LAB, []],
        'Dental supplies' => [ExpenseCategory::PURCHASE, []],
        'Maintenance & repairs' => [null, ['Equipment', 'Building']],
        'Doctor settlement' => [ExpenseCategory::SETTLEMENT, []],
        'Refund to patient' => [ExpenseCategory::REFUND, []],
        'Office & cleaning' => [null, []],
        'Miscellaneous' => [null, []],
    ];

    public function run(): void
    {
        $order = 0;
        foreach (self::DEFAULTS as $name => [$code, $children]) {
            $order += 10;
            $parent = $code ? ExpenseCategory::forCode($code) : ExpenseCategory::query()->whereNull('parent_id')->where('name', $name)->first();
            if ($parent === null) {
                $parent = new ExpenseCategory(['name' => $name, 'sort_order' => $order]);
                $parent->forceFill(['code' => $code])->save();
            }
            foreach ($children as $i => $child) {
                ExpenseCategory::query()->firstOrCreate(['parent_id' => $parent->id, 'name' => $child], ['sort_order' => ($i + 1) * 10]);
            }
        }
    }
}
