<?php

namespace App\Actions\Billing;

use App\Enums\InvoiceStatus;
use App\Enums\ReceiptStatus;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\User;
use App\Services\BalanceService;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Use a patient's advance (money received but not on any bill yet) to pay bills (M07-12).
 *
 *  - The oldest money is used first: receipts by date, each up to what it still has free.
 *  - Onto the chosen bill, or the oldest unpaid bills first; never beyond what is due.
 *  - No new money comes in: the receipts keep their date and the day's cash is unchanged,
 *    only which bill the money counts against.
 *  - Same locks as taking a payment: the patient first, then their receipts and bills.
 */
class ApplyCredit
{
    public function __construct(private BalanceService $balances) {}

    /** @return string the amount applied */
    public function handle(Patient $patient, ?Invoice $invoice = null, ?string $amount = null): string
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('payments.create')) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($patient, $invoice, $amount) {
            Patient::query()->whereKey($patient->id)->lockForUpdate()->first();

            // Receipts with money not yet on a bill, oldest first; $free[i] = paisa left on $sources[i].
            $sources = [];
            $free = [];
            foreach (Receipt::query()->where('patient_id', $patient->id)->where('status', ReceiptStatus::Issued->value)
                ->withSum('allocations', 'amount')
                ->orderBy('receipt_date')->orderBy('id')->lockForUpdate()->get() as $r) {
                $left = Money::toPaisa((string) $r->amount) - Money::toPaisa(Money::normalize((string) ($r->allocations_sum_amount ?? '0')) ?? '0.00');
                if ($left > 0) {
                    $sources[] = $r;
                    $free[] = $left;
                }
            }
            $credit = array_sum($free);
            if ($sources === []) {
                throw ValidationException::withMessages(['credit' => __(':name has no advance to use.', ['name' => $patient->full_name])]);
            }

            $bills = Invoice::query()->where('patient_id', $patient->id)
                ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value])
                ->when($invoice, fn ($q) => $q->whereKey($invoice->id))
                ->orderBy('invoice_date')->orderBy('id')->lockForUpdate()->get();
            if ($bills->isEmpty()) {
                throw ValidationException::withMessages(['credit' => $invoice ? __('This bill has nothing due.') : __('There is no unpaid bill to use the advance on.')]);
            }

            $want = $credit;
            if ($amount !== null && trim($amount) !== '') {
                $normal = Money::normalize($amount);
                if ($normal === null || Money::toPaisa($normal) <= 0) {
                    throw ValidationException::withMessages(['credit' => __('Enter an amount in taka, e.g. 500.')]);
                }
                if (Money::toPaisa($normal) > $credit) {
                    throw ValidationException::withMessages(['credit' => __('Only :amount of advance is available.', ['amount' => Money::format(Money::fromPaisa($credit))])]);
                }
                $want = Money::toPaisa($normal);
            }

            $applied = 0;
            $r = 0;
            foreach ($bills as $bill) {
                $due = Money::toPaisa((string) $bill->balance);
                while ($due > 0 && $want > 0 && $r < count($sources)) {
                    $part = min($due, $want, $free[$r]);
                    $this->allocate($sources[$r], $bill, $part);
                    $due -= $part;
                    $want -= $part;
                    $applied += $part;
                    $free[$r] -= $part;
                    if ($free[$r] === 0) {
                        $r++;
                    }
                }
                $this->balances->refreshInvoice($bill);
                if ($want === 0) {
                    break;
                }
            }

            $total = Money::fromPaisa($applied);
            Audit::record('credit_applied', $patient, 'Advance of '.Money::format($total).' used on '.$bills->pluck('invoice_no')->filter()->implode(', '), [
                'amount' => $total, 'invoices' => $bills->pluck('invoice_no')->all(),
            ]);

            return $total;
        });
    }

    /** The receipt may already pay part of this bill: add to that line. */
    private function allocate(Receipt $receipt, Invoice $bill, int $paisa): void
    {
        $existing = PaymentAllocation::query()->where('receipt_id', $receipt->id)->where('invoice_id', $bill->id)->lockForUpdate()->first();
        if ($existing !== null) {
            $existing->forceFill(['amount' => Money::fromPaisa(Money::toPaisa((string) $existing->amount) + $paisa)])->save();

            return;
        }
        PaymentAllocation::create(['receipt_id' => $receipt->id, 'invoice_id' => $bill->id, 'amount' => Money::fromPaisa($paisa)]);
    }
}
