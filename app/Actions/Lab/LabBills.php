<?php

namespace App\Actions\Lab;

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\LabOrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Models\ExpenseCategory;
use App\Models\Lab;
use App\Models\LabOrder;
use App\Models\LabOrderPayment;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paying a lab (M11-04). The accountant (expenses.create + lab.view_cost) picks orders
 * of one lab whose charge is entered and not yet covered, and writes one draft payment
 * voucher for them (category "Lab bills", paid to the lab's payee). The voucher goes
 * through approve → pay as usual; when it is paid the orders' paid amounts and payment
 * status (unpaid / partial / paid) follow, and a voided voucher counts for nothing.
 * An order is never paid beyond its charge, counting vouchers still waiting.
 */
class LabBills
{
    public function __construct(private PaymentVouchers $vouchers) {}

    /**
     * Orders of a lab with something still to pay: charge − paid − waiting on vouchers.
     *
     * @return Collection<int, array{order: LabOrder, open: string, waiting: string}>
     */
    public function due(Lab $lab): Collection
    {
        return LabOrder::query()->with('patient:id,full_name,patient_code')
            ->where('lab_id', $lab->id)->whereNotNull('cost')->where('payment_status', '!=', 'paid')
            ->where('status', '!=', LabOrderStatus::Cancelled->value)
            ->orderBy('sent_on')->orderBy('id')->get()
            ->map(function (LabOrder $o) {
                $waiting = $this->waiting($o);
                $open = Money::toPaisa((string) $o->cost) - Money::toPaisa((string) $o->paid_total) - $waiting;

                return ['order' => $o, 'open' => Money::fromPaisa(max(0, $open)), 'waiting' => Money::fromPaisa($waiting)];
            })
            ->filter(fn ($row) => Money::toPaisa($row['open']) > 0)
            ->values();
    }

    /**
     * @param  array<int|string, string|null>  $amounts  order id => amount to pay now (blank = all that is open)
     * @param  array{method: string, reference?: string|null, description?: string|null}  $payment
     */
    public function writeVoucher(Lab $lab, array $amounts, array $payment): PaymentVoucher
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('expenses.create') || ! $user->can('lab.view_cost')) {
            throw new AuthorizationException;
        }
        if (! PaymentMethod::tryFrom((string) ($payment['method'] ?? ''))) {
            throw ValidationException::withMessages(['method' => __('Choose how the lab is paid.')]);
        }
        $amounts = array_filter($amounts, fn ($a) => $a !== false);
        if ($amounts === []) {
            throw ValidationException::withMessages(['orders' => __('Choose the orders to pay.')]);
        }

        return DB::transaction(function () use ($lab, $amounts, $payment) {
            $orders = LabOrder::query()->whereIn('id', array_keys($amounts))->where('lab_id', $lab->id)->lockForUpdate()->get()->keyBy('id');
            $lines = [];
            foreach ($amounts as $id => $raw) {
                $order = $orders->get((int) $id) ?? throw ValidationException::withMessages(['orders' => __('Choose orders of this lab.')]);
                if ($order->cost === null || $order->status === LabOrderStatus::Cancelled) {
                    throw ValidationException::withMessages(['orders' => __(':no has no lab charge to pay.', ['no' => $order->order_no])]);
                }
                $open = Money::toPaisa((string) $order->cost) - Money::toPaisa((string) $order->paid_total) - $this->waiting($order);
                $want = trim((string) $raw) === '' ? $open : Money::toPaisa(Money::normalize((string) $raw) ?? throw ValidationException::withMessages(["amounts.{$id}" => __('Enter an amount in taka, e.g. 1500.')]));
                if ($want <= 0 || $want > $open) {
                    throw ValidationException::withMessages(["amounts.{$id}" => __('Up to :amount can be paid on :no.', ['amount' => Money::format(Money::fromPaisa(max(0, $open))), 'no' => $order->order_no])]);
                }
                $lines[$order->id] = $want;
            }

            $category = ExpenseCategory::forCode(ExpenseCategory::LAB)
                ?? throw ValidationException::withMessages(['orders' => __('The "Lab bills" expense category is missing; run the expense category setup.')]);
            $voucher = $this->vouchers->create([
                'payee_id' => $lab->payee_id,
                'expense_category_id' => $category->id,
                'amount' => Money::fromPaisa(array_sum($lines)),
                'method' => $payment['method'],
                'reference' => $payment['reference'] ?? null,
                'description' => $payment['description'] ?? __('Lab bill: :orders', ['orders' => $orders->only(array_keys($lines))->pluck('order_no')->implode(', ')]),
            ], source: $lab);

            foreach ($lines as $orderId => $paisa) {
                LabOrderPayment::create(['lab_order_id' => $orderId, 'payment_voucher_id' => $voucher->id, 'amount' => Money::fromPaisa($paisa)]);
            }

            return $voucher;
        });
    }

    /** A voucher was paid or voided: bring its orders' paid amounts up to date. */
    public function voucherChanged(PaymentVoucher $voucher): void
    {
        $orderIds = LabOrderPayment::query()->where('payment_voucher_id', $voucher->id)->pluck('lab_order_id');
        foreach (LabOrder::query()->whereIn('id', $orderIds)->lockForUpdate()->get() as $order) {
            $paid = Money::toPaisa(Money::normalize((string) LabOrderPayment::query()->where('lab_order_id', $order->id)
                ->whereHas('voucher', fn ($q) => $q->where('status', PaymentVoucherStatus::Paid->value))->sum('amount')) ?? '0.00');
            $cost = Money::toPaisa((string) ($order->cost ?? '0'));
            $order->forceFill([
                'paid_total' => Money::fromPaisa($paid),
                'payment_status' => match (true) {
                    $paid <= 0 => 'unpaid',
                    $paid >= $cost => 'paid',
                    default => 'partial',
                },
            ])->save();
        }
    }

    /** Paisa on vouchers not yet paid or voided (draft, approved). */
    private function waiting(LabOrder $order): int
    {
        return Money::toPaisa(Money::normalize((string) LabOrderPayment::query()->where('lab_order_id', $order->id)
            ->whereHas('voucher', fn ($q) => $q->whereIn('status', [PaymentVoucherStatus::Draft->value, PaymentVoucherStatus::Approved->value]))
            ->sum('amount')) ?? '0.00');
    }
}
