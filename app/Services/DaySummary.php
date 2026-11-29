<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What the books say came in on a day — the "expected" side of the daily closing:
 * money on issued receipts dated that day, per payment method. Voided receipts are
 * listed but not counted. (Refunds and cash paid out — M08 payment vouchers — will reduce
 * expected cash once those modules exist.)
 */
class DaySummary
{
    /**
     * @return array{
     *   date: string,
     *   expected: array<string, string>,
     *   expected_total: string,
     *   receipt_count: int,
     *   void_count: int,
     *   receipts: Collection<int, Receipt>,
     * }
     */
    public function for(CarbonInterface $day): array
    {
        $date = $day->toDateString();

        $receipts = Receipt::query()
            ->with(['patient:id,full_name,patient_code', 'methods', 'receiver:id,name'])
            ->whereDate('receipt_date', $date)
            ->orderBy('id')
            ->get();
        $issued = $receipts->where('status', ReceiptStatus::Issued);

        // Every method appears (zero if unused) so the closing form always has the same rows.
        $expected = [];
        foreach (PaymentMethod::cases() as $method) {
            $expected[$method->value] = '0.00';
        }
        foreach (ReceiptMethod::query()->whereIn('receipt_id', $issued->pluck('id'))->get() as $line) {
            $expected[$line->method->value] = Money::add($expected[$line->method->value], $line->amount);
        }

        return [
            'date' => $date,
            'expected' => $expected,
            'expected_total' => Money::add(...array_values($expected)),
            'receipt_count' => $issued->count(),
            'void_count' => $receipts->count() - $issued->count(),
            'receipts' => $receipts,
        ];
    }
}
