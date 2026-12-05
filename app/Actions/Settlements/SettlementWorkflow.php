<?php

namespace App\Actions\Settlements;

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PayeeType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Enums\SettlementStatus;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use App\Models\Settlement;
use App\Models\User;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A statement after its draft stage (M10-05):
 *
 *   draft ──approve──▶ approved ──voucher paid──▶ paid
 *     └────────void (reason)─────┘
 *
 *  - Approve (settlements.approve): the figures are frozen.
 *  - Write the payment voucher (settlements.create): a draft voucher for the payable amount,
 *    category "Doctor settlement", payee the doctor; it is approved and paid like any other
 *    voucher. When it is paid the statement is paid; if a paid voucher is voided, the
 *    statement is approved (unpaid) again.
 *  - Void (settlements.create for drafts, settlements.approve once approved), with a reason,
 *    only while no live voucher pays it.
 */
class SettlementWorkflow
{
    public function __construct(private PaymentVouchers $vouchers) {}

    public function approve(Settlement $settlement): Settlement
    {
        $this->authorize('settlements.approve');

        return DB::transaction(function () use ($settlement) {
            $settlement = $this->locked($settlement, SettlementStatus::Draft, __('Only a draft can be approved.'));
            $settlement->forceFill(['status' => SettlementStatus::Approved, 'approved_at' => now(), 'approved_by' => auth()->id()])->save();
            Audit::record('approved', $settlement, 'Statement '.$settlement->settlement_no.' approved', ['payable' => $settlement->payable]);

            return $settlement;
        });
    }

    /** @param array{method: string, reference?: string|null} $payment */
    public function writeVoucher(Settlement $settlement, array $payment): PaymentVoucher
    {
        $this->authorize('settlements.create');
        if (! in_array($payment['method'], array_column(PaymentMethod::cases(), 'value'), true)) {
            throw ValidationException::withMessages(['method' => __('Choose how the doctor is paid.')]);
        }

        return DB::transaction(function () use ($settlement, $payment) {
            $settlement = $this->locked($settlement, SettlementStatus::Approved, __('Approve the statement before paying it.'));
            if (Money::toPaisa((string) $settlement->payable) <= 0) {
                throw ValidationException::withMessages(['method' => __('Nothing is payable on this statement.')]);
            }
            if ($this->liveVoucher($settlement) !== null) {
                throw ValidationException::withMessages(['method' => __('A payment voucher for this statement already exists.')]);
            }
            $category = ExpenseCategory::forCode(ExpenseCategory::SETTLEMENT)
                ?? throw ValidationException::withMessages(['method' => __('The "Doctor settlement" expense category is missing; run the expense category setup.')]);
            $doctor = $settlement->doctor;
            $payee = Payee::query()->firstOrCreate(['type' => PayeeType::Doctor->value, 'name' => $doctor->name], ['phone' => $doctor->staff->phone]);

            $voucher = $this->vouchers->create([
                'payee_id' => $payee->id,
                'expense_category_id' => $category->id,
                'amount' => $settlement->payable,
                'method' => $payment['method'],
                'reference' => $payment['reference'] ?? null,
                'description' => __('Settlement :no for :period', ['no' => $settlement->settlement_no, 'period' => $settlement->periodLabel()]),
            ], source: $settlement);
            $settlement->forceFill(['payment_voucher_id' => $voucher->id])->save();
            Audit::record('voucher_written', $settlement, 'Voucher '.$voucher->voucher_no.' written for '.$settlement->settlement_no);

            return $voucher;
        });
    }

    public function void(Settlement $settlement, string $reason): Settlement
    {
        $settlement = Settlement::query()->findOrFail($settlement->id);
        $this->authorize($settlement->isDraft() ? 'settlements.create' : 'settlements.approve');
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessages(['void_reason' => __('Say why the statement is voided (at least 5 characters).')]);
        }

        return DB::transaction(function () use ($settlement, $reason) {
            $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);
            if (in_array($settlement->status, [SettlementStatus::Void, SettlementStatus::Paid], true)) {
                throw ValidationException::withMessages(['void_reason' => $settlement->status === SettlementStatus::Paid
                    ? __('This statement is paid. Void its payment voucher first.')
                    : __('This statement is already void.')]);
            }
            $live = $this->liveVoucher($settlement);
            if ($live !== null) {
                throw ValidationException::withMessages(['void_reason' => __('Payment voucher :no is still open for this statement. Void it first.', ['no' => $live->voucher_no])]);
            }
            $settlement->forceFill(['status' => SettlementStatus::Void, 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => mb_substr($reason, 0, 255)])->save();
            Audit::record('voided', $settlement, 'Statement '.$settlement->settlement_no.' voided', reason: $reason);

            return $settlement;
        });
    }

    /** Called by PaymentVouchers when a voucher with this statement as its source is paid. */
    public function voucherPaid(Settlement $settlement, PaymentVoucher $voucher): void
    {
        $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);
        if ($settlement->status === SettlementStatus::Approved && $settlement->payment_voucher_id === $voucher->id) {
            $settlement->forceFill(['status' => SettlementStatus::Paid])->save();
            Audit::record('paid', $settlement, 'Statement '.$settlement->settlement_no.' paid by '.$voucher->voucher_no);
        }
    }

    /** Called by PaymentVouchers when such a voucher is voided: the statement is unpaid again. */
    public function voucherVoided(Settlement $settlement, PaymentVoucher $voucher): void
    {
        $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);
        if ($settlement->payment_voucher_id !== $voucher->id) {
            return;
        }
        $settlement->forceFill(['payment_voucher_id' => null, 'status' => $settlement->status === SettlementStatus::Paid ? SettlementStatus::Approved : $settlement->status])->save();
        Audit::record('unpaid', $settlement, 'Voucher '.$voucher->voucher_no.' voided; '.$settlement->settlement_no.' is unpaid again');
    }

    private function liveVoucher(Settlement $settlement): ?PaymentVoucher
    {
        return $settlement->payment_voucher_id === null ? null
            : PaymentVoucher::query()->whereKey($settlement->payment_voucher_id)->where('status', '!=', PaymentVoucherStatus::Void->value)->first();
    }

    private function locked(Settlement $settlement, SettlementStatus $expected, string $message): Settlement
    {
        $settlement = Settlement::query()->lockForUpdate()->findOrFail($settlement->id);
        if ($settlement->status !== $expected) {
            throw ValidationException::withMessages(['status' => $message]);
        }

        return $settlement;
    }

    private function authorize(string $permission): void
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can($permission)) {
            throw new AuthorizationException;
        }
    }

    /** @return array<string, string> method => label */
    public static function methods(): array
    {
        $methods = [];
        foreach (PaymentMethod::cases() as $m) {
            $methods[$m->value] = $m->label();
        }

        return $methods;
    }
}
