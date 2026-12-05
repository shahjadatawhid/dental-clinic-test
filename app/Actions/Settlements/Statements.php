<?php

namespace App\Actions\Settlements;

use App\Enums\SequenceSeries;
use App\Enums\SettlementStatus;
use App\Models\Doctor;
use App\Models\Settlement;
use App\Models\SettlementLine;
use App\Models\SettlementPlan;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Settlements\SettlementCalculator;
use App\Support\Audit;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settlement statements as drafts (M10-04; settlements.create): make one for a doctor and
 * period (or for every doctor with a plan), recalculate it while it is a draft, and add or
 * remove adjustments made by hand. Two live statements for one doctor never overlap.
 */
class Statements
{
    public function __construct(private SettlementCalculator $calculator, private NumberSequenceService $numbers) {}

    public function generate(Doctor $doctor, CarbonInterface $from, CarbonInterface $to): Settlement
    {
        $this->authorize();
        [$from, $to] = $this->period($from, $to);

        return DB::transaction(function () use ($doctor, $from, $to) {
            Doctor::query()->whereKey($doctor->id)->lockForUpdate()->first();
            $clash = Settlement::query()->where('doctor_id', $doctor->id)->where('status', '!=', SettlementStatus::Void->value)
                ->whereDate('period_start', '<=', $to->toDateString())->whereDate('period_end', '>=', $from->toDateString())->first();
            if ($clash !== null) {
                throw ValidationException::withMessages(['period' => __(':doctor already has :no for :period. Void it first, or choose other dates.', [
                    'doctor' => $doctor->name, 'no' => $clash->settlement_no, 'period' => $clash->periodLabel()])]);
            }

            $settlement = new Settlement(['doctor_id' => $doctor->id, 'period_start' => $from->toDateString(), 'period_end' => $to->toDateString()]);
            $settlement->settlement_no = $this->numbers->next(SequenceSeries::Settlement, $to);
            $settlement->save();
            $this->fill($settlement);
            Audit::record('generated', $settlement, 'Statement '.$settlement->settlement_no.' made', ['payable' => $settlement->payable]);

            return $settlement;
        });
    }

    /**
     * A draft for every doctor whose plan covers part of the period and who has no
     * statement for it yet.
     *
     * @return array{made: list<Settlement>, skipped: list<string>}
     */
    public function generateAll(CarbonInterface $from, CarbonInterface $to): array
    {
        $this->authorize();
        [$from, $to] = $this->period($from, $to);
        $doctorIds = SettlementPlan::query()->whereDate('effective_from', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
            ->distinct()->pluck('doctor_id');

        $made = [];
        $skipped = [];
        foreach (Doctor::query()->whereIn('id', $doctorIds)->with('staff')->get()->sortBy(fn (Doctor $d) => $d->name) as $doctor) {
            try {
                $made[] = $this->generate($doctor, $from, $to);
            } catch (ValidationException $e) {
                $skipped[] = (string) collect($e->errors())->flatten()->first();
            }
        }

        return ['made' => $made, 'skipped' => $skipped];
    }

    /** Work a draft out again from today's records; adjustments made by hand stay. */
    public function recalculate(Settlement $settlement): Settlement
    {
        $this->authorize();

        return DB::transaction(function () use ($settlement) {
            $settlement = $this->lockedDraft($settlement);
            $before = $settlement->payable;
            $settlement->lines()->where('section', '!=', 'adjustment')->delete();
            $this->fill($settlement);
            Audit::record('recalculated', $settlement, 'Statement '.$settlement->settlement_no.' recalculated', ['payable' => ['old' => $before, 'new' => $settlement->payable]]);

            return $settlement;
        });
    }

    /** Add (positive) or take off (negative) an amount by hand, with the reason. */
    public function addAdjustment(Settlement $settlement, string $amount, string $reason): SettlementLine
    {
        $this->authorize();
        $paisa = Money::toPaisa(Money::normalize($amount) ?? throw ValidationException::withMessages(['amount' => __('Enter an amount in taka; a minus sign takes it off.')]));
        $reason = trim($reason);
        if ($paisa === 0) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount other than zero.')]);
        }
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => __('Say what the adjustment is for, e.g. advance taken on 3 Jan.')]);
        }

        return DB::transaction(function () use ($settlement, $paisa, $reason) {
            $settlement = $this->lockedDraft($settlement);
            $line = $settlement->lines()->create([
                'section' => 'adjustment', 'kind' => 'manual', 'occurred_on' => $settlement->period_end->toDateString(),
                'description' => mb_substr($reason, 0, 255), 'amount' => Money::fromPaisa($paisa), 'created_by' => auth()->id(),
            ]);
            $this->totals($settlement);
            Audit::record('adjusted', $settlement, 'Adjustment on '.$settlement->settlement_no, ['amount' => Money::fromPaisa($paisa)], reason: $reason);

            return $line;
        });
    }

    public function removeAdjustment(SettlementLine $line): void
    {
        $this->authorize();
        if ($line->section !== 'adjustment') {
            throw ValidationException::withMessages(['line' => __('Only adjustments made by hand can be removed.')]);
        }
        DB::transaction(function () use ($line) {
            $settlement = $this->lockedDraft($line->settlement);
            Audit::record('adjustment_removed', $settlement, 'Adjustment removed from '.$settlement->settlement_no, ['amount' => $line->amount], reason: $line->description);
            $line->delete();
            $this->totals($settlement);
        });
    }

    /**
     * The usual period ending before today: last whole week (from the clinic's first day
     * of the week) or last whole month, per the settlement settings.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function lastPeriod(): array
    {
        if (setting('settlements.period') === 'weekly') {
            $start = today()->subWeek();
            while ($start->dayOfWeek !== (int) setting('settlements.week_starts')) {
                $start->subDay();
            }

            return [$start, $start->copy()->addDays(6)];
        }
        $start = today()->subMonthNoOverflow()->startOfMonth();

        return [$start, $start->copy()->endOfMonth()];
    }

    /** Calculate and store the lines and totals of a (new or cleared) draft. */
    private function fill(Settlement $settlement): void
    {
        $result = $this->calculator->calculate($settlement->doctor, $settlement->period_start, $settlement->period_end);
        foreach ($result['lines'] as $l) {
            $settlement->lines()->create([
                'section' => $l['section'], 'kind' => $l['kind'], 'bearer' => $l['bearer'], 'source_type' => $l['source_type'], 'source_id' => $l['source_id'],
                'occurred_on' => $l['occurred_on'], 'description' => $l['description'],
                'base' => $l['base'] === null ? null : Money::fromPaisa($l['base']), 'rate' => $l['rate'],
                'amount' => Money::fromPaisa($l['amount']), 'settlement_plan_id' => $l['plan_id'],
            ]);
        }
        $settlement->notes = $result['notes'];
        $settlement->calculated_at = now();
        $this->totals($settlement);
    }

    /** Totals are always the sums of the lines. */
    private function totals(Settlement $settlement): void
    {
        $lines = $settlement->lines()->get()->map(fn (SettlementLine $l) => [
            'section' => $l->section, 'bearer' => $l->bearer, 'amount' => Money::toPaisa((string) $l->amount),
        ])->all();
        $t = SettlementCalculator::totals($lines);
        $adjustments = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['section'] === 'adjustment')));
        $settlement->forceFill([...$t, 'adjustments' => Money::fromPaisa($adjustments)])->save();
    }

    private function lockedDraft(Settlement $settlement): Settlement
    {
        $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);
        if (! $settlement->isDraft()) {
            throw ValidationException::withMessages(['settlement' => __(':no is :status and can no longer change.', ['no' => $settlement->settlement_no, 'status' => mb_strtolower($settlement->status->label())])]);
        }

        return $settlement;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(CarbonInterface $from, CarbonInterface $to): array
    {
        $from = Carbon::parse($from->toDateString());
        $to = Carbon::parse($to->toDateString());
        if ($to->lt($from)) {
            throw ValidationException::withMessages(['period' => __('The end date is before the start date.')]);
        }
        if ($to->gte(today())) {
            throw ValidationException::withMessages(['period' => __('A statement can only cover days that are over; end it yesterday or earlier.')]);
        }
        if ($from->diffInDays($to) > 92) {
            throw ValidationException::withMessages(['period' => __('Choose at most three months.')]);
        }

        return [$from, $to];
    }

    private function authorize(): void
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('settlements.create')) {
            throw new AuthorizationException;
        }
    }
}
