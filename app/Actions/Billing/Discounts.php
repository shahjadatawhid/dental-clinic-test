<?php

namespace App\Actions\Billing;

use App\Enums\InvoiceItemStatus;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\User;
use App\Services\BalanceService;
use App\Support\Audit;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Discounts on a draft bill (M07-11).
 *
 *  - Per line: an amount in taka or a percentage of the line, with a reason; never more
 *    than the line. 0 removes it.
 *  - On the whole bill: spread over the lines in proportion to their price (the last
 *    line takes the paisa left over), so every line still shows what was charged — the
 *    doctor settlement (M10) works from lines.
 *  - A line discounted by more than setting('billing.discount_approval_percent') needs a
 *    manager (invoices.approve_discount) to approve the bill before it is issued. A
 *    discount given by someone who may approve counts as approved; any later change
 *    clears the approval.
 *  - Every change is in the audit log with its reason.
 */
class Discounts
{
    public function __construct(private BalanceService $balances) {}

    /** @param  array<string, mixed>  $input  amount? | percent?, reason */
    public function onLine(InvoiceItem $item, array $input): Invoice
    {
        $this->authorize('invoices.update');

        return DB::transaction(function () use ($item, $input) {
            $invoice = $this->lockedDraft($item->invoice);
            $item = $invoice->activeItems()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $gross = $this->gross($item);
            [$amount, $reason] = $this->amountAndReason($input, $gross);

            $this->apply($item, $amount, $reason);
            Audit::record('discount', $invoice, "Discount on \"{$item->description}\": ".Money::format($amount), [
                'item_id' => $item->id, 'amount' => $amount, 'line' => Money::fromPaisa($gross),
            ], reason: $reason);

            return $this->afterChange($invoice);
        });
    }

    /** @param  array<string, mixed>  $input  amount? | percent?, reason */
    public function onBill(Invoice $invoice, array $input): Invoice
    {
        $this->authorize('invoices.update');

        return DB::transaction(function () use ($invoice, $input) {
            $invoice = $this->lockedDraft($invoice);
            $items = $invoice->activeItems()->lockForUpdate()->orderBy('id')->get();
            $gross = $items->sum(fn (InvoiceItem $i) => $this->gross($i));
            if ($items->isEmpty() || $gross === 0) {
                throw ValidationException::withMessages(['amount' => __('Add lines with a price before giving a discount.')]);
            }
            [$amount, $reason] = $this->amountAndReason($input, $gross);

            // Spread in proportion to each line's price; the last line takes the rest.
            $total = Money::toPaisa($amount);
            $left = $total;
            foreach ($items->values() as $i => $item) {
                $share = $i === $items->count() - 1 ? $left : intdiv($total * $this->gross($item), $gross);
                $share = min($share, $this->gross($item));
                $left -= $share;
                $this->apply($item, Money::fromPaisa($share), $total === 0 ? null : $reason);
            }
            Audit::record('discount', $invoice, 'Discount on the whole bill: '.Money::format($amount), [
                'amount' => $amount, 'subtotal' => Money::fromPaisa($gross),
            ], reason: $reason);

            return $this->afterChange($invoice);
        });
    }

    /** A manager approves the discounts on a draft bill. */
    public function approve(Invoice $invoice): Invoice
    {
        $this->authorize('invoices.approve_discount');

        return DB::transaction(function () use ($invoice) {
            $invoice = $this->lockedDraft($invoice);
            if (! $this->needsApproval($invoice)) {
                throw ValidationException::withMessages(['discount' => __('This bill has no discount that needs approval.')]);
            }
            $this->markApproved($invoice);
            Audit::record('discount_approved', $invoice, 'Discount approved: '.Money::format($invoice->discount_total), [
                'discount_total' => $invoice->discount_total, 'largest_percent' => $this->largestPercent($invoice),
            ]);

            return $invoice;
        });
    }

    /** Some line is discounted beyond the limit and nobody who may approve has done so. */
    public function needsApproval(Invoice $invoice): bool
    {
        return $invoice->discount_approved_by === null && $this->largestPercent($invoice) > $this->limit();
    }

    /** The biggest discount on any line, as a percentage of that line. */
    public function largestPercent(Invoice $invoice): float
    {
        return (float) $invoice->activeItems()->get()
            ->map(fn (InvoiceItem $i) => $this->gross($i) === 0 ? 0 : Money::toPaisa($i->discount_amount) * 100 / $this->gross($i))
            ->max();
    }

    public function limit(): float
    {
        return (float) setting('billing.discount_approval_percent');
    }

    /** @param  array<string, mixed>  $input @return array{0: string, 1: string|null} */
    private function amountAndReason(array $input, int $grossPaisa): array
    {
        $rawPercent = trim((string) ($input['percent'] ?? ''));
        $rawAmount = trim((string) ($input['amount'] ?? ''));
        if ($rawPercent !== '') {
            if (! is_numeric($rawPercent) || (float) $rawPercent < 0 || (float) $rawPercent > 100) {
                throw ValidationException::withMessages(['percent' => __('Enter a percentage from 0 to 100.')]);
            }
            $paisa = (int) round($grossPaisa * (float) $rawPercent / 100);
        } else {
            $normal = Money::normalize($rawAmount === '' ? '0' : $rawAmount);
            if ($normal === null || Money::toPaisa($normal) < 0) {
                throw ValidationException::withMessages(['amount' => __('Enter the discount in taka, e.g. 500.')]);
            }
            $paisa = Money::toPaisa($normal);
        }
        if ($paisa > $grossPaisa) {
            throw ValidationException::withMessages(['amount' => __('The discount cannot be more than :amount.', ['amount' => Money::format(Money::fromPaisa($grossPaisa))])]);
        }

        $reason = trim((string) ($input['reason'] ?? ''));
        if ($paisa > 0 && mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => __('Say why the discount is given (kept with the bill).')]);
        }

        return [Money::fromPaisa($paisa), $paisa > 0 ? mb_substr($reason, 0, 255) : null];
    }

    private function apply(InvoiceItem $item, string $amount, ?string $reason): void
    {
        $item->forceFill([
            'discount_amount' => $amount,
            'discount_reason' => $reason,
            'discount_approved_by' => null,
            'line_total' => Money::fromPaisa($this->gross($item) - Money::toPaisa($amount)),
        ])->save();
    }

    /** Any change clears the approval — unless the person changing it may approve. */
    private function afterChange(Invoice $invoice): Invoice
    {
        $invoice->forceFill(['discount_approved_by' => null, 'discount_approved_at' => null])->save();
        $invoice = $this->balances->refreshInvoice($invoice);
        if ($this->user()->can('invoices.approve_discount') && $this->largestPercent($invoice) > $this->limit()) {
            $this->markApproved($invoice);
        }

        return $invoice;
    }

    private function markApproved(Invoice $invoice): void
    {
        $invoice->forceFill(['discount_approved_by' => auth()->id(), 'discount_approved_at' => now()])->save();
        $invoice->items()->where('status', InvoiceItemStatus::Active->value)->where('discount_amount', '>', 0)
            ->update(['discount_approved_by' => auth()->id()]);
    }

    private function gross(InvoiceItem $item): int
    {
        return Money::toPaisa($item->unit_price) * $item->qty;
    }

    private function lockedDraft(Invoice $invoice): Invoice
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
        if (! $invoice->isDraft()) {
            throw ValidationException::withMessages(['amount' => __('This bill has been issued; discounts can no longer change.')]);
        }

        return $invoice;
    }

    private function authorize(string $permission): void
    {
        if (! $this->user()->can($permission)) {
            throw new AuthorizationException;
        }
    }

    private function user(): User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : throw new AuthorizationException;
    }
}
