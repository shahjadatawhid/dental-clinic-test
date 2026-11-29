<?php

namespace App\Actions\Procedures;

use App\Enums\ProcedureCategory;
use App\Models\Procedure;
use App\Models\ProcedurePrice;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Adds or edits a catalog procedure. A new price takes effect today and needs a reason;
 * the old price stays in the history (treatments already done keep the price they had).
 */
class SaveProcedure
{
    /** @param  array<string, mixed>  $input  code, name, category, default_price, is_tooth_specific, is_settlement_eligible, is_active, notes, price_reason */
    public function handle(?Procedure $procedure, array $input): Procedure
    {
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $input['code'] = isset($input['code']) ? strtoupper(preg_replace('/\s+/', '-', $input['code'])) : null;
        $rawPrice = $input['default_price'] ?? null;
        $input['default_price'] = Money::normalize(is_scalar($rawPrice) ? (string) $rawPrice : null);

        $data = Validator::make($input, [
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('procedures', 'code')->ignore($procedure?->id)],
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::enum(ProcedureCategory::class)],
            'default_price' => ['required', 'numeric', 'min:0'],
            'is_tooth_specific' => ['boolean'],
            'is_settlement_eligible' => ['boolean'],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'price_reason' => ['nullable', 'string', 'max:255'],
        ], [
            'default_price.required' => __('Enter a price in taka, e.g. 1500.'),
            'code.regex' => __('Use letters, numbers and dashes only, e.g. RCT-ANT.'),
        ])->validate();

        $priceChanged = $procedure !== null && $procedure->default_price !== $data['default_price'];
        if ($priceChanged && mb_strlen((string) ($data['price_reason'] ?? '')) < 3) {
            throw ValidationException::withMessages(['price_reason' => __('Say why the price changes (kept in the price history).')]);
        }

        return DB::transaction(function () use ($procedure, $data, $priceChanged) {
            $isNew = $procedure === null;
            $procedure ??= new Procedure;
            $procedure->fill(collect($data)->except('price_reason')->all());
            $procedure->save();

            if ($isNew || $priceChanged) {
                ProcedurePrice::create([
                    'procedure_id' => $procedure->id,
                    'price' => $data['default_price'],
                    'effective_from' => today(),
                    'reason' => $isNew ? __('Added to catalog') : $data['price_reason'],
                ]);
            }

            return $procedure;
        });
    }
}
