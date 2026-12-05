<?php

namespace App\Actions\Billing;

use App\Enums\InvoiceStatus;
use App\Enums\SequenceSeries;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\OpeningBalance;
use App\Models\Patient;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\NumberSequenceService;
use App\Support\ClosedPeriodGuard;
use App\Support\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Dues carried over from the old records (M07-15), entered from verified figures by the
 * manager or accountant (invoices.opening_balance).
 *
 * Each becomes an OpeningBalance plus its own bill of kind opening_balance (OB-YYYY-NNNNNN,
 * dated as owed, one line), so it is in the patient's dues, can be paid, take an advance
 * and shows in the dues list — but is never mixed up with treatment bills (reports and
 * doctor settlements count kind = treatment only). A wrong entry is voided like any bill,
 * with a reason; nothing is deleted. Entering the same amount on the same date twice for
 * one patient is refused, so an import can't double a debt.
 */
class OpeningBalances
{
    public function __construct(private NumberSequenceService $numbers, private BalanceService $balances) {}

    /** @param  array<string, mixed>  $input  amount, as_of, source_ref?, notes? */
    public function record(Patient $patient, array $input): OpeningBalance
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->can('invoices.opening_balance')) {
            throw new AuthorizationException;
        }
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['amount' => __('This record was merged into another patient.')]);
        }

        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $rawAmount = $input['amount'] ?? null;
        $input['amount'] = $rawAmount === null ? null : (Money::normalize((string) $rawAmount) ?? 'invalid');
        $data = Validator::make($input, [
            'amount' => ['required', 'not_in:invalid', 'numeric', 'gt:0'],
            'as_of' => ['required', 'date', 'before_or_equal:today'],
            'source_ref' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'amount.*' => __('Enter the amount owed in taka, e.g. 2500.'),
            'as_of.required' => __('Enter the date it was owed in the old records.'),
        ])->validate();
        $asOf = Carbon::parse($data['as_of']);
        ClosedPeriodGuard::assertPeriodOpen($asOf, 'as_of');

        return DB::transaction(function () use ($patient, $data, $asOf) {
            Patient::query()->whereKey($patient->id)->lockForUpdate()->first();
            $twin = OpeningBalance::query()->where('patient_id', $patient->id)->where('amount', $data['amount'])
                ->whereDate('as_of', $asOf->toDateString())
                ->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Void->value))
                ->with('invoice:id,invoice_no')->first();
            if ($twin !== null) {
                throw ValidationException::withMessages(['amount' => __(':amount owed on :date is already entered (:no).', [
                    'amount' => Money::format($data['amount']), 'date' => $asOf->format('j M Y'), 'no' => $twin->invoice->invoice_no,
                ])]);
            }

            $invoice = new Invoice(['patient_id' => $patient->id, 'invoice_date' => $asOf->toDateString(), 'notes' => $data['notes'] ?? null]);
            $invoice->forceFill([
                'kind' => Invoice::KIND_OPENING_BALANCE,
                'invoice_no' => $this->numbers->next(SequenceSeries::OpeningBalance, $asOf),
                'status' => InvoiceStatus::Issued,
                'issued_at' => now(),
                'issued_by' => auth()->id(),
            ])->save();
            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'description' => __('Opening balance from old records').(isset($data['source_ref']) ? ' ('.$data['source_ref'].')' : ''),
                'qty' => 1,
                'unit_price' => $data['amount'],
                'line_total' => $data['amount'],
            ]);
            $this->balances->refreshInvoice($invoice);

            return OpeningBalance::create([
                'patient_id' => $patient->id,
                'invoice_id' => $invoice->id,
                'amount' => $data['amount'],
                'as_of' => $asOf->toDateString(),
                'source_ref' => $data['source_ref'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
        });
    }
}
