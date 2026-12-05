<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Enums\ReceiptStatus;
use App\Models\PaymentVoucher;
use App\Models\ReceiptMethod;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Income vs expenses (M13-06): money that came in (issued receipts, by receipt date) and
 * money that went out (paid payment vouchers — refunds included, as they are paid by
 * voucher — by the day paid), per day or per month, with the difference. The same money
 * the daily closing counts, so the two always agree (M13-09).
 *
 * @phpstan-type Line array{label: string, start: string, in: string, out: string, net: string}
 */
class CashFlowReport
{
    public const MAX_DAYS = 366;

    /**
     * @param  'day'|'month'  $by
     * @return array{lines: list<Line>, in: string, out: string, net: string, in_by_method: array<string, string>, out_by_method: array<string, string>, out_by_category: list<array{name: string, total: string}>}
     */
    public function between(CarbonInterface $from, CarbonInterface $to, string $by = 'month'): array
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $key = fn (CarbonInterface $d) => $by === 'day' ? $d->toDateString() : $d->format('Y-m');

        $buckets = [];
        for ($d = Carbon::parse($from)->startOfDay(); $d->lte($to); $by === 'day' ? $d->addDay() : $d->addMonthNoOverflow()->startOfMonth()) {
            $buckets[$key($d)] = [
                'label' => $by === 'day' ? $d->format('D j M') : $d->format('F Y'),
                'start' => $by === 'day' ? $d->toDateString() : $d->copy()->startOfMonth()->toDateString(),
                'in' => 0, 'out' => 0,
            ];
        }

        $inByMethod = array_fill_keys(array_map(fn ($m) => $m->value, PaymentMethod::cases()), 0);
        $lines = ReceiptMethod::query()->with('receipt:id,receipt_date,status')
            ->whereHas('receipt', fn ($q) => $q->where('status', ReceiptStatus::Issued->value)->whereBetween('receipt_date', $range))->get();
        foreach ($lines as $l) {
            $p = Money::toPaisa((string) $l->amount);
            $buckets[$key($l->receipt->receipt_date)]['in'] += $p;
            $inByMethod[$l->method->value] += $p;
        }

        $outByMethod = array_fill_keys(array_keys($inByMethod), 0);
        $outByCategory = [];
        $vouchers = PaymentVoucher::query()->with('category.parent')
            ->where('status', PaymentVoucherStatus::Paid->value)->whereBetween('voucher_date', $range)->get();
        foreach ($vouchers as $v) {
            $p = Money::toPaisa((string) $v->amount);
            $buckets[$key($v->voucher_date)]['out'] += $p;
            $outByMethod[$v->method->value] += $p;
            $name = $v->category->fullName();
            $outByCategory[$name] = ($outByCategory[$name] ?? 0) + $p;
        }
        arsort($outByCategory);

        $in = array_sum(array_column($buckets, 'in'));
        $out = array_sum(array_column($buckets, 'out'));
        $fmt = fn (array $a) => array_map(fn (int $p) => Money::fromPaisa($p), array_filter($a));

        return [
            'lines' => array_values(array_map(fn (array $b) => [
                'label' => $b['label'], 'start' => $b['start'],
                'in' => Money::fromPaisa($b['in']), 'out' => Money::fromPaisa($b['out']), 'net' => Money::fromPaisa($b['in'] - $b['out']),
            ], $buckets)),
            'in' => Money::fromPaisa($in),
            'out' => Money::fromPaisa($out),
            'net' => Money::fromPaisa($in - $out),
            'in_by_method' => $fmt($inByMethod),
            'out_by_method' => $fmt($outByMethod),
            'out_by_category' => array_map(fn ($name, $p) => ['name' => (string) $name, 'total' => Money::fromPaisa($p)], array_keys($outByCategory), $outByCategory),
        ];
    }
}
