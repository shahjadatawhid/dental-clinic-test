<?php

namespace App\Actions\Billing;

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentMethod;
use App\Enums\RefundStatus;
use App\Models\ExpenseCategory;
use App\Models\Patient;
use App\Models\Receipt;
use App\Models\Refund;
use App\Models\User;
use App\Services\BalanceService;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Giving money back to a patient (M07-13).
 *
 *  - Only money the patient paid that is not on any bill (an advance or overpayment)
 *    can be refunded; money already on a bill is freed first by correcting that bill.
 *  - Asked for (refunds.request — front desk, manager) against the receipt it came in on,
 *    optionally naming the bill it relates to. From that moment the amount is held: it is
 *    no longer the patient's credit, so it can't be refunded twice or used on a bill.
 *  - Approved (refunds.approve — manager, accountant): a draft payment voucher is written
 *    (category "Refund to patient", paid to the patient, by the chosen method). The money
 *    leaves when that voucher is paid (refund → paid); if the voucher is voided the refund
 *    is cancelled and the money is the patient's credit again.
 *  - Rejected with a reason: the money is the patient's credit again.
 * Same locks as taking a payment: the patient first, then their receipts.
 */
class Refunds
{
    public function __construct(private BalanceService $balances, private PaymentVouchers $vouchers) {}

    /** @param  array<string, mixed>  $input  receipt_id, amount, method, reason, invoice_id? */
    public function request(Patient $patient, array $input): Refund
    {
        $this->authorize('refunds.request');
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $raw = $input['amount'] ?? null;
        $input['amount'] = $raw === null ? null : (Money::normalize((string) $raw) ?? 'invalid');

        $data = Validator::make($input, [
            'receipt_id' => ['required', 'integer'],
            'invoice_id' => ['nullable', 'integer', Rule::exists('invoices', 'id')->where('patient_id', $patient->id)],
            'amount' => ['required', 'not_in:invalid', 'numeric', 'gt:0'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'receipt_id.required' => __('Choose the receipt the money came in on.'),
            'amount.*' => __('Enter the amount to give back in taka, e.g. 500.'),
            'reason.*' => __('Say why the money is given back.'),
        ])->validate();

        return DB::transaction(function () use ($patient, $data) {
            Patient::query()->whereKey($patient->id)->lockForUpdate()->first();
            $receipt = Receipt::query()->where('patient_id', $patient->id)->lockForUpdate()->find($data['receipt_id']);
            $free = $receipt === null ? 0 : ($this->balances->freeOnReceipts($patient->id)[$receipt->id] ?? 0);
            if ($receipt === null || $free <= 0) {
                throw ValidationException::withMessages(['receipt_id' => __('Nothing is free to refund on that receipt: its money is on bills or already being refunded.')]);
            }
            if (Money::toPaisa($data['amount']) > $free) {
                throw ValidationException::withMessages(['amount' => __('Only :amount of :no is free to refund.', ['amount' => Money::format(Money::fromPaisa($free)), 'no' => $receipt->voucher_no])]);
            }

            $refund = Refund::create([...$data, 'patient_id' => $patient->id, 'requested_on' => today()->toDateString()]);
            Audit::record('refund_requested', $refund, 'Refund of '.Money::format($refund->amount)." asked for from {$receipt->voucher_no}", reason: $refund->reason);

            return $refund;
        });
    }

    /** Approve: write the draft payment voucher that will pay the money out. */
    public function approve(Refund $refund): Refund
    {
        $this->authorize('refunds.approve');

        return DB::transaction(function () use ($refund) {
            Patient::query()->whereKey($refund->patient_id)->lockForUpdate()->first();
            $refund = $this->lockedRequested($refund);
            $category = ExpenseCategory::forCode(ExpenseCategory::REFUND)
                ?? throw ValidationException::withMessages(['refund' => __('The "Refund to patient" expense category is missing; run the expense category setup.')]);

            $voucher = $this->vouchers->create([
                'payee_name' => $refund->patient->full_name.' ('.$refund->patient->patient_code.')',
                'expense_category_id' => $category->id,
                'amount' => $refund->amount,
                'method' => $refund->method->value,
                'description' => __('Refund from :no — :reason', ['no' => $refund->receipt->voucher_no, 'reason' => $refund->reason]),
            ], source: $refund);

            $refund->forceFill(['status' => RefundStatus::Approved, 'decided_at' => now(), 'decided_by' => auth()->id(), 'payment_voucher_id' => $voucher->id])->save();
            Audit::record('refund_approved', $refund, 'Refund of '.Money::format($refund->amount)." approved; voucher {$voucher->voucher_no}");

            return $refund;
        });
    }

    public function reject(Refund $refund, ?string $reason): Refund
    {
        $this->authorize('refunds.approve');
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['decision_note' => __('Give a reason.')]);
        }

        return DB::transaction(function () use ($refund, $reason) {
            $refund = $this->lockedRequested($refund);
            $refund->forceFill(['status' => RefundStatus::Rejected, 'decided_at' => now(), 'decided_by' => auth()->id(), 'decision_note' => mb_substr($reason, 0, 255)])->save();
            Audit::record('refund_rejected', $refund, 'Refund of '.Money::format($refund->amount).' rejected', reason: $reason);

            return $refund;
        });
    }

    /** Called when its voucher is paid or voided (PaymentVouchers). */
    public function voucherPaid(Refund $refund): void
    {
        $refund->forceFill(['status' => RefundStatus::Paid])->save();
    }

    public function voucherVoided(Refund $refund, string $reason): void
    {
        if (in_array($refund->status, [RefundStatus::Approved, RefundStatus::Paid], true)) {
            $refund->forceFill(['status' => RefundStatus::Cancelled, 'decision_note' => mb_substr(__('Voucher voided: :reason', ['reason' => $reason]), 0, 255)])->save();
            Audit::record('refund_cancelled', $refund, 'Refund cancelled: its voucher was voided', reason: $reason);
        }
    }

    private function lockedRequested(Refund $refund): Refund
    {
        $refund = Refund::query()->with(['patient', 'receipt'])->lockForUpdate()->findOrFail($refund->id);
        if ($refund->status !== RefundStatus::Requested) {
            throw ValidationException::withMessages(['refund' => __('This refund was already :status.', ['status' => mb_strtolower($refund->status->label())])]);
        }

        return $refund;
    }

    private function authorize(string $permission): void
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can($permission)) {
            throw new AuthorizationException;
        }
    }
}
