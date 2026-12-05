<?php

namespace App\Actions\Expenses;

use App\Enums\PayeeType;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Expense categories and payees (M08-01).
 *  - Categories: manager / accountant (expenses.approve or expenses.update). Two levels;
 *    a category with sub-categories can't itself become a sub-category. Taken out of use,
 *    never deleted. System categories (with a code) can be renamed but stay in use.
 *  - Payees: anyone who writes vouchers (expenses.create). One per name and type.
 */
class ExpenseSetup
{
    public static function mayManageCategories(?User $user): bool
    {
        return $user !== null && $user->canAny(['expenses.approve', 'expenses.update']);
    }

    /** @param  array<string, mixed>  $input  name, parent_id?, is_active?, sort_order? */
    public function saveCategory(?ExpenseCategory $category, array $input): ExpenseCategory
    {
        if (! self::mayManageCategories($this->user())) {
            throw new AuthorizationException;
        }
        $input = $this->trim($input);
        $input['parent_id'] = empty($input['parent_id']) ? null : (int) $input['parent_id'];

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:100',
                Rule::unique('expense_categories', 'name')->where(fn ($q) => $input['parent_id'] === null ? $q->whereNull('parent_id') : $q->where('parent_id', $input['parent_id']))->ignore($category?->id)],
            'parent_id' => ['nullable', 'integer', Rule::exists('expense_categories', 'id')->whereNull('parent_id')],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ], [
            'name.required' => __('Enter a name, e.g. Electricity.'),
            'name.unique' => __('There is already a category with this name here.'),
            'parent_id.exists' => __('Choose a main category (sub-categories go one level deep).'),
        ])->validate();

        if ($category !== null) {
            if ($data['parent_id'] === $category->id) {
                throw ValidationException::withMessages(['parent_id' => __('A category cannot be inside itself.')]);
            }
            if ($data['parent_id'] !== null && $category->children()->exists()) {
                throw ValidationException::withMessages(['parent_id' => __('This category has sub-categories, so it stays a main category.')]);
            }
            if ($category->code !== null && ! ($data['is_active'] ?? true)) {
                throw ValidationException::withMessages(['is_active' => __('This category is used by the system for :what and stays in use.', ['what' => $category->name])]);
            }
            if ($category->code !== null && $data['parent_id'] !== null) {
                throw ValidationException::withMessages(['parent_id' => __('System categories stay main categories.')]);
            }
        }

        $category ??= new ExpenseCategory;
        $category->fill([...$data, 'sort_order' => $data['sort_order'] ?? $category->sort_order ?? 0])->save();

        return $category;
    }

    /** @param  array<string, mixed>  $input  name, type, phone?, notes?, is_active? */
    public function savePayee(?Payee $payee, array $input): Payee
    {
        $user = $this->user();
        if ($user === null || ! $user->can('expenses.create')) {
            throw new AuthorizationException;
        }
        $input = $this->trim($input);
        // Payees can have landlines or hotlines, so the number is only tidied, not checked as a mobile.
        $input['phone'] = Phone::normalize(isset($input['phone']) ? (string) $input['phone'] : null);

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:150',
                Rule::unique('payees', 'name')->where('type', $input['type'] ?? '')->ignore($payee?->id)],
            'type' => ['required', Rule::enum(PayeeType::class)],
            'phone' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ], [
            'name.unique' => __('This payee is already on the list.'),
        ])->validate();

        $payee ??= new Payee;
        $payee->fill($data)->save();

        return $payee;
    }

    /** @param  array<string, mixed>  $input @return array<string, mixed> */
    private function trim(array $input): array
    {
        return array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
    }

    private function user(): ?User
    {
        $u = auth()->user();

        return $u instanceof User ? $u : null;
    }
}
