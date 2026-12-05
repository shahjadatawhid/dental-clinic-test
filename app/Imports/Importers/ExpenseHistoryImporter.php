<?php

namespace App\Imports\Importers;

use App\Imports\FieldType;
use App\Imports\ImportField;
use App\Imports\Lookups\DoctorLookup;
use App\Imports\Lookups\ExpenseCategoryLookup;
use App\Models\LegacyTransaction;

/**
 * Expenses before go-live (M14-07): what was paid, under which category. Goes to the
 * history ledger only — not a payment voucher, never in the cash drawer or a closing. The
 * file's account names ("BKASH CHARGE", "LAB BILL") are matched to the app's expense
 * categories on the "match values" step.
 */
class ExpenseHistoryImporter extends HistoryImporter
{
    public function key(): string
    {
        return 'expense-history';
    }

    public function label(): string
    {
        return __('Expenses before go-live');
    }

    public function description(): string
    {
        return __('Money spent before the clinic used this app, for reports only. Not payment vouchers; the cash drawer is not touched.');
    }

    protected function direction(): string
    {
        return LegacyTransaction::EXPENSE;
    }

    public function fields(): array
    {
        return [
            ImportField::of(FieldType::Date, 'occurred_on', __('Date'), required: true, aliases: ['date', 'paid on', 'payment date', 'তারিখ']),
            ImportField::of(FieldType::Money, 'amount', __('Amount'), required: true, aliases: ['amount', 'paid', 'expense', 'cost', 'টাকা']),
            ImportField::lookup('expense_category_id', __('Category'), ExpenseCategoryLookup::class, required: true, aliases: ['account', 'head', 'expense head', 'expenses', 'expense type', 'category', 'খাত']),
            ImportField::text('payee', __('Paid to'), aliases: ['payee', 'paid to', 'supplier', 'vendor', 'party', 'কাকে', 'কাকে দেওয়া']),
            ImportField::lookup('doctor_id', __('Doctor'), DoctorLookup::class, aliases: ['dr name', 'doctor', 'doctor name']),
            ImportField::text('patient_name', __('Patient'), aliases: ['patient name', 'patient']),
            ImportField::text('method', __('Paid by'), aliases: ['payment method', 'method', 'mode', 'মাধ্যম'], maxLength: 50),
            ImportField::text('voucher_no', __('Voucher no'), aliases: ['v no', 'voucher', 'bill no', 'pv no', 'vr no', 'ভাউচার', 'ভাউচার নং'], maxLength: 50),
            ImportField::text('description', __('Particulars'), aliases: ['particulars', 'details', 'remarks', 'note', 'description', 'বিবরণ'], maxLength: 500),
        ];
    }

    protected function columns(array $values): array
    {
        return [
            'expense_category_id' => $values['expense_category_id'],
            'payee' => $values['payee'],
            'doctor_id' => $values['doctor_id'],
            'patient_name' => $values['patient_name'],
            'method' => $values['method'],
            'voucher_no' => $values['voucher_no'],
            'description' => $values['description'],
        ];
    }

    public function examples(): array
    {
        return [
            ['occurred_on' => '16/02/2024', 'amount' => '700', 'expense_category_id' => 'Lab bill', 'payee' => 'Smile Dental Lab', 'patient_name' => 'Rahim Uddin', 'voucher_no' => '1'],
            ['occurred_on' => '29/02/2024', 'amount' => '25000', 'expense_category_id' => 'Rent', 'payee' => 'Landlord', 'description' => 'Rent for February'],
        ];
    }
}
