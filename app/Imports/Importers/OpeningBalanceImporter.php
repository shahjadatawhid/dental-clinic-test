<?php

namespace App\Imports\Importers;

use App\Actions\Billing\OpeningBalances;
use App\Actions\Billing\VoidBilling;
use App\Enums\InvoiceStatus;
use App\Imports\FieldType;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Imports\PatientFinder;
use App\Models\OpeningBalance;
use App\Models\Patient;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Patient dues from the old records (M14-06), entered through OpeningBalances (M07-15): each
 * becomes an opening-balance bill the patient can pay. The patient is found by patient
 * number, old ID, or mobile (+ name), so patients are imported first. Rows with no due
 * (blank or 0) are left out. The same amount on the same date for the same patient is
 * recognised as already entered, so the file can be imported again safely. Undo voids the
 * bill unless something has been paid on it.
 */
class OpeningBalanceImporter extends Importer
{
    public function __construct(private OpeningBalances $balances, private PatientFinder $patients, private VoidBilling $void) {}

    public function key(): string
    {
        return 'patient-dues';
    }

    public function label(): string
    {
        return __('Patient dues (old records)');
    }

    public function description(): string
    {
        return __('What patients still owe from before. Each due becomes a bill they can pay. Import the patients first.');
    }

    public function permission(): string
    {
        return 'invoices.opening_balance';
    }

    public function fields(): array
    {
        return [
            ImportField::of(FieldType::Money, 'amount', __('Amount due'), required: true, aliases: ['due', 'dues', 'balance', 'previous due', 'privious due', 'prev due', 'outstanding', 'owed', 'amount', 'বাকি']),
            ImportField::text('patient_ref', __('Patient number or old ID'), aliases: ['patient id', 'patient code', 'patient no', 'id', 'code', 'file no', 'old id', 'reg no', 'registration no'], maxLength: 30),
            ImportField::of(FieldType::Phone, 'phone', __('Mobile'), aliases: ['mobile no', 'phone', 'phone no', 'contact']),
            ImportField::text('patient_name', __('Patient name'), aliases: ['name', 'patient', 'patient name']),
            ImportField::of(FieldType::Date, 'as_of', __('Owed since'), aliases: ['date', 'as of', 'as on', 'due date', 'since'], help: __('Blank means today.')),
            ImportField::text('source_ref', __('Reference'), aliases: ['voucher', 'v no', 'ref', 'page', 'ledger'], maxLength: 100),
            ImportField::text('notes', __('Notes'), aliases: ['remarks', 'note', 'particulars'], maxLength: 500),
        ];
    }

    public function skips(array $values, array $failed = []): bool
    {
        return ! isset($failed['amount']) && ($values['amount'] === null || Money::toPaisa((string) $values['amount']) === 0);
    }

    public function check(array $values): array
    {
        if ($values['patient_ref'] === null && $values['phone'] === null) {
            return [__('The row needs a patient number, old ID or mobile to find the patient.')];
        }
        if (Money::toPaisa((string) $values['amount']) < 0) {
            return [__('A due can\'t be below zero; advances are entered as payments.')];
        }
        if ($this->patient($values) === null) {
            return [__('No patient found for :who. Import the patients first.', ['who' => $values['patient_ref'] ?? $values['phone']])];
        }

        return [];
    }

    public function identity(array $values): ?string
    {
        return $this->patient($values)?->id.'|'.$values['amount'].'|'.$this->asOf($values);
    }

    public function existing(array $values): ?Model
    {
        $patient = $this->patient($values);

        return $patient === null ? null : OpeningBalance::query()->where('patient_id', $patient->id)
            ->where('amount', $values['amount'])->whereDate('as_of', $this->asOf($values))
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Void->value))->first();
    }

    public function create(array $values): Model
    {
        $patient = $this->patient($values) ?? throw ValidationException::withMessages(['patient' => __('No patient found.')]);

        return $this->balances->record($patient, [
            'amount' => $values['amount'],
            'as_of' => $this->asOf($values),
            'source_ref' => $values['source_ref'],
            'notes' => $values['notes'],
        ]);
    }

    public function moneyFields(): ?array
    {
        return ['date' => 'as_of', 'amount' => 'amount'];
    }

    public function moneyOf(Model $record): ?array
    {
        assert($record instanceof OpeningBalance);

        return [$record->as_of->toDateString(), (string) $record->amount];
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof OpeningBalance);
        try {
            $this->void->invoice($record->invoice, __('Import undone: :reason', ['reason' => $reason]));
        } catch (ValidationException $e) {
            return (string) collect($e->errors())->flatten()->first();
        }

        return null;
    }

    /** @param array<string, mixed> $values */
    private function patient(array $values): ?Patient
    {
        return $this->patients->find($values['patient_ref'], $values['phone'], $values['patient_name']);
    }

    /** @param array<string, mixed> $values */
    private function asOf(array $values): string
    {
        return (string) ($values['as_of'] ?? today()->toDateString());
    }

    public function examples(): array
    {
        return [
            ['amount' => '2500', 'patient_ref' => 'P-0001', 'patient_name' => 'Rahim Uddin', 'as_of' => '30/11/2026', 'source_ref' => 'Ledger p. 41'],
            ['amount' => '800', 'phone' => '01811000002', 'patient_name' => 'Karima Begum', 'as_of' => '30/11/2026'],
        ];
    }
}
