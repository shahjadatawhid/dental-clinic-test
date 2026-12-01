<?php

namespace App\Actions\Inventory;

use App\Enums\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds or edits a stock item (M12-01; inventory.manage). The stock itself is never typed
 * in here — it changes only through stock movements (M12-02). Expiry tracking can't be
 * switched off while batches with an expiry date are still in stock.
 */
class SaveItem
{
    /** @param  array<string, mixed>  $input  sku?, name, category, unit, reorder_level?, track_expiry?, notes?, is_active? */
    public function handle(?InventoryItem $item, array $input): InventoryItem
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('inventory.manage')) {
            throw new AuthorizationException;
        }
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $input['sku'] = isset($input['sku']) ? strtoupper((string) $input['sku']) : null;
        $input['reorder_level'] ??= '0';

        $data = Validator::make($input, [
            'sku' => ['nullable', 'string', 'max:30', 'regex:/^[A-Z0-9\-]+$/', Rule::unique('inventory_items', 'sku')->ignore($item?->id)],
            'name' => ['required', 'string', 'max:150', Rule::unique('inventory_items', 'name')->ignore($item?->id)],
            'category' => ['required', Rule::enum(InventoryCategory::class)],
            'unit' => ['required', 'string', 'max:20'],
            'reorder_level' => ['numeric', 'min:0', 'max:999999'],
            'track_expiry' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ], [
            'name.unique' => __('This item is already in the list.'),
            'sku.unique' => __('Another item has this code.'),
            'sku.regex' => __('Use letters, numbers and dashes, e.g. GLV-M.'),
            'unit.required' => __('Say how it is counted, e.g. box, piece, ml.'),
        ])->validate();

        if ($item !== null && $item->track_expiry && ! ($data['track_expiry'] ?? true)
            && $item->batches()->whereNotNull('expiry_on')->where('qty_on_hand', '>', 0)->exists()) {
            throw ValidationException::withMessages(['track_expiry' => __('Batches with an expiry date are still in stock; use them up first.')]);
        }

        $item ??= new InventoryItem;
        $item->fill($data)->save();

        return $item;
    }
}
