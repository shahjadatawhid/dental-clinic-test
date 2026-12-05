<?php

namespace App\Imports\Importers;

use App\Actions\Expenses\ExpenseSetup;
use App\Enums\PayeeType;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\Payee;
use Illuminate\Database\Eloquent\Model;

/**
 * Suppliers and other payees (M14-05), saved through ExpenseSetup. A blank type means
 * supplier. Recognised by name within its type. Labs are better imported as labs.
 */
class PayeeImporter extends Importer
{
    public function __construct(private ExpenseSetup $setup) {}

    public function key(): string
    {
        return 'payees';
    }

    public function label(): string
    {
        return __('Suppliers & payees');
    }

    public function description(): string
    {
        return __('Who the clinic pays: suppliers, utilities, landlords… Blank type means supplier. Recognised by name.');
    }

    public function permission(): string
    {
        return 'expenses.create';
    }

    public function fields(): array
    {
        return [
            ImportField::text('name', __('Name'), required: true, aliases: ['supplier', 'supplier name', 'payee', 'vendor', 'company', 'party'], maxLength: 150),
            ImportField::choice('type', __('Type'), CommonFields::options(PayeeType::class), aliases: ['payee type', 'category', 'kind'], help: __('Blank means supplier.')),
            ImportField::text('phone', __('Phone'), aliases: ['mobile', 'phone no', 'mobile no', 'contact', 'contact no'], maxLength: 20),
            ImportField::text('notes', __('Notes'), aliases: ['remarks', 'note', 'address'], maxLength: 500),
        ];
    }

    public function identity(array $values): ?string
    {
        return ($values['type'] ?? PayeeType::Supplier->value).':'.CommonFields::nameKey($values['name']);
    }

    public function existing(array $values): ?Model
    {
        $key = CommonFields::nameKey($values['name']);

        return Payee::query()->where('type', $values['type'] ?? PayeeType::Supplier->value)->get(['id', 'name', 'type'])
            ->first(fn (Payee $p) => CommonFields::nameKey($p->name) === $key);
    }

    public function create(array $values): Model
    {
        return $this->setup->savePayee(null, [...$values, 'type' => $values['type'] ?? PayeeType::Supplier->value, 'is_active' => true]);
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof Payee);
        if (CommonFields::usedIn(['payment_vouchers', 'purchases', 'labs'], 'payee_id', $record->id)) {
            return __(':name has been paid or bought from since the import.', ['name' => $record->name]);
        }
        $record->is_active = false;
        $record->save();

        return null;
    }

    public function examples(): array
    {
        return [
            ['name' => 'Dhaka Dental Supply', 'type' => 'Supplier', 'phone' => '01711000050'],
            ['name' => 'Electricity office', 'type' => 'Utility'],
        ];
    }
}
