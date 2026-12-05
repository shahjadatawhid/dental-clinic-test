<?php

namespace App\Services;

use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Enums\RefundStatus;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentAllocation;
use App\Models\ReceiptMethod;
use App\Models\Refund;
use App\Models\WriteOff;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Income in a date range (M13-05), two ways side by side:
 *   billed    — treatment bills issued in the range (lines after discounts); opening
 *               balances and void bills left out;
 *   collected — money put on treatment bills in the range (by when it was put on: the
 *               day it was received, or the day an advance was used), split over each
 *               bill's lines in proportion to their amounts, so it can be shown per doctor
 *               and per procedure.
 * Plus, for the same range: money received per method, advances received but not on a
 * bill, money collected on opening balances, refunds paid out and write-offs approved.
 *
 * @phpstan-type Row array{key: string, label: string, billed: string, collected: string, lines: int}
 */
class IncomeReport
{
    public const MAX_DAYS = 366;

    /**
     * @return array{
     *   by_doctor: list<Row>, by_procedure: list<Row>,
     *   by_method: array<string, string>, received: string,
     *   billed: string, discounts: string, collected: string,
     *   opening_collected: string, advances: string, refunds: string, written_off: string,
     * }
     */
    public function between(CarbonInterface $from, CarbonInterface $to): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->addDay()->startOfDay();
        $doctors = Doctor::query()->with('staff:id,full_name')->get()->keyBy('id');

        // ── Billed: treatment bills issued in the range.
        $billedLines = InvoiceItem::query()
            ->with('invoice:id,doctor_id')
            ->where('status', InvoiceItemStatus::Active->value)
            ->whereHas('invoice', fn ($q) => $q->where('kind', Invoice::KIND_TREATMENT)
                ->whereIn('status', InvoiceStatus::owedValues())
                ->where('issued_at', '>=', $start)->where('issued_at', '<', $end))
            ->get();

        // ── Collected: allocations made in the range, spread over their bill's lines.
        $allocations = PaymentAllocation::query()
            ->with(['invoice:id,kind,doctor_id,status', 'invoice.activeItems'])
            ->whereHas('receipt', fn ($q) => $q->where('status', ReceiptStatus::Issued->value))
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->get();

        $rows = ['doctor' => [], 'procedure' => []];
        $add = function (InvoiceItem $item, ?int $invoiceDoctor, string $field, int $paisa) use (&$rows, $doctors) {
            $doctorId = $item->doctor_id ?? $invoiceDoctor;
            $dKey = $doctorId ? 'd'.$doctorId : 'none';
            $dLabel = $doctorId ? ($doctors[$doctorId]->staff->full_name ?? '#'.$doctorId) : __('No doctor');
            $pKey = $item->procedure_id ? 'p'.$item->procedure_id : 'x'.mb_strtolower($item->description);
            foreach (['doctor' => [$dKey, $dLabel], 'procedure' => [$pKey, $item->description]] as $kind => [$key, $label]) {
                $rows[$kind][$key] ??= ['key' => $key, 'label' => $label, 'billed' => 0, 'collected' => 0, 'lines' => 0];
                $rows[$kind][$key][$field] += $paisa;
                if ($field === 'billed') {
                    $rows[$kind][$key]['lines']++;
                }
            }
        };

        $billed = 0;
        $discounts = 0;
        foreach ($billedLines as $item) {
            $paisa = Money::toPaisa((string) $item->line_total);
            $billed += $paisa;
            $discounts += Money::toPaisa((string) $item->discount_amount);
            $add($item, $item->invoice->doctor_id, 'billed', $paisa);
        }

        $collected = 0;
        $openingCollected = 0;
        foreach ($allocations as $a) {
            $amount = Money::toPaisa((string) $a->amount);
            if ($a->invoice->kind !== Invoice::KIND_TREATMENT) {
                $openingCollected += $amount;

                continue;
            }
            $collected += $amount;
            $lines = $a->invoice->activeItems->values();
            $weights = $lines->map(fn (InvoiceItem $i) => Money::toPaisa((string) $i->line_total));
            $total = $weights->sum();
            $left = $amount;
            foreach ($lines as $n => $line) {
                $share = $n === $lines->count() - 1 || $total === 0 ? $left : intdiv($amount * $weights[$n], $total);
                $left -= $share;
                $add($line, $a->invoice->doctor_id, 'collected', $share);
            }
        }

        // ── Money received per method, advances, refunds, write-offs.
        $byMethod = [];
        foreach (PaymentMethod::cases() as $m) {
            $byMethod[$m->value] = 0;
        }
        foreach (ReceiptMethod::query()->whereHas('receipt', fn ($q) => $q->where('status', ReceiptStatus::Issued->value)
            ->whereBetween('receipt_date', [$from->toDateString(), $to->toDateString()]))->get() as $line) {
            $byMethod[$line->method->value] += Money::toPaisa((string) $line->amount);
        }
        $received = array_sum($byMethod);
        $allocatedFromRangeReceipts = Money::toPaisa(Money::normalize((string) PaymentAllocation::query()
            ->whereHas('receipt', fn ($q) => $q->where('status', ReceiptStatus::Issued->value)->whereBetween('receipt_date', [$from->toDateString(), $to->toDateString()]))
            ->sum('amount')) ?? '0.00');

        $refunds = Money::toPaisa(Money::normalize((string) Refund::query()->where('status', RefundStatus::Paid->value)
            ->whereHas('voucher', fn ($q) => $q->whereBetween('voucher_date', [$from->toDateString(), $to->toDateString()]))->sum('amount')) ?? '0.00');
        $writtenOff = Money::toPaisa(Money::normalize((string) WriteOff::query()->where('status', WriteOff::APPROVED)
            ->where('decided_at', '>=', $start)->where('decided_at', '<', $end)->sum('amount')) ?? '0.00');

        $finish = fn (array $list) => collect($list)
            ->map(fn (array $r) => [...$r, 'billed' => Money::fromPaisa($r['billed']), 'collected' => Money::fromPaisa($r['collected'])])
            ->sortByDesc(fn (array $r) => [Money::toPaisa($r['collected']), Money::toPaisa($r['billed'])])
            ->values()->all();

        return [
            'by_doctor' => $finish($rows['doctor']),
            'by_procedure' => $finish($rows['procedure']),
            'by_method' => array_map(fn (int $p) => Money::fromPaisa($p), array_filter($byMethod)),
            'received' => Money::fromPaisa($received),
            'billed' => Money::fromPaisa($billed),
            'discounts' => Money::fromPaisa($discounts),
            'collected' => Money::fromPaisa($collected),
            'opening_collected' => Money::fromPaisa($openingCollected),
            'advances' => Money::fromPaisa(max(0, $received - $allocatedFromRangeReceipts)),
            'refunds' => Money::fromPaisa($refunds),
            'written_off' => Money::fromPaisa($writtenOff),
        ];
    }

    /** @return Collection<string, string> */
    public static function methodLabels(): Collection
    {
        return collect(PaymentMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()]);
    }
}
