<?php

namespace App\Actions\Billing;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\User;
use App\Models\WriteOff;
use App\Services\BalanceService;
use App\Support\Audit;
use App\Support\ClosedPeriodGuard;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writing off what a patient will not pay (M07-14).
 *
 *  - Asked for on a bill with something due (refunds.request or refunds.approve — front
 *    desk, manager, accountant): an amount up to what is due (less other write-offs
 *    already waiting) and a reason.
 *  - Approved by refunds.approve (manager, accountant — "Approve refunds and write-offs"):
 *    the amount comes off the bill's balance; a bill with nothing left becomes "Written
 *    off" (not "Paid"). Checked again on approval, in case money came in meanwhile.
 *  - Rejected with a reason. Nothing is deleted; every step is audited.
 */
class WriteOffs
{
    public function __construct(private BalanceService $balances) {}

    public function request(Invoice $invoice, ?string $amount, ?string $reason): WriteOff
    {
        $user = $this->user();
        if (! $user->canAny(['refunds.request', 'refunds.approve'])) {
            throw new AuthorizationException;
        }
        $normal = Money::normalize((string) $amount);
        if ($normal === null || Money::toPaisa($normal) <= 0) {
            throw ValidationException::withMessages(['amount' => __('Enter the amount to write off in taka, e.g. 500.')]);
        }
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['reason' => __('Say why this will not be collected.')]);
        }

        return DB::transaction(function () use ($invoice, $normal, $reason) {
            Patient::query()->whereKey($invoice->patient_id)->lockForUpdate()->first();
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $room = $this->room($invoice);
            if ($room <= 0) {
                throw ValidationException::withMessages(['amount' => __('Nothing is left due on this bill to write off.')]);
            }
            if (Money::toPaisa($normal) > $room) {
                throw ValidationException::withMessages(['amount' => __('At most :amount can be written off on this bill.', ['amount' => Money::format(Money::fromPaisa($room))])]);
            }

            $w = WriteOff::create(['patient_id' => $invoice->patient_id, 'invoice_id' => $invoice->id, 'amount' => $normal, 'reason' => mb_substr($reason, 0, 500)]);
            Audit::record('write_off_requested', $w, 'Write-off of '.Money::format($normal)." asked for on {$invoice->invoice_no}", reason: $reason);

            return $w;
        });
    }

    public function approve(WriteOff $writeOff): WriteOff
    {
        $this->authorize('refunds.approve');
        ClosedPeriodGuard::assertPeriodOpen(today(), 'write_off');

        return DB::transaction(function () use ($writeOff) {
            Patient::query()->whereKey($writeOff->patient_id)->lockForUpdate()->first();
            $w = $this->lockedRequested($writeOff);
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($w->invoice_id);
            if (! in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid], true)
                || Money::toPaisa((string) $w->amount) > Money::toPaisa((string) $invoice->balance)) {
                throw ValidationException::withMessages(['write_off' => __(':no now has only :due due; reject this and ask again for the right amount.', [
                    'no' => $invoice->invoice_no, 'due' => Money::format($invoice->balance),
                ])]);
            }
            $w->forceFill(['status' => WriteOff::APPROVED, 'decided_at' => now(), 'decided_by' => auth()->id()])->save();
            $this->balances->refreshInvoice($invoice);
            Audit::record('write_off_approved', $w, 'Write-off of '.Money::format($w->amount)." approved on {$invoice->invoice_no}", reason: $w->reason);

            return $w;
        });
    }

    public function reject(WriteOff $writeOff, ?string $reason): WriteOff
    {
        $this->authorize('refunds.approve');
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['decision_note' => __('Give a reason.')]);
        }

        return DB::transaction(function () use ($writeOff, $reason) {
            $w = $this->lockedRequested($writeOff);
            $w->forceFill(['status' => WriteOff::REJECTED, 'decided_at' => now(), 'decided_by' => auth()->id(), 'decision_note' => mb_substr($reason, 0, 255)])->save();
            Audit::record('write_off_rejected', $w, 'Write-off of '.Money::format($w->amount).' rejected', reason: $reason);

            return $w;
        });
    }

    /** What can still be asked for: the balance less write-offs already waiting. In paisa. */
    public function room(Invoice $invoice): int
    {
        if (! in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid], true)) {
            return 0;
        }
        $waiting = WriteOff::query()->where('invoice_id', $invoice->id)->where('status', WriteOff::REQUESTED)->sum('amount');

        return Money::toPaisa((string) $invoice->balance) - Money::toPaisa(Money::normalize((string) $waiting) ?? '0.00');
    }

    private function lockedRequested(WriteOff $writeOff): WriteOff
    {
        $w = WriteOff::query()->lockForUpdate()->findOrFail($writeOff->id);
        if ($w->status !== WriteOff::REQUESTED) {
            throw ValidationException::withMessages(['write_off' => __('This write-off was already :status.', ['status' => $w->status])]);
        }

        return $w;
    }

    private function authorize(string $permission): void
    {
        if (! $this->user()->can($permission)) {
            throw new AuthorizationException;
        }
    }

    private function user(): User
    {
        $u = auth()->user();

        return $u instanceof User ? $u : throw new AuthorizationException;
    }
}
