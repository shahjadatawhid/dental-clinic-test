<?php

namespace App\Imports\Importers;

use App\Imports\FieldType;
use App\Imports\ImportField;
use App\Imports\Lookups\DoctorLookup;
use App\Imports\PatientFinder;
use App\Models\LegacyTransaction;

/**
 * Income before go-live (M14-07): what was collected, from whom, for which doctor. Goes to
 * the history ledger only — it is not a receipt, is not in any patient's balance and does
 * not count for doctor settlements. A patient is linked when one is found (patient number,
 * old ID, or mobile + name); otherwise the name is kept as written.
 */
class IncomeHistoryImporter extends HistoryImporter
{
    public function __construct(private PatientFinder $patients) {}

    public function key(): string
    {
        return 'income-history';
    }

    public function label(): string
    {
        return __('Income before go-live');
    }

    public function description(): string
    {
        return __('Money collected before the clinic used this app, for reports only. Not receipts; patient balances are not touched.');
    }

    protected function direction(): string
    {
        return LegacyTransaction::INCOME;
    }

    public function fields(): array
    {
        return [
            ImportField::of(FieldType::Date, 'occurred_on', __('Date'), required: true, aliases: ['date', 'received on', 'collection date', 'তারিখ']),
            ImportField::of(FieldType::Money, 'amount', __('Amount'), required: true, aliases: ['earnings', 'income', 'received', 'collection', 'paid', 'amount received', 'fee', 'fees', 'টাকা']),
            ImportField::lookup('doctor_id', __('Doctor'), DoctorLookup::class, aliases: ['dr name', 'doctor', 'doctor name', 'dr', 'ডাক্তার']),
            ImportField::text('patient_ref', __('Patient number or old ID'), aliases: ['patient id', 'patient code', 'patient no', 'source', 'id', 'reg no', 'registration no'], maxLength: 30),
            ImportField::text('patient_name', __('Patient name'), aliases: ['patient', 'name', 'patient name', 'রোগীর নাম', 'নাম']),
            ImportField::of(FieldType::Phone, 'phone', __('Mobile'), aliases: ['mobile no', 'phone', 'contact', 'মোবাইল']),
            ImportField::text('account', __('Income head'), aliases: ['head', 'income head', 'account', 'service', 'treatment']),
            ImportField::text('method', __('Paid by'), aliases: ['payment method', 'method', 'mode', 'cash/bkash', 'মাধ্যম'], maxLength: 50),
            ImportField::text('voucher_no', __('Voucher no'), aliases: ['v no', 'voucher', 'receipt no', 'mr no', 'invoice no', 'ভাউচার', 'ভাউচার নং', 'রসিদ নং'], maxLength: 50),
            ImportField::text('description', __('Notes'), aliases: ['particulars', 'remarks', 'details', 'note'], maxLength: 500),
        ];
    }

    protected function columns(array $values): array
    {
        $patient = $this->patients->find($values['patient_ref'], $values['phone'], $values['patient_name']);

        return [
            'doctor_id' => $values['doctor_id'],
            'patient_id' => $patient?->id,
            'patient_name' => $patient->full_name ?? $values['patient_name'] ?? $values['patient_ref'],
            'account' => $values['account'],
            'method' => $values['method'],
            'voucher_no' => $values['voucher_no'],
            'description' => $values['description'],
        ];
    }

    public function examples(): array
    {
        return [
            ['occurred_on' => '16/02/2024', 'amount' => '1200', 'doctor_id' => 'Dr. Ayesha Rahman', 'patient_ref' => 'P-0001', 'patient_name' => 'Rahim Uddin', 'account' => 'Scaling', 'method' => 'Cash', 'voucher_no' => '1'],
            ['occurred_on' => '17/02/2024', 'amount' => '500', 'doctor_id' => 'Dr. Kamal Hossain', 'patient_name' => 'Karima Begum', 'method' => 'bKash', 'voucher_no' => '2'],
        ];
    }
}
