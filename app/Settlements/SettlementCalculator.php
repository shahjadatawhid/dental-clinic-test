<?php

namespace App\Settlements;

use App\Enums\InvoiceStatus;
use App\Enums\LabOrderStatus;
use App\Enums\ReceiptStatus;
use App\Enums\RefundStatus;
use App\Enums\StockMovementType;
use App\Enums\TreatmentStatus;
use App\Enums\VisitStatus;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LabOrder;
use App\Models\PaymentAllocation;
use App\Models\ReceiptMethod;
use App\Models\Refund;
use App\Models\SettlementPlan;
use App\Models\SettlementPlanRule;
use App\Models\SettlementSharedCost;
use App\Models\StockMovement;
use App\Models\Treatment;
use App\Models\Visit;
use App\Settings\Definitions;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Works out a doctor's settlement for a period (M10-03), following the doctor's plan
 * version in force on each date. Writes nothing: the statement (M10-04) stores the result.
 *
 * Steps, per plan version within the period (see docs/modules/M10-settlements.md):
 *  1. Income: collected (payments in the period shared over the bill's lines by amount,
 *     less refunds paid) or billed (issued lines), for this doctor's eligible procedures.
 *  2. Deductions: lab work, materials, payment charges, shared clinic costs, each borne
 *     "shared" (off the income before the percentage) or by the doctor (off the share).
 *  3. Share: percentage per line (procedure override, else category, else the usual rate),
 *     less the shared deductions at the doctor's average rate; fixed per visit, per
 *     procedure, per period.
 *  4. Minimum guarantee: a top-up when the share (after the doctor's own costs) is below it.
 *
 * Money is handled in paisa; every line is rounded on its own and totals are sums of lines.
 *
 * @phpstan-type Line array{section: string, kind: string, bearer: string|null, source_type: string|null, source_id: int|null,
 *   occurred_on: string, description: string, base: int|null, rate: string|null, amount: int, plan_id: int|null}
 * @phpstan-type Result array{lines: list<Line>, notes: list<string>, totals: array{income: string, deductions_shared: string,
 *   deductions_doctor: string, share: string, payable: string, clinic_part: string}}
 */
class SettlementCalculator
{
    /** @return Result */
    public function calculate(Doctor $doctor, CarbonInterface $from, CarbonInterface $to): array
    {
        $from = Carbon::parse($from->toDateString());
        $to = Carbon::parse($to->toDateString());
        $lines = [];
        $notes = [];

        foreach ($this->segments($doctor->id, $from, $to, $notes) as [$plan, $segFrom, $segTo]) {
            $lines = [...$lines, ...$this->segment($doctor, $plan, $segFrom, $segTo)];
        }

        return ['lines' => $lines, 'notes' => $notes, 'totals' => self::totals($lines)];
    }

    /**
     * @param  list<array{section: string, bearer: string|null, amount: int}>  $lines  calculated lines, or a statement's stored lines
     * @return array{income: string, deductions_shared: string, deductions_doctor: string, share: string, payable: string, clinic_part: string}
     */
    public static function totals(array $lines): array
    {
        $sum = fn (callable $f) => array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, $f)));
        $income = $sum(fn ($l) => $l['section'] === 'income');
        $shared = $sum(fn ($l) => $l['section'] === 'deduction' && $l['bearer'] === 'shared');
        $byDoctor = $sum(fn ($l) => $l['section'] === 'deduction' && $l['bearer'] === 'doctor');
        $share = $sum(fn ($l) => $l['section'] === 'share');
        $adjust = $sum(fn ($l) => $l['section'] === 'adjustment');
        $payable = $share + $byDoctor + $adjust;

        return [
            'income' => Money::fromPaisa($income),
            'deductions_shared' => Money::fromPaisa($shared),
            'deductions_doctor' => Money::fromPaisa($byDoctor),
            'share' => Money::fromPaisa($share),
            'payable' => Money::fromPaisa($payable),
            'clinic_part' => Money::fromPaisa($income - $payable),
        ];
    }

    /**
     * The plan versions covering the period, cut to it. Days without a plan are noted.
     *
     * @param  list<string>  $notes
     *
     * @param-out list<string> $notes
     *
     * @return list<array{0: SettlementPlan, 1: Carbon, 2: Carbon}>
     */
    private function segments(int $doctorId, Carbon $from, Carbon $to, array &$notes): array
    {
        $plans = SettlementPlan::query()->where('doctor_id', $doctorId)
            ->whereDate('effective_from', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
            ->with('rules')->orderBy('effective_from')->get();

        $segments = [];
        $cursor = $from->copy();
        foreach ($plans as $plan) {
            $segFrom = $plan->effective_from->max($from)->copy();
            $segTo = ($plan->effective_to ?? $to)->min($to)->copy();
            if ($segFrom->gt($cursor)) {
                $notes[] = (string) __('No plan from :from to :to; nothing is counted for those days.', ['from' => $cursor->format('j M Y'), 'to' => $segFrom->copy()->subDay()->format('j M Y')]);
            }
            $segments[] = [$plan, Carbon::parse($segFrom->toDateString()), Carbon::parse($segTo->toDateString())];
            $cursor = $segTo->copy()->addDay();
        }
        if ($cursor->lte($to)) {
            $notes[] = (string) __('No plan from :from to :to; nothing is counted for those days.', ['from' => $cursor->format('j M Y'), 'to' => $to->format('j M Y')]);
        }

        return $segments;
    }

    /** @return list<Line> */
    private function segment(Doctor $doctor, SettlementPlan $plan, Carbon $from, Carbon $to): array
    {
        $income = $this->income($plan, $doctor->id, $from, $to);
        $lines = array_map(fn ($l) => $this->strip($l), $income);

        // 2. Deductions.
        $deductions = [];
        if ($plan->lab_cost !== 'clinic') {
            $deductions = [...$deductions, ...$this->labCosts($plan, $doctor->id, $from, $to)];
        }
        if ($plan->materials !== 'clinic') {
            $deductions = [...$deductions, ...$this->materials($plan, $doctor->id, $from, $to)];
        }
        if ($plan->payment_charges !== 'clinic' && $plan->basis === 'collected') {
            $deductions = [...$deductions, ...$this->charges($plan, $income, $to)];
        }
        if ($plan->shared_costs !== 'clinic') {
            $deductions = [...$deductions, ...$this->sharedCosts($plan, $doctor->id, $from, $to, $income)];
        }
        $lines = [...$lines, ...$deductions];

        // 3. Share.
        $incomeTotal = array_sum(array_column($income, 'amount'));
        $percentShare = 0;
        foreach ($income as $l) {
            if ((float) $l['rate'] > 0 && $l['amount'] !== 0) {
                $amount = (int) round($l['amount'] * (float) $l['rate'] / 100);
                $percentShare += $amount;
                $lines[] = $this->line('share', 'percent', $plan, $l['occurred_on'], __(':rate% of :what', ['rate' => self::rate($l['rate']), 'what' => $l['description']]),
                    $amount, base: $l['amount'], rate: $l['rate'], source: [$l['source_type'], $l['source_id']]);
            }
        }
        $sharedTotal = array_sum(array_map(fn ($d) => $d['amount'], array_filter($deductions, fn ($d) => $d['bearer'] === 'shared')));
        if ($sharedTotal !== 0) {
            $default = $this->defaultRate($plan);
            $average = $incomeTotal !== 0 ? $percentShare / $incomeTotal : (float) $default / 100;
            $lines[] = $this->line('share', 'shared_costs', $plan, $to->toDateString(), __('Share of the costs taken off before sharing (:rate%)', ['rate' => self::rate(number_format($average * 100, 2, '.', ''))]),
                (int) round($sharedTotal * $average), base: $sharedTotal, rate: number_format($average * 100, 2, '.', ''));
        }
        $lines = [...$lines, ...$this->fixed($plan, $doctor->id, $from, $to)];

        // 4. Minimum guarantee.
        if ($plan->minimum_amount !== null) {
            $minimum = Prorate::paisa(Money::toPaisa((string) $plan->minimum_amount), (string) $plan->minimum_per, $from, $to);
            $earned = array_sum(array_map(fn ($l) => $l['amount'], array_filter($lines, fn ($l) => $l['section'] === 'share' || ($l['section'] === 'deduction' && $l['bearer'] === 'doctor'))));
            if ($earned < $minimum) {
                $lines[] = $this->line('share', 'minimum', $plan, $to->toDateString(), __('Top-up to the minimum of :amount for :from – :to', [
                    'amount' => Money::format(Money::fromPaisa($minimum)), 'from' => $from->format('j M'), 'to' => $to->format('j M Y')]), $minimum - $earned, base: $minimum);
            }
        }

        return $lines;
    }

    /**
     * Income lines with their rate and, for collected income, how they were paid.
     *
     * @return list<array<string, mixed>>
     */
    private function income(SettlementPlan $plan, int $doctorId, Carbon $from, Carbon $to): array
    {
        return $plan->basis === 'billed' ? $this->billed($plan, $doctorId, $from, $to) : $this->collected($plan, $doctorId, $from, $to);
    }

    /** @return list<array<string, mixed>> */
    private function collected(SettlementPlan $plan, int $doctorId, Carbon $from, Carbon $to): array
    {
        $lines = [];
        $allocations = PaymentAllocation::query()
            ->whereHas('receipt', fn ($q) => $q->where('status', ReceiptStatus::Issued->value)->whereBetween('receipt_date', [$from->toDateString(), $to->toDateString()]))
            ->whereHas('invoice', fn ($q) => $q->where('kind', Invoice::KIND_TREATMENT)->whereHas('activeItems', fn ($q) => $q->where('doctor_id', $doctorId)))
            ->with(['receipt.methods', 'receipt.patient:id,full_name', 'invoice.activeItems.procedure'])
            ->orderBy('id')->get();

        foreach ($allocations as $a) {
            $methods = $this->methodShares($a->receipt->methods, Money::toPaisa((string) $a->receipt->amount));
            foreach ($this->itemShares($a->invoice, Money::toPaisa((string) $a->amount), $plan, $doctorId) as [$item, $paisa]) {
                $lines[] = [...$this->line('income', 'collected', $plan, $a->receipt->receipt_date->toDateString(),
                    $a->receipt->voucher_no.' · '.$a->receipt->patient->full_name.' · '.$item->description, $paisa,
                    base: Money::toPaisa((string) $item->line_total), rate: $this->rateFor($plan, $item), source: [(new InvoiceItem)->getMorphClass(), $item->id]),
                    'methods' => $methods];
            }
        }

        $refunds = Refund::query()->where('status', RefundStatus::Paid->value)->whereNotNull('invoice_id')
            ->whereHas('voucher', fn ($q) => $q->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()]))
            ->whereHas('invoice', fn ($q) => $q->where('kind', Invoice::KIND_TREATMENT))
            ->with(['voucher', 'patient:id,full_name', 'invoice.activeItems.procedure'])->orderBy('id')->get();
        foreach ($refunds as $r) {
            if ($r->invoice === null || $r->voucher === null) {
                continue;
            }
            foreach ($this->itemShares($r->invoice, Money::toPaisa((string) $r->amount), $plan, $doctorId) as [$item, $paisa]) {
                $lines[] = [...$this->line('income', 'refund', $plan, $r->voucher->voucher_date->toDateString(),
                    __('Refund to :patient · :item', ['patient' => $r->patient->full_name, 'item' => $item->description]), -$paisa,
                    rate: $this->rateFor($plan, $item), source: [(new Refund)->getMorphClass(), $r->id]), 'methods' => []];
            }
        }

        return $lines;
    }

    /** @return list<array<string, mixed>> */
    private function billed(SettlementPlan $plan, int $doctorId, Carbon $from, Carbon $to): array
    {
        $items = InvoiceItem::query()->where('doctor_id', $doctorId)->where('status', 'active')
            ->whereHas('invoice', fn ($q) => $q->where('kind', Invoice::KIND_TREATMENT)
                ->whereNotIn('status', [InvoiceStatus::Draft->value, InvoiceStatus::Void->value])
                ->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()]))
            ->with(['invoice.patient:id,full_name', 'procedure'])->orderBy('id')->get();

        $lines = [];
        foreach ($items as $item) {
            if (! $this->eligible($plan, $item)) {
                continue;
            }
            $lines[] = [...$this->line('income', 'billed', $plan, $item->invoice->invoice_date->toDateString(),
                $item->invoice->invoice_no.' · '.$item->invoice->patient->full_name.' · '.$item->description, Money::toPaisa((string) $item->line_total),
                rate: $this->rateFor($plan, $item), source: [(new InvoiceItem)->getMorphClass(), $item->id]), 'methods' => []];
        }

        return $lines;
    }

    /**
     * An amount paid on (or refunded from) a bill, shared over its lines by their amounts;
     * returns this doctor's eligible lines and their part, in paisa.
     *
     * @return list<array{0: InvoiceItem, 1: int}>
     */
    private function itemShares(Invoice $invoice, int $paisa, SettlementPlan $plan, int $doctorId): array
    {
        $items = $invoice->activeItems;
        $total = $items->sum(fn (InvoiceItem $i) => Money::toPaisa((string) $i->line_total));
        if ($total <= 0) {
            return [];
        }
        $shares = [];
        foreach ($items as $item) {
            if ($item->doctor_id === $doctorId && $this->eligible($plan, $item)) {
                $part = (int) round($paisa * Money::toPaisa((string) $item->line_total) / $total);
                if ($part !== 0) {
                    $shares[] = [$item, $part];
                }
            }
        }

        return $shares;
    }

    private function eligible(SettlementPlan $plan, InvoiceItem $item): bool
    {
        if ($item->procedure === null) {
            return $plan->scope === 'all';
        }

        return $item->procedure->is_settlement_eligible && $plan->covers($item->procedure->category->value);
    }

    /** The percentage for a line: the procedure's exception, else its category's, else the usual rate. */
    private function rateFor(SettlementPlan $plan, InvoiceItem $item): string
    {
        $percent = $plan->rules->where('type', 'percent');
        $rule = $percent->first(fn (SettlementPlanRule $r) => $item->procedure_id !== null && $r->procedure_id === $item->procedure_id)
            ?? $percent->first(fn (SettlementPlanRule $r) => $item->procedure !== null && $r->category === $item->procedure->category->value)
            ?? $percent->first(fn (SettlementPlanRule $r) => $r->category === null && $r->procedure_id === null);

        return (string) ($rule->rate ?? '0.00');
    }

    private function defaultRate(SettlementPlan $plan): string
    {
        return (string) ($plan->rules->first(fn (SettlementPlanRule $r) => $r->type === 'percent' && $r->category === null && $r->procedure_id === null)->rate ?? '0.00');
    }

    /**
     * How a receipt was paid, as shares of 1 per method.
     *
     * @param  Collection<int, ReceiptMethod>  $methods
     * @return array<string, float>
     */
    private function methodShares(Collection $methods, int $total): array
    {
        if ($total <= 0) {
            return [];
        }
        $shares = [];
        foreach ($methods as $m) {
            $shares[$m->method->value] = ($shares[$m->method->value] ?? 0) + Money::toPaisa((string) $m->amount) / $total;
        }

        return $shares;
    }

    /** @return list<Line> */
    private function labCosts(SettlementPlan $plan, int $doctorId, Carbon $from, Carbon $to): array
    {
        return LabOrder::query()->where('doctor_id', $doctorId)->where('status', '!=', LabOrderStatus::Cancelled->value)
            ->whereNotNull('cost')->whereBetween('received_on', [$from->toDateString(), $to->toDateString()])
            ->with(['lab:id,name', 'patient:id,full_name'])->orderBy('received_on')->orderBy('id')->get()
            ->map(fn (LabOrder $o) => $this->line('deduction', 'lab', $plan, $o->received_on->toDateString(),
                __('Lab: :order · :lab · :patient', ['order' => $o->order_no, 'lab' => $o->lab->name, 'patient' => $o->patient->full_name]),
                -Money::toPaisa((string) $o->cost), bearer: $plan->lab_cost, source: [(new LabOrder)->getMorphClass(), $o->id]))
            ->values()->all();
    }

    /** @return list<Line> */
    private function materials(SettlementPlan $plan, int $doctorId, Carbon $from, Carbon $to): array
    {
        $moves = StockMovement::query()->where('type', StockMovementType::Use->value)->whereNotNull('visit_id')
            ->where('moved_at', '>=', $from->copy()->startOfDay())->where('moved_at', '<', $to->copy()->addDay()->startOfDay())
            ->whereIn('visit_id', Visit::query()->select('id')->where('doctor_id', $doctorId))
            ->with(['item:id,name,unit', 'batch:id,unit_cost'])->orderBy('moved_at')->orderBy('id')->get();

        $lines = [];
        foreach ($moves as $m) {
            if ($m->batch?->unit_cost === null) {
                continue;
            }
            $cost = (int) round(abs((float) $m->qty) * Money::toPaisa((string) $m->batch->unit_cost));
            if ($cost > 0) {
                $lines[] = $this->line('deduction', 'materials', $plan, $m->moved_at->toDateString(),
                    __('Materials: :qty :unit :item', ['qty' => rtrim(rtrim(number_format(abs((float) $m->qty), 2, '.', ''), '0'), '.'), 'unit' => $m->item->unit, 'item' => $m->item->name]),
                    -$cost, bearer: $plan->materials, source: [(new StockMovement)->getMorphClass(), $m->id]);
            }
        }

        return $lines;
    }

    /**
     * Payment charges on collected income, one line per method.
     *
     * @param  list<array<string, mixed>>  $income
     * @return list<Line>
     */
    private function charges(SettlementPlan $plan, array $income, Carbon $to): array
    {
        $byMethod = [];
        foreach ($income as $l) {
            foreach ($l['methods'] as $method => $share) {
                $byMethod[$method] = ($byMethod[$method] ?? 0) + $l['amount'] * $share;
            }
        }
        $lines = [];
        foreach ($byMethod as $method => $paisa) {
            $key = 'settlements.charge_'.$method;
            $rate = Definitions::find($key) !== null ? (string) setting($key) : '0.00';
            $charge = (int) round($paisa * (float) $rate / 100);
            if ($charge > 0) {
                $lines[] = $this->line('deduction', 'charges', $plan, $to->toDateString(),
                    __(':rate% :method charge on :amount', ['rate' => self::rate($rate), 'method' => ucfirst($method), 'amount' => Money::format(Money::fromPaisa((int) round($paisa)))]),
                    -$charge, base: (int) round($paisa), rate: $rate, bearer: $plan->payment_charges);
            }
        }

        return $lines;
    }

    /**
     * This doctor's part of each shared clinic cost: among the doctors whose plans take part
     * and who earned in the period, equally or by income.
     *
     * @param  list<array<string, mixed>>  $income
     * @return list<Line>
     */
    private function sharedCosts(SettlementPlan $plan, int $doctorId, Carbon $from, Carbon $to, array $income): array
    {
        $mine = array_sum(array_column($income, 'amount'));
        if ($mine <= 0) {
            return [];
        }
        $costs = SettlementSharedCost::query()->where('is_active', true)->orderBy('id')->get();
        if ($costs->isEmpty()) {
            return [];
        }

        // Every doctor taking part, with their income in the period.
        $others = SettlementPlan::query()->where('doctor_id', '!=', $doctorId)->where('shared_costs', '!=', 'clinic')
            ->whereDate('effective_from', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from->toDateString()))
            ->with('rules')->get()->groupBy('doctor_id');
        $incomes = [$doctorId => $mine];
        foreach ($others as $otherId => $plans) {
            $total = 0;
            foreach ($plans as $p) {
                $segFrom = Carbon::parse($p->effective_from->max($from)->toDateString());
                $segTo = Carbon::parse(($p->effective_to ?? $to)->min($to)->toDateString());
                $total += array_sum(array_column($this->income($p, (int) $otherId, $segFrom, $segTo), 'amount'));
            }
            if ($total > 0) {
                $incomes[(int) $otherId] = $total;
            }
        }

        $lines = [];
        foreach ($costs as $cost) {
            $amount = Prorate::paisa(Money::toPaisa((string) $cost->amount), $cost->per, $from, $to);
            $part = $cost->split === 'by_income'
                ? (int) round($amount * $mine / array_sum($incomes))
                : (int) round($amount / count($incomes));
            if ($part > 0) {
                $lines[] = $this->line('deduction', 'shared_cost', $plan, $to->toDateString(),
                    __(':cost: :amount for :from – :to, shared by :n doctors :how', [
                        'cost' => $cost->name, 'amount' => Money::format(Money::fromPaisa($amount)), 'from' => $from->format('j M'), 'to' => $to->format('j M Y'),
                        'n' => count($incomes), 'how' => $cost->split === 'by_income' ? __('by income') : __('equally')]),
                    -$part, base: $amount, bearer: $plan->shared_costs, source: [(new SettlementSharedCost)->getMorphClass(), $cost->id]);
            }
        }

        return $lines;
    }

    /**
     * Fixed amounts: per closed visit, per procedure done, per period.
     *
     * @return list<Line>
     */
    private function fixed(SettlementPlan $plan, int $doctorId, Carbon $from, Carbon $to): array
    {
        $lines = [];
        $range = [$from->toDateString(), $to->toDateString()];

        $perVisit = $plan->rules->firstWhere('type', 'per_visit');
        if ($perVisit !== null) {
            $visits = Visit::query()->where('doctor_id', $doctorId)->where('status', VisitStatus::Closed->value)->whereBetween('visit_date', $range)->count();
            if ($visits > 0) {
                $each = Money::toPaisa((string) $perVisit->amount);
                $lines[] = $this->line('share', 'per_visit', $plan, $to->toDateString(), __(':n visits × :amount', ['n' => $visits, 'amount' => Money::format($perVisit->amount)]), $visits * $each, base: $each);
            }
        }

        $perProcedure = $plan->rules->where('type', 'per_procedure')->keyBy('procedure_id');
        if ($perProcedure->isNotEmpty()) {
            $done = Treatment::query()->where('doctor_id', $doctorId)->where('status', TreatmentStatus::Done->value)
                ->whereIn('procedure_id', $perProcedure->keys())
                ->whereHas('visit', fn ($q) => $q->whereBetween('visit_date', $range))
                ->with('procedure:id,name')->get()->groupBy('procedure_id');
            foreach ($done as $procedureId => $treatments) {
                $each = Money::toPaisa((string) $perProcedure[$procedureId]->amount);
                $lines[] = $this->line('share', 'per_procedure', $plan, $to->toDateString(),
                    __(':n × :procedure at :amount', ['n' => $treatments->count(), 'procedure' => $treatments->first()->procedure->name, 'amount' => Money::format($perProcedure[$procedureId]->amount)]),
                    $treatments->count() * $each, base: $each);
            }
        }

        foreach ($plan->rules->where('type', 'per_period') as $rule) {
            $amount = Prorate::paisa(Money::toPaisa((string) $rule->amount), (string) $rule->per, $from, $to);
            $lines[] = $this->line('share', 'per_period', $plan, $to->toDateString(),
                __(':amount :per for :from – :to', ['amount' => Money::format($rule->amount), 'per' => $rule->per === 'week' ? __('a week') : __('a month'), 'from' => $from->format('j M'), 'to' => $to->format('j M Y')]),
                $amount, base: Money::toPaisa((string) $rule->amount));
        }

        return $lines;
    }

    /**
     * @param  array{0: string|null, 1: int|null}  $source
     * @return Line
     */
    private function line(string $section, string $kind, SettlementPlan $plan, string $on, string $description, int $amount,
        ?int $base = null, ?string $rate = null, ?string $bearer = null, array $source = [null, null]): array
    {
        return ['section' => $section, 'kind' => $kind, 'bearer' => $bearer, 'source_type' => $source[0], 'source_id' => $source[1],
            'occurred_on' => $on, 'description' => mb_substr($description, 0, 255), 'base' => $base, 'rate' => $rate, 'amount' => $amount, 'plan_id' => $plan->id];
    }

    /**
     * @param  array<string, mixed>  $l
     * @return Line
     */
    private function strip(array $l): array
    {
        unset($l['methods']);

        /** @var Line $l */
        return $l;
    }

    private static function rate(string $rate): string
    {
        return rtrim(rtrim($rate, '0'), '.');
    }
}
