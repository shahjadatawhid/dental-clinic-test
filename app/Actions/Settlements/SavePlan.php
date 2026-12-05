<?php

namespace App\Actions\Settlements;

use App\Enums\SettlementStatus;
use App\Models\Doctor;
use App\Models\Settlement;
use App\Models\SettlementPlan;
use App\Models\User;
use App\Settlements\Presets;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Sets a doctor's settlement plan from a date (M10-02; settlements.create).
 *
 *  - From a date after the current version: the current one ends the day before and a new
 *    version starts, so earlier periods keep their rules.
 *  - From the same date as the latest version: that version is corrected in place, unless a
 *    statement has used it (then start a new version instead).
 *  - From a date before the latest version: refused — versions never overlap.
 *  - From a date inside a period an approved or paid statement already covers: refused, so a
 *    settled period keeps the rules it was paid on (found in testing phase 9).
 *
 * Input: effective_from, preset?, basis, scope, scope_categories[], lab_cost, materials,
 * payment_charges, shared_costs, percent?, overrides[{category|procedure_id, rate}],
 * per_visit?, per_procedure[{procedure_id, amount}], salary?, salary_per, minimum_amount?,
 * minimum_per, notes?
 */
class SavePlan
{
    /** @param array<string, mixed> $input */
    public function handle(Doctor $doctor, array $input): SettlementPlan
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('settlements.create')) {
            throw new AuthorizationException;
        }

        $data = $this->validate($input);
        $from = Carbon::parse($data['effective_from'])->startOfDay();

        return DB::transaction(function () use ($doctor, $data, $from) {
            Doctor::query()->whereKey($doctor->id)->lockForUpdate()->first();
            $latest = SettlementPlan::query()->where('doctor_id', $doctor->id)->orderByDesc('effective_from')->first();

            if ($latest !== null && $from->lt($latest->effective_from)) {
                throw ValidationException::withMessages(['effective_from' => __('A plan from :date already exists. Start the change on or after that date.', ['date' => $latest->effective_from->format('j M Y')])]);
            }
            $settledTo = Settlement::query()->where('doctor_id', $doctor->id)
                ->whereIn('status', [SettlementStatus::Approved->value, SettlementStatus::Paid->value])->max('period_end');
            if ($settledTo !== null && $from->lte(Carbon::parse($settledTo))) {
                throw ValidationException::withMessages(['effective_from' => __('Statements up to :date are approved or paid. Start the change after that date.', ['date' => Carbon::parse($settledTo)->format('j M Y')])]);
            }
            if ($latest !== null && $from->eq($latest->effective_from)) {
                if (self::isUsed($latest)) {
                    throw ValidationException::withMessages(['effective_from' => __('Statements have been made with this version. Start the change from a later date.')]);
                }
                $plan = $latest;
                $plan->rules()->delete();
            } else {
                if ($latest !== null) {
                    $latest->forceFill(['effective_to' => $from->copy()->subDay()->toDateString()])->save();
                }
                $plan = new SettlementPlan(['doctor_id' => $doctor->id]);
            }

            $plan->fill([
                'effective_from' => $from->toDateString(),
                'effective_to' => null,
                'preset' => $data['preset'] ?? null,
                'basis' => $data['basis'],
                'scope' => $data['scope'],
                'scope_categories' => $data['scope'] === 'all' ? null : array_values($data['scope_categories'] ?? []),
                'lab_cost' => $data['lab_cost'],
                'materials' => $data['materials'],
                'payment_charges' => $data['payment_charges'],
                'shared_costs' => $data['shared_costs'],
                'minimum_amount' => $data['minimum_amount'] ?? null,
                'minimum_per' => isset($data['minimum_amount']) ? $data['minimum_per'] : null,
                'notes' => $data['notes'] ?? null,
            ])->save();

            foreach ($this->rules($data) as $rule) {
                $plan->rules()->create($rule);
            }

            return $plan->load('rules');
        });
    }

    /** Whether a statement has been worked out with this version (set from M10-04 on). */
    public static function isUsed(SettlementPlan $plan): bool
    {
        return DB::getSchemaBuilder()->hasTable('settlement_lines')
            && DB::table('settlement_lines')->where('settlement_plan_id', $plan->id)->exists();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input): array
    {
        $money = fn ($v) => $v === null || $v === '' ? null : (Money::normalize((string) $v) ?? 'invalid');
        $input['percent'] = ($input['percent'] ?? '') === '' ? null : $input['percent'];
        foreach (['per_visit', 'salary', 'minimum_amount'] as $key) {
            $input[$key] = $money($input[$key] ?? null);
        }
        $input['overrides'] = array_values(array_filter($input['overrides'] ?? [], fn ($o) => ($o['rate'] ?? '') !== '' || ($o['category'] ?? '') !== '' || ($o['procedure_id'] ?? '') !== ''));
        $input['per_procedure'] = array_values(array_filter(array_map(fn ($r) => [...$r, 'amount' => $money($r['amount'] ?? null)], $input['per_procedure'] ?? []), fn ($r) => ($r['procedure_id'] ?? '') !== '' || $r['amount'] !== null));
        $bearer = ['required', Rule::in(array_keys(SettlementPlan::BEARERS))];
        $amount = ['nullable', 'not_in:invalid', 'numeric', 'gt:0'];

        $data = Validator::make($input, [
            'effective_from' => ['required', 'date'],
            'preset' => ['nullable', Rule::in(array_keys(Presets::all()))],
            'basis' => ['required', Rule::in(array_keys(SettlementPlan::BASES))],
            'scope' => ['required', Rule::in(array_keys(SettlementPlan::SCOPES))],
            'scope_categories' => ['array', Rule::requiredIf(fn () => ($input['scope'] ?? 'all') !== 'all')],
            'scope_categories.*' => [Rule::in(array_keys(SettlementPlan::categories()))],
            'lab_cost' => $bearer, 'materials' => $bearer, 'payment_charges' => $bearer, 'shared_costs' => $bearer,
            'percent' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'overrides' => ['array'],
            'overrides.*.category' => ['nullable', 'required_without:overrides.*.procedure_id', Rule::in(array_keys(SettlementPlan::categories()))],
            'overrides.*.procedure_id' => ['nullable', 'integer', 'exists:procedures,id'],
            'overrides.*.rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'per_visit' => $amount,
            'per_procedure' => ['array'],
            'per_procedure.*.procedure_id' => ['required', 'integer', 'exists:procedures,id', 'distinct'],
            'per_procedure.*.amount' => ['required', 'not_in:invalid', 'numeric', 'gt:0'],
            'salary' => $amount,
            'salary_per' => ['required_with:salary', 'nullable', Rule::in(['week', 'month'])],
            'minimum_amount' => $amount,
            'minimum_per' => ['required_with:minimum_amount', 'nullable', Rule::in(['week', 'month'])],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'scope_categories.required' => __('Choose at least one category.'),
            'overrides.*.category.required_without' => __('Each exception needs a category or a procedure.'),
            'overrides.*.rate.required' => __('Each exception needs a percentage.'),
            'per_procedure.*.procedure_id.required' => __('Choose the procedure for each fixed amount.'),
            'per_procedure.*.procedure_id.distinct' => __('A procedure is listed twice.'),
            'per_procedure.*.amount.*' => __('Enter each procedure\'s amount in taka.'),
            '*.not_in' => __('Enter an amount in taka.'),
        ])->validate();

        if ($data['percent'] === null && ($data['overrides'] ?? []) !== []) {
            throw ValidationException::withMessages(['percent' => __('Set the usual percentage before its exceptions.')]);
        }
        $keys = array_map(fn ($o) => ($o['category'] ?? '').'|'.($o['procedure_id'] ?? ''), $data['overrides'] ?? []);
        if (count($keys) !== count(array_unique($keys))) {
            throw ValidationException::withMessages(['overrides' => __('An exception is listed twice.')]);
        }
        if ($data['percent'] === null && $data['per_visit'] === null && ($data['per_procedure'] ?? []) === [] && $data['salary'] === null && $data['minimum_amount'] === null) {
            throw ValidationException::withMessages(['percent' => __('The plan gives the doctor nothing. Set a percentage or a fixed amount.')]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function rules(array $data): array
    {
        $rules = [];
        if ($data['percent'] !== null) {
            $rules[] = ['type' => 'percent', 'rate' => $data['percent']];
            foreach ($data['overrides'] ?? [] as $o) {
                $byProcedure = ($o['procedure_id'] ?? '') !== '';
                $rules[] = ['type' => 'percent', 'rate' => $o['rate'], 'category' => $byProcedure ? null : $o['category'], 'procedure_id' => $byProcedure ? (int) $o['procedure_id'] : null];
            }
        }
        if ($data['per_visit'] !== null) {
            $rules[] = ['type' => 'per_visit', 'amount' => $data['per_visit']];
        }
        foreach ($data['per_procedure'] ?? [] as $r) {
            $rules[] = ['type' => 'per_procedure', 'procedure_id' => (int) $r['procedure_id'], 'amount' => $r['amount']];
        }
        if ($data['salary'] !== null) {
            $rules[] = ['type' => 'per_period', 'amount' => $data['salary'], 'per' => $data['salary_per'] ?? 'month'];
        }

        return $rules;
    }
}
