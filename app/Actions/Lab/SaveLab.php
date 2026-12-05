<?php

namespace App\Actions\Lab;

use App\Enums\PayeeType;
use App\Models\Lab;
use App\Models\Payee;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Adds or edits a dental lab (M11-01; lab.update). Every lab is also a payee of type
 * "lab" (an existing one with the same name is reused), kept in step with the lab's name,
 * phone and in-use flag, so its bills are paid by payment voucher (M11-04).
 */
class SaveLab
{
    /** @param  array<string, mixed>  $input  name, contact_person?, phone?, address?, notes?, is_active? */
    public function handle(?Lab $lab, array $input): Lab
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('lab.update')) {
            throw new AuthorizationException;
        }
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $input['phone'] = Phone::normalize(isset($input['phone']) ? (string) $input['phone'] : null);

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:150', Rule::unique('labs', 'name')->ignore($lab?->id)],
            'contact_person' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:300'],
            'notes' => ['nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
        ], ['name.unique' => __('This lab is already on the list.')])->validate();

        return DB::transaction(function () use ($lab, $data) {
            if ($lab === null) {
                $payee = Payee::query()->where('type', PayeeType::Lab->value)->where('name', $data['name'])->first()
                    ?? Payee::create(['name' => $data['name'], 'type' => PayeeType::Lab->value]);
                $lab = new Lab;
                $lab->payee_id = $payee->id;
            }
            $lab->fill($data)->save();
            $lab->payee->forceFill(['name' => $lab->name, 'phone' => $lab->phone, 'is_active' => $lab->is_active])->save();

            return $lab;
        });
    }
}
