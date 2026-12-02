<?php

namespace App\Imports\Importers;

use App\Actions\Lab\SaveLab;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\Lab;
use Illuminate\Database\Eloquent\Model;

/**
 * Dental labs (M14-05), saved through SaveLab, so each is also a payee for its bills.
 * Recognised by name.
 */
class LabImporter extends Importer
{
    public function __construct(private SaveLab $save) {}

    public function key(): string
    {
        return 'labs';
    }

    public function label(): string
    {
        return __('Labs');
    }

    public function description(): string
    {
        return __('Dental labs the clinic sends work to. Each can then be paid by voucher. Recognised by name.');
    }

    public function permission(): string
    {
        return 'lab.update';
    }

    public function fields(): array
    {
        return [
            ImportField::text('name', __('Lab'), required: true, aliases: ['lab name', 'name', 'laboratory'], maxLength: 150),
            ImportField::text('contact_person', __('Contact person'), aliases: ['contact', 'person', 'owner'], maxLength: 100),
            ImportField::text('phone', __('Phone'), aliases: ['mobile', 'phone no', 'mobile no', 'contact no'], maxLength: 20),
            ImportField::text('address', __('Address'), aliases: ['location', 'area'], maxLength: 300),
            ImportField::text('notes', __('Notes'), aliases: ['remarks', 'note'], maxLength: 500),
        ];
    }

    public function identity(array $values): ?string
    {
        return CommonFields::nameKey($values['name']);
    }

    public function existing(array $values): ?Model
    {
        $key = CommonFields::nameKey($values['name']);

        return Lab::query()->get(['id', 'name'])->first(fn (Lab $l) => CommonFields::nameKey($l->name) === $key);
    }

    public function create(array $values): Model
    {
        return $this->save->handle(null, [...$values, 'is_active' => true]);
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof Lab);
        if ($record->orders()->exists()) {
            return __(':name has lab orders since the import.', ['name' => $record->name]);
        }
        $this->save->handle($record, [...$record->only(['name', 'contact_person', 'phone', 'address', 'notes']), 'is_active' => false]);

        return null;
    }

    public function examples(): array
    {
        return [
            ['name' => 'Smile Dental Lab', 'contact_person' => 'Karim', 'phone' => '01711000040', 'address' => 'Green Road, Dhaka'],
        ];
    }
}
