<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Models\Receipt;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Money collected over a date range: one row per day with the amount per payment method,
 * the range totals, and the receipts behind them. Only issued receipts count; voided
 * ones are left out (they show on the daily closing).
 */
class CollectionReport
{
    /** Longest range in one report, to keep it quick. */
    public const MAX_DAYS = 366;

    /**
     * @return array{
     *   days: list<array{date: string, by_method: array<string, string>, total: string, receipts: int}>,
     *   totals: array<string, string>,
     *   grand_total: string,
     *   receipt_count: int,
     *   receipts: Collection<int, Receipt>,
     * }
     */
    public function between(CarbonInterface $from, CarbonInterface $to, ?int $receivedBy = null): array
    {
        $receipts = Receipt::query()
            ->with(['patient:id,full_name,patient_code', 'methods', 'receiver:id,name'])
            ->where('status', ReceiptStatus::Issued->value)
            ->whereBetween('receipt_date', [$from->toDateString(), $to->toDateString()])
            ->when($receivedBy, fn ($q) => $q->where('received_by', $receivedBy))
            ->orderBy('receipt_date')->orderBy('id')
            ->get();

        $zero = collect(PaymentMethod::cases())->mapWithKeys(fn ($m) => [$m->value => '0.00'])->all();
        $days = [];
        $totals = $zero;

        foreach ($receipts as $receipt) {
            $date = $receipt->receipt_date->toDateString();
            $days[$date] ??= ['date' => $date, 'by_method' => $zero, 'total' => '0.00', 'receipts' => 0];
            $days[$date]['receipts']++;
            foreach ($receipt->methods as $line) {
                $m = $line->method->value;
                $days[$date]['by_method'][$m] = Money::add($days[$date]['by_method'][$m], $line->amount);
                $days[$date]['total'] = Money::add($days[$date]['total'], $line->amount);
                $totals[$m] = Money::add($totals[$m], $line->amount);
            }
        }

        return [
            'days' => array_values($days),
            'totals' => $totals,
            'grand_total' => Money::add(...array_values($totals)),
            'receipt_count' => $receipts->count(),
            'receipts' => $receipts,
        ];
    }
}
