<?php

namespace App\Services;

use App\Models\LegacyTransaction;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * "Before go-live" (M14-07): the clinic's imported income and expense history, by month,
 * by doctor and by expense category. Kept apart from the live reports, which only read
 * receipts and payment vouchers. Undone (void) rows are left out.
 */
class HistoryReport
{
    /** First and last date in the ledger, or null when nothing was imported. */
    public function span(): ?array
    {
        $first = LegacyTransaction::query()->live()->min('occurred_on');
        $last = LegacyTransaction::query()->live()->max('occurred_on');

        return $first === null ? null : [(string) $first, (string) $last];
    }

    /**
     * @return array{
     *   months: list<array{month: string, income: string, expense: string, net: string}>,
     *   doctors: list<array{name: string, income: string, rows: int}>,
     *   categories: list<array{name: string, expense: string, rows: int}>,
     *   totals: array{income: string, expense: string, net: string, rows: int}
     * }
     */
    public function between(CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = LegacyTransaction::query()->live()
            ->whereBetween('occurred_on', [$from->toDateString(), $to->toDateString()])
            ->with(['doctor.staff:id,full_name', 'category:id,name'])
            ->get(['id', 'direction', 'occurred_on', 'amount', 'doctor_id', 'expense_category_id']);

        $sum = fn (Collection $c) => Money::fromPaisa((int) $c->sum(fn (LegacyTransaction $t) => Money::toPaisa((string) $t->amount)));
        $income = $rows->where('direction', LegacyTransaction::INCOME);
        $expense = $rows->where('direction', LegacyTransaction::EXPENSE);

        $months = $rows->groupBy(fn (LegacyTransaction $t) => $t->occurred_on->format('Y-m'))->sortKeys()
            ->map(function (Collection $m, string $month) use ($sum) {
                $in = $sum($m->where('direction', LegacyTransaction::INCOME));
                $out = $sum($m->where('direction', LegacyTransaction::EXPENSE));

                return ['month' => $month, 'income' => $in, 'expense' => $out, 'net' => Money::fromPaisa(Money::toPaisa($in) - Money::toPaisa($out))];
            })->values()->all();

        $doctors = $income->groupBy(fn (LegacyTransaction $t) => $t->doctor->name ?? __('No doctor'))
            ->map(fn (Collection $c, string $name) => ['name' => $name, 'income' => $sum($c), 'rows' => $c->count()])
            ->sortByDesc(fn ($d) => Money::toPaisa($d['income']))->values()->all();

        $categories = $expense->groupBy(fn (LegacyTransaction $t) => $t->category->name ?? __('Uncategorised'))
            ->map(fn (Collection $c, string $name) => ['name' => $name, 'expense' => $sum($c), 'rows' => $c->count()])
            ->sortByDesc(fn ($d) => Money::toPaisa($d['expense']))->values()->all();

        $in = $sum($income);
        $out = $sum($expense);

        return [
            'months' => $months,
            'doctors' => $doctors,
            'categories' => $categories,
            'totals' => ['income' => $in, 'expense' => $out, 'net' => Money::fromPaisa(Money::toPaisa($in) - Money::toPaisa($out)), 'rows' => $rows->count()],
        ];
    }
}
