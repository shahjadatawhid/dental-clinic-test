<?php

namespace App\Services;

use App\Enums\ClosingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Enums\ReceiptStatus;
use App\Models\DailyClosing;
use App\Models\PaymentVoucher;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What the books say the day's money should be — the "expected" side of the daily
 * closing, per payment method:
 *   cash left in the drawer at the last closing before the day (the opening cash),
 *   plus money on issued receipts dated that day (voided receipts listed, not counted),
 *   minus cash paid out on payment vouchers paid that day (M08-06).
 * Vouchers paid by bKash, card or bank don't touch the cash drawer: they are listed with
 * the day's payments out but don't change what is counted.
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
     *   received: array<string, string>,
     *   cash_out: string,
     *   opening_cash: string,
     *   vouchers: Collection<int, PaymentVoucher>,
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

        $received = $expected;

        // Cash that left the drawer on payment vouchers paid this day.
        $vouchers = PaymentVoucher::query()->with('category.parent')
            ->where('status', PaymentVoucherStatus::Paid->value)
            ->whereDate('voucher_date', $date)
            ->orderBy('id')->get();
        $cashOut = Money::add('0.00', ...$vouchers->where('method', PaymentMethod::Cash)->pluck('amount')->map(fn ($a) => (string) $a)->all());
        $opening = $this->openingCash($day);
        $expected[PaymentMethod::Cash->value] = Money::fromPaisa(Money::toPaisa($opening) + Money::toPaisa($expected[PaymentMethod::Cash->value]) - Money::toPaisa($cashOut));

        return [
            'date' => $date,
            'expected' => $expected,
            'received' => $received,
            'cash_out' => $cashOut,
            'opening_cash' => $opening,
            'vouchers' => $vouchers,
            'expected_total' => Money::add(...array_values($expected)),
            'receipt_count' => $issued->count(),
            'void_count' => $receipts->count() - $issued->count(),
            'receipts' => $receipts,
        ];
    }

    /**
     * Cash in the drawer when the day began: what a closed day keeps on its row, else what
     * was left at the last closed day before it (none yet: nothing).
     */
    public function openingCash(CarbonInterface $day): string
    {
        $own = DailyClosing::query()->whereDate('closing_date', $day->toDateString())->where('status', ClosingStatus::Closed->value)->value('opening_cash');
        if ($own !== null) {
            return Money::normalize((string) $own) ?? '0.00';
        }
        $left = DailyClosing::query()->whereDate('closing_date', '<', $day->toDateString())->where('status', ClosingStatus::Closed->value)
            ->orderByDesc('closing_date')->value('cash_left');

        return Money::normalize((string) ($left ?? '0')) ?? '0.00';
    }
}
