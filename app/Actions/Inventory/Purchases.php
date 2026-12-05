<?php

namespace App\Actions\Inventory;

use App\Actions\Expenses\PaymentVouchers;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVoucherStatus;
use App\Enums\SequenceSeries;
use App\Models\ExpenseCategory;
use App\Models\InventoryItem;
use App\Models\Payee;
use App\Models\PaymentVoucher;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\User;
use App\Services\NumberSequenceService;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Purchases from suppliers (M12-03; inventory.manage + inventory.adjust): one supplier bill,
 * every line received into its own stock batch (through StockMovements, so expiry rules and
 * locking are the same), and a draft payment voucher (category "Purchases") for the total,
 * which the accountant approves and pays as usual. A voided voucher can be written again.
 */
class Purchases
{
    public function __construct(
        private StockMovements $stock,
        private PaymentVouchers $vouchers,
        private NumberSequenceService $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $input  payee_id, supplier_bill_no?, purchased_on?, notes?, method,
     *                                       lines: list<array{item_id: int|string, qty: string, unit_cost: string, batch_no?: string|null, expiry_on?: string|null}>
     */
    public function record(array $input): Purchase
    {
        $this->authorize();
        $payee = Payee::query()->whereKey((int) ($input['payee_id'] ?? 0))->where('is_active', true)->first()
            ?? throw ValidationException::withMessages(['payee_id' => __('Choose the supplier.')]);
        $method = PaymentMethod::tryFrom((string) ($input['method'] ?? ''))
            ?? throw ValidationException::withMessages(['method' => __('Choose how the supplier will be paid.')]);
        $on = isset($input['purchased_on']) && $input['purchased_on'] !== '' ? Carbon::parse($input['purchased_on']) : today();
        if ($on->isFuture()) {
            throw ValidationException::withMessages(['purchased_on' => __('It can\'t be bought in the future.')]);
        }
        $billNo = trim((string) ($input['supplier_bill_no'] ?? '')) ?: null;
        if ($billNo !== null && Purchase::query()->where('payee_id', $payee->id)->where('supplier_bill_no', $billNo)->exists()) {
            throw ValidationException::withMessages(['supplier_bill_no' => __('Bill :no from :supplier is already entered.', ['no' => $billNo, 'supplier' => $payee->name])]);
        }

        $lines = [];
        foreach (array_values((array) ($input['lines'] ?? [])) as $i => $line) {
            if (trim((string) ($line['item_id'] ?? '')) === '' && trim((string) ($line['qty'] ?? '')) === '') {
                continue; // an empty row on the form
            }
            $item = InventoryItem::query()->whereKey((int) ($line['item_id'] ?? 0))->where('is_active', true)->first()
                ?? throw ValidationException::withMessages(["lines.{$i}.item_id" => __('Choose the item.')]);
            $cost = Money::normalize((string) ($line['unit_cost'] ?? ''));
            if ($cost === null) {
                throw ValidationException::withMessages(["lines.{$i}.unit_cost" => __('Enter the price per :unit.', ['unit' => __($item->unit)])]);
            }
            $qty = str_replace(',', '', trim((string) ($line['qty'] ?? '')));
            if (! is_numeric($qty) || (float) $qty <= 0) {
                throw ValidationException::withMessages(["lines.{$i}.qty" => __('Enter a quantity above zero.')]);
            }
            $lines[$i] = ['item' => $item, 'qty' => $qty, 'cost' => $cost, 'total' => (int) round((float) $qty * Money::toPaisa($cost)),
                'batch_no' => trim((string) ($line['batch_no'] ?? '')) ?: null, 'expiry_on' => trim((string) ($line['expiry_on'] ?? '')) ?: null];
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => __('Add at least one item.')]);
        }
        $total = array_sum(array_column($lines, 'total'));

        return DB::transaction(function () use ($input, $payee, $method, $on, $billNo, $lines, $total) {
            $purchase = new Purchase([
                'payee_id' => $payee->id,
                'supplier_bill_no' => $billNo,
                'purchased_on' => $on->toDateString(),
                'total' => Money::fromPaisa($total),
                'notes' => trim((string) ($input['notes'] ?? '')) ?: null,
            ]);
            $purchase->purchase_no = $this->numbers->next(SequenceSeries::Purchase, $on);
            $purchase->save();

            foreach ($lines as $i => $line) {
                try {
                    $move = $this->stock->receive($line['item'], [
                        'qty' => $line['qty'], 'unit_cost' => $line['cost'], 'batch_no' => $line['batch_no'], 'expiry_on' => $line['expiry_on'],
                        'received_on' => $on->toDateString(), 'reason' => $purchase->purchase_no, 'purchase_id' => $purchase->id,
                    ]);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $f) => ["lines.{$i}.".($f === 'received_on' ? 'item_id' : $f) => $m])->all());
                }
                PurchaseItem::create([
                    'purchase_id' => $purchase->id, 'inventory_item_id' => $line['item']->id, 'stock_batch_id' => $move->stock_batch_id,
                    'qty' => $move->qty, 'unit_cost' => $line['cost'], 'line_total' => Money::fromPaisa($line['total']),
                    'batch_no' => $line['batch_no'], 'expiry_on' => $line['expiry_on'],
                ]);
            }

            if ($total > 0) {
                $this->attachVoucher($purchase, $method, $input['reference'] ?? null);
            }

            return $purchase->fresh(['items.item', 'voucher', 'payee']) ?? $purchase;
        });
    }

    /** The voucher was voided (wrong amount, wrong method): write a new draft for the purchase. */
    public function writeVoucher(Purchase $purchase, string $method, ?string $reference = null): PaymentVoucher
    {
        $this->authorize();
        $method = PaymentMethod::tryFrom($method) ?? throw ValidationException::withMessages(['method' => __('Choose how the supplier will be paid.')]);

        return DB::transaction(function () use ($purchase, $method, $reference) {
            $purchase = Purchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($purchase->voucher !== null && $purchase->voucher->status !== PaymentVoucherStatus::Void) {
                throw ValidationException::withMessages(['method' => __(':no already has voucher :pv.', ['no' => $purchase->purchase_no, 'pv' => $purchase->voucher->voucher_no])]);
            }
            if (Money::toPaisa((string) $purchase->total) <= 0) {
                throw ValidationException::withMessages(['method' => __('Nothing to pay on this purchase.')]);
            }

            return $this->attachVoucher($purchase, $method, $reference);
        });
    }

    private function attachVoucher(Purchase $purchase, PaymentMethod $method, mixed $reference): PaymentVoucher
    {
        $category = ExpenseCategory::forCode(ExpenseCategory::PURCHASE)
            ?? throw ValidationException::withMessages(['method' => __('The "Purchases" expense category is missing; run the expense category setup.')]);
        $voucher = $this->vouchers->create([
            'payee_id' => $purchase->payee_id,
            'expense_category_id' => $category->id,
            'amount' => (string) $purchase->total,
            'method' => $method->value,
            'reference' => is_string($reference) && trim($reference) !== '' ? trim($reference) : null,
            'description' => $purchase->supplier_bill_no
                ? __('Purchase :no (bill :bill)', ['no' => $purchase->purchase_no, 'bill' => $purchase->supplier_bill_no])
                : __('Purchase :no', ['no' => $purchase->purchase_no]),
        ], source: $purchase);
        $purchase->forceFill(['payment_voucher_id' => $voucher->id])->save();

        return $voucher;
    }

    private function authorize(): User
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('inventory.manage') || ! $user->can('inventory.adjust')) {
            throw new AuthorizationException;
        }

        return $user;
    }
}
