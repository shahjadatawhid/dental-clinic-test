<?php

namespace App\Actions\Billing;

use App\Enums\BillingStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\Visit;
use App\Services\BalanceService;
use App\Support\Audit;
use App\Support\ClosedPeriodGuard;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancelling money records. Nothing is deleted and numbers are never reused: the record
 * stays, marked void, with who, when and why.
 *
 *  - Void a receipt: its money no longer counts; every bill it paid gets that amount due
 *    again (the allocation rows stay for the history).
 *  - Void a bill: only when nothing is paid on it (void those receipts first). Its
 *    treatments become billable again, so the visit goes back to "ready for billing".
 *
 * (A closed day/period will need the reopen permission — M09.)
 */
class VoidBilling
{
    public function __construct(private BalanceService $balances) {}

    public function receipt(Receipt $receipt, ?string $reason): Receipt
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($receipt, $reason) {
            // Lock order as in RecordPayment: patient, then the money rows.
            Patient::query()->whereKey($receipt->patient_id)->lockForUpdate()->first();
            $receipt = Receipt::query()->lockForUpdate()->findOrFail($receipt->id);
            ClosedPeriodGuard::assertOpen($receipt->receipt_date, 'void_reason');
            if ($receipt->status === ReceiptStatus::Void) {
                throw ValidationException::withMessages(['void_reason' => __(':no is already void.', ['no' => $receipt->voucher_no])]);
            }
            if ($receipt->refunds()->holding()->exists()) {
                throw ValidationException::withMessages(['void_reason' => __('Money from :no is being refunded. Reject or cancel that refund first.', ['no' => $receipt->voucher_no])]);
            }

            $receipt->forceFill([
                'status' => ReceiptStatus::Void, 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason,
            ])->save();

            $invoices = Invoice::query()->whereIn('id', $receipt->allocations()->pluck('invoice_id'))->lockForUpdate()->get();
            foreach ($invoices as $invoice) {
                $this->balances->refreshInvoice($invoice);
            }

            Audit::record('voided', $receipt, "Receipt {$receipt->voucher_no} voided", [
                'amount' => $receipt->amount, 'bills' => $invoices->pluck('invoice_no')->all(),
            ], reason: $reason);

            return $receipt;
        });
    }

    public function invoice(Invoice $invoice, ?string $reason): Invoice
    {
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($invoice, $reason) {
            Patient::query()->whereKey($invoice->patient_id)->lockForUpdate()->first();
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status === InvoiceStatus::Void) {
                throw ValidationException::withMessages(['void_reason' => __('This bill is already void.')]);
            }
            ClosedPeriodGuard::assertPeriodOpen($invoice->invoice_date, 'void_reason');
            $this->balances->refreshInvoice($invoice);
            if (Money::toPaisa($invoice->paid_total) > 0) {
                throw ValidationException::withMessages(['void_reason' => __(':paid has been paid on this bill. Void those receipts first.', ['paid' => Money::format($invoice->paid_total)])]);
            }

            $invoice->forceFill([
                'status' => InvoiceStatus::Void, 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => $reason,
            ])->save();

            // Its treatments can be billed again.
            if ($invoice->visit_id !== null) {
                Visit::query()->whereKey($invoice->visit_id)
                    ->where('billing_status', BillingStatus::Billed->value)
                    ->update(['billing_status' => BillingStatus::Ready->value]);
            }

            Audit::record('voided', $invoice, 'Bill '.($invoice->invoice_no ?? 'draft').' voided', ['total' => $invoice->total], reason: $reason);

            return $invoice;
        });
    }

    private function reason(?string $reason): string
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['void_reason' => __('Say why it is being voided.')]);
        }

        return mb_substr($reason, 0, 255);
    }
}
