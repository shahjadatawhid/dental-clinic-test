<?php

namespace App\Actions\Billing;

use App\Enums\BillingStatus;
use App\Enums\InvoiceItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\SequenceSeries;
use App\Enums\TreatmentStatus;
use App\Enums\VisitStatus;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\Procedure;
use App\Models\Treatment;
use App\Models\Visit;
use App\Services\BalanceService;
use App\Services\NumberSequenceService;
use App\Support\ClosedPeriodGuard;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Making a bill: start a draft (from a closed visit, with its treatments as lines, or
 * empty), add or remove lines while it is a draft, then issue it — which gives it its
 * INV number and locks the lines. Totals are always recalculated by BalanceService.
 */
class InvoiceDrafts
{
    public function __construct(private BalanceService $balances, private NumberSequenceService $numbers) {}

    /** A draft from a closed visit: one line per treatment done and not billed yet. */
    public function fromVisit(Visit $visit): Invoice
    {
        return DB::transaction(function () use ($visit) {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            if ($visit->status !== VisitStatus::Closed) {
                throw ValidationException::withMessages(['visit' => __('Close the visit before billing it.')]);
            }

            $existing = $visit->invoices()->where('status', InvoiceStatus::Draft->value)->first();
            if ($existing) {
                return $existing; // carry on with the draft someone already started
            }

            $treatments = $this->unbilledTreatments($visit);
            if ($treatments->isEmpty()) {
                throw ValidationException::withMessages(['visit' => __('Everything in this visit has already been billed.')]);
            }

            $invoice = Invoice::create([
                'patient_id' => $visit->patient_id,
                'visit_id' => $visit->id,
                'doctor_id' => $visit->doctor_id,
                'invoice_date' => today(),
            ]);

            foreach ($treatments->values() as $i => $t) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'procedure_id' => $t->procedure_id,
                    'treatment_id' => $t->id,
                    'doctor_id' => $t->doctor_id,
                    'description' => $t->procedure->name,
                    'tooth_number' => $t->tooth_number,
                    'qty' => 1,
                    'unit_price' => $t->price,
                    'line_total' => $t->price,
                    'sort_order' => $i + 1,
                ]);
            }

            return $this->balances->refreshInvoice($invoice);
        });
    }

    /** An empty draft, e.g. for a sale or a charge without a visit. */
    public function standalone(Patient $patient, ?Doctor $doctor = null): Invoice
    {
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['patient_id' => __('This record was merged into another patient.')]);
        }

        return Invoice::create(['patient_id' => $patient->id, 'doctor_id' => $doctor?->id, 'invoice_date' => today()]);
    }

    /** @param  array<string, mixed>  $input  procedure_id or description, unit_price?, qty?, doctor_id?, tooth_number? */
    public function addItem(Invoice $invoice, array $input): InvoiceItem
    {
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);
        $procedure = isset($input['procedure_id']) ? Procedure::find($input['procedure_id']) : null;
        $rawPrice = $input['unit_price'] ?? $procedure?->default_price;
        $input['unit_price'] = $rawPrice === null ? null : (Money::normalize((string) $rawPrice) ?? 'invalid');
        $input['description'] ??= $procedure?->name;

        $data = Validator::make($input, [
            'procedure_id' => ['nullable', 'integer', Rule::exists('procedures', 'id')->where('is_active', true)],
            'description' => ['required', 'string', 'max:255'],
            'unit_price' => ['required', 'not_in:invalid', 'numeric', 'min:0'],
            'qty' => ['nullable', 'integer', 'min:1', 'max:99'],
            'doctor_id' => ['nullable', 'integer', Rule::exists('doctors', 'id')],
            'tooth_number' => ['nullable', 'string', 'max:2'],
        ], [
            'description.required' => __('Choose a procedure or describe the charge.'),
            'unit_price.required' => __('Enter a price in taka, e.g. 1500.'),
            'unit_price.not_in' => __('Enter a price in taka, e.g. 1500.'),
        ])->validate();

        return DB::transaction(function () use ($invoice, $data) {
            $invoice = $this->lockedDraft($invoice);
            $qty = (int) ($data['qty'] ?? 1);

            $item = InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'procedure_id' => $data['procedure_id'] ?? null,
                'doctor_id' => $data['doctor_id'] ?? $invoice->doctor_id,
                'description' => $data['description'],
                'tooth_number' => $data['tooth_number'] ?? null,
                'qty' => $qty,
                'unit_price' => $data['unit_price'],
                'line_total' => Money::fromPaisa(Money::toPaisa($data['unit_price']) * $qty),
                'sort_order' => (int) $invoice->items()->max('sort_order') + 1,
            ]);
            $this->balances->refreshInvoice($invoice);

            return $item;
        });
    }

    /** Drafts are not official yet: a line can simply be taken out. */
    public function removeItem(InvoiceItem $item): Invoice
    {
        return DB::transaction(function () use ($item) {
            $invoice = $this->lockedDraft($item->invoice);
            $invoice->items()->whereKey($item->id)->firstOrFail()->delete();

            return $this->balances->refreshInvoice($invoice);
        });
    }

    /**
     * Issue: number from the INV sequence, lines locked, visit marked billed. A treatment
     * can be on only one issued invoice.
     */
    public function issue(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice) {
            $invoice = $this->lockedDraft($invoice);
            ClosedPeriodGuard::assertPeriodOpen($invoice->invoice_date, 'invoice');
            $items = $invoice->activeItems()->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['invoice' => __('Add at least one line before issuing the bill.')]);
            }
            $discounts = app(Discounts::class);
            if ($discounts->needsApproval($invoice)) {
                throw ValidationException::withMessages(['invoice' => __('A discount above :limit% needs a manager\'s approval before the bill is issued.', ['limit' => rtrim(rtrim(number_format($discounts->limit(), 2), '0'), '.')])]);
            }

            $treatmentIds = $items->pluck('treatment_id')->filter()->all();
            $alreadyBilled = InvoiceItem::query()
                ->whereIn('treatment_id', $treatmentIds)
                ->where('status', InvoiceItemStatus::Active->value)
                ->where('invoice_id', '!=', $invoice->id)
                ->whereHas('invoice', fn ($q) => $q->owed())
                ->with('invoice:id,invoice_no')
                ->first();
            if ($alreadyBilled) {
                throw ValidationException::withMessages(['invoice' => __(':item is already on bill :no.', [
                    'item' => $alreadyBilled->description, 'no' => $alreadyBilled->invoice->invoice_no,
                ])]);
            }

            $invoice->forceFill([
                'invoice_no' => $this->numbers->next(SequenceSeries::Invoice, $invoice->invoice_date),
                'status' => InvoiceStatus::Issued,
                'issued_at' => now(),
                'issued_by' => auth()->id(),
            ])->save();
            $this->balances->refreshInvoice($invoice);

            if ($invoice->visit_id !== null && $this->unbilledTreatments($invoice->visit()->firstOrFail())->isEmpty()) {
                $invoice->visit()->update(['billing_status' => BillingStatus::Billed->value]);
            }

            return $invoice;
        });
    }

    /** @return Collection<int, Treatment> treatments done in the visit and on no issued bill */
    public function unbilledTreatments(Visit $visit): Collection
    {
        $billed = InvoiceItem::query()
            ->where('status', InvoiceItemStatus::Active->value)
            ->whereNotNull('treatment_id')
            ->whereHas('invoice', fn ($q) => $q->owed()->where('visit_id', $visit->id))
            ->pluck('treatment_id');

        return $visit->treatments()->with('procedure:id,name')
            ->where('status', TreatmentStatus::Done->value)
            ->whereNotIn('id', $billed)
            ->orderBy('id')
            ->get();
    }

    private function lockedDraft(Invoice $invoice): Invoice
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
        if (! $invoice->isDraft()) {
            throw ValidationException::withMessages(['invoice' => __('This bill has been issued; its lines can no longer change.')]);
        }

        return $invoice;
    }
}
