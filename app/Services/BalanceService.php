<?php

namespace App\Services;

use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Invoice;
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
        $balance = Money::fromPaisa(Money::toPaisa($total) - Money::toPaisa($paid));

        $status = $invoice->status;
        if ($status->isOwed()) {
            $status = match (true) {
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
            'balance' => $balance,
            'status' => $status,
        ])->save();

        return $invoice;
    }
}
