<?php

namespace App\Imports\Lookups;

use App\Actions\Expenses\ExpenseSetup;
use App\Imports\Importers\CommonFields;
use App\Imports\Lookup;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Expense categories (sub-categories shown as "Main › Sub"), matched by name. New ones may
 * be created by those who manage categories.
 */
class ExpenseCategoryLookup implements Lookup
{
    public function __construct(private ExpenseSetup $setup) {}

    public function options(): array
    {
        $all = ExpenseCategory::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'parent_id']);
        $names = $all->pluck('name', 'id');

        return $all->mapWithKeys(fn (ExpenseCategory $c) => [$c->id => $c->parent_id !== null ? $names[$c->parent_id].' › '.$c->name : $c->name])
            ->sort()->all();
    }

    public function guess(string $value): int|string|null
    {
        $key = CommonFields::nameKey($value);
        foreach (ExpenseCategory::query()->get(['id', 'name']) as $c) {
            if (CommonFields::nameKey($c->name) === $key) {
                return $c->id;
            }
        }

        return null;
    }

    public function canCreate(): bool
    {
        $user = auth()->user();

        return ExpenseSetup::mayManageCategories($user instanceof User ? $user : null);
    }

    public function create(string $value): int|string
    {
        if (! $this->canCreate()) {
            throw ValidationException::withMessages(['category' => __('Only those who manage expense categories can add one.')]);
        }

        return $this->setup->saveCategory(null, ['name' => mb_substr(trim($value), 0, 100)])->id;
    }
}
