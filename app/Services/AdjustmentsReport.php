<?php

namespace App\Services;

use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentVoucherStatus;
use App\Enums\ReceiptStatus;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentVoucher;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\User;
use App\Models\WriteOff;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Everything that reduced or cancelled money in a date range (M13-07), for the manager to
 * look over: discounts on bills issued, refunds and write-offs asked for, and bills,
 * receipts and payment vouchers voided — each with its reason and the people involved,
 * plus a per-person summary to spot anything unusual.
 *
 * @phpstan-type Person array{name: string, discounts: int, discount_total: int, voids: int, void_total: int, refunds: int, write_offs: int}
 * @phpstan-type Line array{date: CarbonInterface, ref: string, url: string|null, patient: string|null, amount: string, reason: string|null, by: string|null, status: string|null, note: string|null}
 */
class AdjustmentsReport
{
    public const MAX_DAYS = 366;

    /**
     * @return array{
     *   discounts: list<Line>, refunds: list<Line>, write_offs: list<Line>, voids: list<Line>,
     *   totals: array{discounts: string, refunds: string, write_offs: string, voids: string},
     *   people: list<array{name: string, discounts: int, discount_total: string, voids: int, void_total: string, refunds: int, write_offs: int}>,
     * }
     */
    public function between(CarbonInterface $from, CarbonInterface $to): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->addDay()->startOfDay();
        $names = User::query()->pluck('name', 'id');
        $name = fn (?int $id) => $id ? ($names[$id] ?? '#'.$id) : null;
        $people = [];

        // Discounts on bills issued in the range — by whoever issued the bill (the person
        // who put it out with the discount), approver noted.
        $discounts = [];
        foreach (InvoiceItem::query()->with('invoice.patient:id,full_name')
            ->where('status', InvoiceItemStatus::Active->value)->where('discount_amount', '>', 0)
            ->whereHas('invoice', fn ($q) => $q->where('issued_at', '>=', $start)->where('issued_at', '<', $end)->where('status', '!=', InvoiceStatus::Draft->value))
            ->orderBy('invoice_id')->get() as $i) {
            $by = $name($i->invoice->issued_by);
            $discounts[] = $this->line($i->invoice->issued_at ?? $i->invoice->invoice_date, (string) $i->invoice->invoice_no, route('billing.invoice', $i->invoice_id),
                $i->invoice->patient->full_name, (string) $i->discount_amount, $i->discount_reason, $by, null,
                $i->description.($i->discount_approved_by ? ' · '.__('approved by :name', ['name' => $name($i->discount_approved_by)]) : ''));
            $this->tally($people, $by, 'discounts', Money::toPaisa((string) $i->discount_amount));
        }

        $refunds = [];
        foreach (Refund::query()->with(['patient:id,full_name', 'receipt:id,voucher_no'])
            ->whereBetween('requested_on', [$from->toDateString(), $to->toDateString()])->orderBy('id')->get() as $r) {
            $by = $name($r->created_by);
            $refunds[] = $this->line($r->requested_on, $r->receipt->voucher_no, route('billing.refunds'), $r->patient->full_name, (string) $r->amount, $r->reason, $by,
                $r->status->label(), $r->decided_by ? __('decided by :name', ['name' => $name($r->decided_by)]).($r->decision_note ? ' — '.$r->decision_note : '') : null);
            $this->tally($people, $by, 'refunds');
        }

        $writeOffs = [];
        foreach (WriteOff::query()->with(['patient:id,full_name', 'invoice:id,invoice_no'])
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)->orderBy('id')->get() as $w) {
            $by = $name($w->created_by);
            $writeOffs[] = $this->line($w->created_at, (string) $w->invoice->invoice_no, route('billing.invoice', $w->invoice_id), $w->patient->full_name, (string) $w->amount, $w->reason, $by,
                __(ucfirst($w->status)), $w->decided_by ? __('decided by :name', ['name' => $name($w->decided_by)]).($w->decision_note ? ' — '.$w->decision_note : '') : null);
            $this->tally($people, $by, 'write_offs');
        }

        $voids = [];
        foreach (Invoice::query()->with('patient:id,full_name')->where('status', InvoiceStatus::Void->value)
            ->where('voided_at', '>=', $start)->where('voided_at', '<', $end)->get() as $inv) {
            $by = $name($inv->voided_by);
            $voids[] = $this->line($inv->voided_at, __('Bill :no', ['no' => $inv->invoice_no ?? __('draft')]), route('billing.invoice', $inv), $inv->patient->full_name, (string) $inv->total, $inv->void_reason, $by, null, null);
            $this->tally($people, $by, 'voids', Money::toPaisa((string) $inv->total));
        }
        foreach (Receipt::query()->with('patient:id,full_name')->where('status', ReceiptStatus::Void->value)
            ->where('voided_at', '>=', $start)->where('voided_at', '<', $end)->get() as $rc) {
            $by = $name($rc->voided_by);
            $voids[] = $this->line($rc->voided_at, __('Receipt :no', ['no' => $rc->voucher_no]), route('billing.receipt.print', $rc), $rc->patient->full_name, (string) $rc->amount, $rc->void_reason, $by, null,
                __('received by :name', ['name' => $name($rc->received_by) ?? '?']));
            $this->tally($people, $by, 'voids', Money::toPaisa((string) $rc->amount));
        }
        foreach (PaymentVoucher::query()->where('status', PaymentVoucherStatus::Void->value)
            ->where('voided_at', '>=', $start)->where('voided_at', '<', $end)->get() as $pv) {
            $by = $name($pv->voided_by);
            $voids[] = $this->line($pv->voided_at, __('Voucher :no', ['no' => $pv->voucher_no]), route('expenses.voucher', $pv), $pv->payee_name, (string) $pv->amount, $pv->void_reason, $by, null, null);
            $this->tally($people, $by, 'voids', Money::toPaisa((string) $pv->amount));
        }
        usort($voids, fn ($a, $b) => $a['date'] <=> $b['date']);

        $sum = fn (array $lines) => Money::add('0.00', ...array_column($lines, 'amount'));

        return [
            'discounts' => $discounts,
            'refunds' => $refunds,
            'write_offs' => $writeOffs,
            'voids' => $voids,
            'totals' => ['discounts' => $sum($discounts), 'refunds' => $sum($refunds), 'write_offs' => $sum($writeOffs), 'voids' => $sum($voids)],
            'people' => array_values(array_map(fn (array $p) => [...$p, 'discount_total' => Money::fromPaisa($p['discount_total']), 'void_total' => Money::fromPaisa($p['void_total'])],
                collect($people)->sortByDesc(fn ($p) => $p['voids'] + $p['discounts'])->all())),
        ];
    }

    /**
     * Counts one adjustment against the person who made it.
     *
     * @param  array<string, Person>  $people
     * @param  'discounts'|'voids'|'refunds'|'write_offs'  $field
     *
     * @param-out array<string, Person>  $people
     */
    private function tally(array &$people, ?string $who, string $field, int $paisa = 0): void
    {
        if ($who === null) {
            return;
        }
        $p = $people[$who] ?? ['name' => $who, 'discounts' => 0, 'discount_total' => 0, 'voids' => 0, 'void_total' => 0, 'refunds' => 0, 'write_offs' => 0];
        match ($field) {
            'discounts' => [$p['discounts']++, $p['discount_total'] += $paisa],
            'voids' => [$p['voids']++, $p['void_total'] += $paisa],
            'refunds' => $p['refunds']++,
            'write_offs' => $p['write_offs']++,
        };
        $people[$who] = $p;
    }

    /** @return Line */
    private function line(CarbonInterface $date, string $ref, ?string $url, ?string $patient, string $amount, ?string $reason, ?string $by, ?string $status, ?string $note): array
    {
        return compact('date', 'ref', 'url', 'patient', 'amount', 'reason', 'by', 'status', 'note');
    }
}
