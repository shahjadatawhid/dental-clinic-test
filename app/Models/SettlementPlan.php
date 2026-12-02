<?php

namespace App\Models;

use App\Enums\ProcedureCategory;
use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasUserstamps;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One version of a doctor's settlement plan (M10-02), in force from effective_from to
 * effective_to (open-ended when null). Never deleted: a change starts a new version, so
 * statements keep pointing at the rules they were worked out with.
 *
 * @property int $id
 * @property int $doctor_id
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property string|null $preset
 * @property string $basis collected|billed
 * @property string $scope all|only|except
 * @property list<string>|null $scope_categories
 * @property string $lab_cost shared|doctor|clinic
 * @property string $materials
 * @property string $payment_charges
 * @property string $shared_costs
 * @property string|null $minimum_amount
 * @property string|null $minimum_per week|month
 * @property string|null $notes
 * @property-read Doctor $doctor
 * @property-read Collection<int, SettlementPlanRule> $rules
 */
class SettlementPlan extends Model
{
    use Auditable, HasUserstamps;

    public const BASES = ['collected' => 'Money collected in the period', 'billed' => 'Bills issued in the period'];

    public const SCOPES = ['all' => 'All procedures that count for doctor share', 'only' => 'Only these categories', 'except' => 'All except these categories'];

    public const BEARERS = ['shared' => 'Shared (taken off before the doctor\'s share)', 'doctor' => 'Doctor (taken off the doctor\'s share)', 'clinic' => 'Clinic (not taken off)'];

    public const DEDUCTIONS = ['lab_cost' => 'Lab work', 'materials' => 'Materials used', 'payment_charges' => 'Payment charges (bKash, card…)', 'shared_costs' => 'Shared clinic costs'];

    protected $fillable = ['doctor_id', 'effective_from', 'effective_to', 'preset', 'basis', 'scope', 'scope_categories',
        'lab_cost', 'materials', 'payment_charges', 'shared_costs', 'minimum_amount', 'minimum_per', 'notes'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'effective_to' => 'date', 'scope_categories' => 'array', 'minimum_amount' => 'decimal:2'];
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return HasMany<SettlementPlanRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(SettlementPlanRule::class)->orderBy('id');
    }

    /**
     * @param  Builder<SettlementPlan>  $query
     */
    public function scopeInForceOn(Builder $query, CarbonInterface $date): void
    {
        $query->whereDate('effective_from', '<=', $date->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $date->toDateString()));
    }

    /** The doctor's plan on a date, or null. */
    public static function for(int $doctorId, CarbonInterface $date): ?self
    {
        return self::query()->where('doctor_id', $doctorId)->inForceOn($date)->with('rules')->first();
    }

    /** Whether a procedure category counts under this plan's scope. */
    public function covers(?string $category): bool
    {
        $listed = in_array($category, $this->scope_categories ?? [], true);

        return match ($this->scope) {
            'only' => $listed,
            'except' => ! $listed,
            default => true,
        };
    }

    /** "50% after lab, materials and shared costs" — a line for lists. */
    public function summary(): string
    {
        $parts = [];
        $default = $this->rules->first(fn (SettlementPlanRule $r) => $r->type === 'percent' && $r->category === null && $r->procedure_id === null);
        if ($default !== null) {
            $overrides = $this->rules->where('type', 'percent')->count() - 1;
            $parts[] = rtrim(rtrim((string) $default->rate, '0'), '.').'%'.($overrides > 0 ? ' '.trans_choice('{1}(1 exception)|[2,*](:count exceptions)', $overrides) : '');
        }
        foreach ($this->rules->whereIn('type', ['per_visit', 'per_period']) as $r) {
            $parts[] = Money::format($r->amount).' '.($r->type === 'per_visit' ? __('per visit') : ($r->per === 'week' ? __('a week') : __('a month')));
        }
        $perProcedure = $this->rules->where('type', 'per_procedure')->count();
        if ($perProcedure > 0) {
            $parts[] = trans_choice('{1}a fixed amount for 1 procedure|[2,*]fixed amounts for :count procedures', $perProcedure);
        }
        $shared = array_keys(array_filter(self::DEDUCTIONS, fn ($label, $key) => $this->{$key} === 'shared', ARRAY_FILTER_USE_BOTH));
        $text = implode(' + ', $parts) ?: __('Nothing yet');
        if ($shared !== []) {
            $text .= ' '.__('after :costs', ['costs' => mb_strtolower(implode(', ', array_map(fn ($k) => __(self::DEDUCTIONS[$k]), $shared)))]);
        }
        if ($this->minimum_amount !== null) {
            $text .= ' · '.__('at least :amount :per', ['amount' => Money::format($this->minimum_amount), 'per' => $this->minimum_per === 'week' ? __('a week') : __('a month')]);
        }

        return $text;
    }

    /** @return array<string, string> category value => label, for the scope picker */
    public static function categories(): array
    {
        return collect(ProcedureCategory::cases())->mapWithKeys(fn (ProcedureCategory $c) => [$c->value => $c->label()])->all();
    }
}
