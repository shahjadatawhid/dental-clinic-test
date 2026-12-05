<?php

namespace App\Services;

use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\WriteOff;
use App\Support\Money;

/**
 * Recalculates an invoice's cached totals from its lines and payments. Call it inside the
 * transaction of every change to lines, issue, payments or voids — never edit totals by
 * hand. (M07-06 adds the patient-level balance.)
 *
 *   subtotal       = Σ qty × unit price          (active lines)
 *   discount_total = Σ line discounts             (active lines)
 *   total          = subtotal − discount_total
 *   paid_total     = Σ allocations from issued (not void) receipts
 *   balance        = total − paid_total
 *
 * An issued invoice's status follows its balance: Issued (nothing paid) → Partly paid → Paid.
 */
class BalanceService
{
    /**
     * Where a patient stands:
     *   due    = Σ balances of issued, unpaid bills
     *   credit = money received that is not on any bill and not being refunded
     *            (advances, overpayments) — see freeOnReceipts()
     *   net    = due − credit (what the patient really owes; negative = clinic owes them)
     * Void receipts and void/draft bills don't count. Opening balances are bills (M07-15).
     *
     * @return array{due: string, credit: string, net: string}
     */
    public function forPatient(Patient $patient): array
    {
        $due = Money::add('0.00', ...Invoice::query()
            ->where('patient_id', $patient->id)
            ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value])
            ->pluck('balance')->map(fn ($b) => (string) $b)->all());

        $credit = Money::fromPaisa(array_sum($this->freeOnReceipts($patient->id)));

        return [
            'due' => $due,
            'credit' => $credit,
            'net' => Money::fromPaisa(Money::toPaisa($due) - Money::toPaisa($credit)),
        ];
    }

    /**
     * Money still free on each of a patient's issued receipts, oldest first:
     * amount − what is on bills − what is being or was refunded (M07-13).
     *
     * @return array<int, int> receipt id => paisa (only receipts with something free)
     */
    public function freeOnReceipts(int $patientId): array
    {
        $receipts = Receipt::query()->where('patient_id', $patientId)->where('status', ReceiptStatus::Issued->value)
            ->withSum('allocations', 'amount')
            ->withSum(['refunds' => fn ($q) => $q->holding()], 'amount')
            ->orderBy('receipt_date')->orderBy('id')
            ->get(['id', 'amount', 'receipt_date']);

        $free = [];
        foreach ($receipts as $r) {
            $left = Money::toPaisa((string) $r->amount)
                - Money::toPaisa(Money::normalize((string) ($r->allocations_sum_amount ?? '0')) ?? '0.00')
                - Money::toPaisa(Money::normalize((string) ($r->refunds_sum_amount ?? '0')) ?? '0.00');
            if ($left > 0) {
                $free[$r->id] = $left;
            }
        }

        return $free;
    }

    public function refreshInvoice(Invoice $invoice): Invoice
    {
        $subtotal = '0.00';
        $discount = '0.00';
        foreach ($invoice->items()->where('status', InvoiceItemStatus::Active->value)->get() as $item) {
            $subtotal = Money::add($subtotal, Money::fromPaisa(Money::toPaisa($item->unit_price) * $item->qty));
            $discount = Money::add($discount, $item->discount_amount);
        }
        $total = Money::fromPaisa(Money::toPaisa($subtotal) - Money::toPaisa($discount));

        $paid = Money::add('0.00', ...$invoice->allocations()
            ->whereHas('receipt', fn ($q) => $q->where('status', ReceiptStatus::Issued->value))
            ->pluck('amount')->map(fn ($a) => (string) $a)->all());
        // Approved write-offs (M07-14) come off what is still due.
        $writtenOff = Money::add('0.00', ...WriteOff::query()->where('invoice_id', $invoice->id)->where('status', WriteOff::APPROVED)
            ->pluck('amount')->map(fn ($a) => (string) $a)->all());
        $balance = Money::fromPaisa(Money::toPaisa($total) - Money::toPaisa($paid) - Money::toPaisa($writtenOff));

        $status = $invoice->status;
        if ($status->isOwed()) {
            $status = match (true) {
                Money::toPaisa($balance) <= 0 && Money::toPaisa($writtenOff) > 0 => InvoiceStatus::WrittenOff,
                Money::toPaisa($paid) === 0 && Money::toPaisa($total) > 0 => InvoiceStatus::Issued,
                Money::toPaisa($balance) <= 0 => InvoiceStatus::Paid,
                default => InvoiceStatus::PartiallyPaid,
            };
        }

        $invoice->forceFill([
            'subtotal' => $subtotal,
            'discount_total' => $discount,
            'total' => $total,
            'paid_total' => $paid,
            'written_off_total' => $writtenOff,
            'balance' => $balance,
            'status' => $status,
        ])->save();

        return $invoice;
    }
}
