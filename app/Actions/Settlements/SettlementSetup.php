<?php

namespace App\Actions\Settlements;

use App\Models\SettlementSharedCost;
use App\Models\User;
use App\Settings\Definitions;
use App\Settings\Settings;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Clinic-wide settlement settings (M10-01), kept by those who prepare settlements
 * (settlements.create): the usual period, the week's first day, payment charges per method,
 * whether doctors see their own statements, and the clinic costs doctors share.
 */
class SettlementSetup
{
    public const KEYS = ['settlements.period', 'settlements.week_starts', 'settlements.charge_bkash', 'settlements.charge_nagad',
        'settlements.charge_card', 'settlements.charge_bank', 'settlements.doctors_see_own'];

    public function __construct(private Settings $settings) {}

    /** @param array<string, mixed> $input setting key => value; only the keys given are changed */
    public function saveSettings(array $input): void
    {
        $this->authorize();
        $rules = [];
        $attributes = [];
        $data = [];
        foreach (self::KEYS as $key) {
            $definition = Definitions::find($key);
            if ($definition !== null && array_key_exists($key, $input)) {
                $rules[$this->field($key)] = $definition->validationRules();
                $attributes[$this->field($key)] = __($definition->label);
                $data[$this->field($key)] = $input[$key];
            }
        }
        $valid = Validator::make($data, $rules, [], $attributes)->validate();

        $this->settings->setMany(collect($valid)->mapWithKeys(fn ($v, $f) => [str_replace('__', '.', $f) => $v])->all());
    }

    /** @param array<string, mixed> $input name, amount, per, split, is_active?, notes? */
    public function saveSharedCost(?SettlementSharedCost $cost, array $input): SettlementSharedCost
    {
        $this->authorize();
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $input['amount'] = isset($input['amount']) ? (Money::normalize((string) $input['amount']) ?? 'invalid') : null;

        $data = Validator::make($input, [
            'name' => ['required', 'string', 'max:100'],
            'amount' => ['required', 'not_in:invalid', 'numeric', 'gt:0'],
            'per' => ['required', Rule::in(array_keys(SettlementSharedCost::PER))],
            'split' => ['required', Rule::in(array_keys(SettlementSharedCost::SPLIT))],
            'is_active' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], ['amount.*' => __('Enter the amount in taka, e.g. 2162.50.')])->validate();

        $cost ??= new SettlementSharedCost;
        $cost->fill([...$data, 'is_active' => (bool) ($data['is_active'] ?? true)])->save();

        return $cost;
    }

    public static function mayChange(?User $user): bool
    {
        return $user !== null && $user->can('settlements.create');
    }

    private function authorize(): void
    {
        $user = auth()->user();
        if (! self::mayChange($user instanceof User ? $user : null)) {
            throw new AuthorizationException;
        }
    }

    private function field(string $key): string
    {
        return str_replace('.', '__', $key);
    }
}
