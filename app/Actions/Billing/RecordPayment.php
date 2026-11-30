<?php

namespace App\Actions\Billing;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\SequenceSeries;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\Receipt;
use App\Models\ReceiptMethod;
use App\Services\BalanceService;
use App\Services\NumberSequenceService;
use App\Support\ClosedPeriodGuard;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Money received from a patient → one Receipt Voucher (RV-YYYY-NNNNNN):
 *  - paid by one or more methods (e.g. 1,000 cash + 500 bKash); every method except cash
 *    needs its reference (TrxID, slip, bank ref);
 *  - applied to the bills reception chose, or — if none chosen — to the oldest unpaid
 *    bills first; whatever is left stays as the patient's credit (advance);
 *  - or kept whole as an advance (as_advance), e.g. a deposit before a treatment, even
 *    when older bills are unpaid — applied to bills later with ApplyCredit (M07-12);
 *  - a bill is never paid beyond what is due, and the chosen amounts never exceed the
 *    money received.
 *
 * Everything — number, method lines, allocations, bill totals — happens in one
 * transaction, with the patient row locked so two desks taking money for the same patient
 * take turns (lock order: patient, then invoices).
 */
class RecordPayment
{
    public function __construct(private NumberSequenceService $numbers, private BalanceService $balances) {}

    /**
     * @param  array{
     *   methods: list<array{method: string, amount: string|int, reference?: string|null}>,
     *   allocations?: list<array{invoice_id: int, amount: string|int}>|null,
     *   receipt_date?: string|null, notes?: string|null, legacy_voucher_no?: string|null,
     *   as_advance?: bool
     * }  $input
     */
    public function handle(Patient $patient, array $input): Receipt
    {
        $data = $this->validate($input);
        $amount = Money::add(...array_map(fn ($m) => $m['amount'], $data['methods']));
        if (Money::toPaisa($amount) <= 0) {
            throw ValidationException::withMessages(['methods' => __('Enter the amount received.')]);
        }
        $asAdvance = (bool) ($input['as_advance'] ?? false);
        $chosen = $asAdvance ? [] : ($data['allocations'] ?? []);
        if ($chosen !== [] && Money::toPaisa(Money::add(...array_column($chosen, 'amount'))) > Money::toPaisa($amount)) {
            throw ValidationException::withMessages(['allocations' => __('The amounts for the bills add up to more than the :amount received.', ['amount' => Money::format($amount)])]);
        }
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['patient_id' => __('This record was merged into another patient.')]);
        }

        $date = Carbon::parse($data['receipt_date'] ?? today());
        ClosedPeriodGuard::assertOpen($date, 'receipt_date');

        return DB::transaction(function () use ($patient, $data, $amount, $chosen, $date, $asAdvance) {
            Patient::query()->whereKey($patient->id)->lockForUpdate()->first();

            $plan = match (true) {
                $asAdvance => [],
                $chosen !== [] => $this->checkChosen($patient, $chosen),
                default => $this->oldestFirst($patient, $amount),
            };

            $receipt = Receipt::create([
                'voucher_no' => $this->numbers->next(SequenceSeries::ReceiptVoucher, $date),
                'legacy_voucher_no' => $data['legacy_voucher_no'] ?? null,
                'patient_id' => $patient->id,
                'receipt_date' => $date->toDateString(),
                'amount' => $amount,
                'notes' => $data['notes'] ?? null,
                'received_by' => auth()->id(),
            ]);

            foreach ($data['methods'] as $m) {
                ReceiptMethod::create([
                    'receipt_id' => $receipt->id,
                    'method' => $m['method'],
                    'amount' => $m['amount'],
                    'reference' => $m['reference'] ?? null,
                ]);
            }

            foreach ($plan as [$invoice, $part]) {
                PaymentAllocation::create(['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id, 'amount' => $part]);
                $this->balances->refreshInvoice($invoice);
            }

            return $receipt;
        });
    }

    /** @return array{methods: list<array{method: string, amount: string, reference: string|null}>, allocations: list<array{invoice_id: int, amount: string}>|null, receipt_date: string|null, notes: string|null, legacy_voucher_no: string|null} */
    private function validate(array $input): array
    {
        $clean = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        $money = fn ($v) => $v === null || $v === '' ? null : (Money::normalize((string) $v) ?? 'invalid');

        $input['methods'] = array_values(array_filter(
            array_map(fn ($m) => ['method' => $clean($m['method'] ?? null), 'amount' => $money($clean($m['amount'] ?? null)), 'reference' => $clean($m['reference'] ?? null)], $input['methods'] ?? []),
            fn ($m) => $m['amount'] !== null, // blank rows on the form
        ));
        if (isset($input['allocations'])) {
            $input['allocations'] = array_values(array_filter(
                array_map(fn ($a) => ['invoice_id' => $a['invoice_id'] ?? null, 'amount' => $money($clean($a['amount'] ?? null))], $input['allocations']),
                fn ($a) => $a['amount'] !== null && $a['amount'] !== '0.00',
            ));
        }
        foreach (['receipt_date', 'notes', 'legacy_voucher_no'] as $f) {
            $input[$f] = $clean($input[$f] ?? null);
        }

        $validator = Validator::make($input, [
            'methods' => ['required', 'array', 'min:1', 'max:5'],
            'methods.*.method' => ['required', Rule::enum(PaymentMethod::class)],
            'methods.*.amount' => ['required', 'not_in:invalid', 'numeric', 'gt:0'],
            'methods.*.reference' => ['nullable', 'string', 'max:100'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required', 'integer', 'distinct'],
            'allocations.*.amount' => ['required', 'not_in:invalid', 'numeric', 'gt:0'],
            'receipt_date' => ['nullable', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:500'],
            'legacy_voucher_no' => ['nullable', 'string', 'max:30'],
        ], [
            'methods.required' => __('Enter the amount received.'),
            'methods.*.amount.*' => __('Enter an amount in taka, e.g. 1500.'),
            'allocations.*.amount.*' => __('Enter an amount in taka, e.g. 1500.'),
        ]);
        $validator->after(function ($v) use ($input) {
            foreach ($input['methods'] as $i => $m) {
                if (($method = PaymentMethod::tryFrom((string) $m['method'])) && $method->needsReference() && empty($m['reference'])) {
                    $v->errors()->add("methods.{$i}.reference", __(':method needs its transaction reference.', ['method' => $method->label()]));
                }
            }
        });

        return $validator->validate();
    }

    /**
     * The bills reception chose: the patient's, issued, and not paid beyond what is due.
     *
     * @param  list<array{invoice_id: int, amount: string}>  $chosen
     * @return list<array{0: Invoice, 1: string}>
     */
    private function checkChosen(Patient $patient, array $chosen): array
    {
        $plan = [];
        foreach ($chosen as $i => $line) {
            $invoice = Invoice::query()->lockForUpdate()->find($line['invoice_id']);
            if ($invoice === null || $invoice->patient_id !== $patient->id || ! in_array($invoice->status, [InvoiceStatus::Issued, InvoiceStatus::PartiallyPaid], true)) {
                throw ValidationException::withMessages(["allocations.{$i}.invoice_id" => __('Choose an unpaid bill of this patient.')]);
            }
            if (Money::toPaisa($line['amount']) > Money::toPaisa($invoice->balance)) {
                throw ValidationException::withMessages(["allocations.{$i}.amount" => __(':no has only :due due.', ['no' => $invoice->invoice_no, 'due' => Money::format($invoice->balance)])]);
            }
            $plan[] = [$invoice, $line['amount']];
        }

        return $plan;
    }

    /**
     * No bills chosen: pay the oldest unpaid bills first until the money runs out.
     *
     * @return list<array{0: Invoice, 1: string}>
     */
    private function oldestFirst(Patient $patient, string $amount): array
    {
        $left = Money::toPaisa($amount);
        $plan = [];

        $unpaid = Invoice::query()
            ->where('patient_id', $patient->id)
            ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value])
            ->orderBy('invoice_date')->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($unpaid as $invoice) {
            if ($left <= 0) {
                break;
            }
            $part = min($left, Money::toPaisa($invoice->balance));
            if ($part > 0) {
                $plan[] = [$invoice, Money::fromPaisa($part)];
                $left -= $part;
            }
        }

        return $plan;
    }
}
