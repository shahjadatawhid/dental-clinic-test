<?php

namespace App\Imports\Importers;

use App\Actions\Medicines\SaveMedicine;
use App\Enums\MedicineForm;
use App\Enums\MedicineRoute;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\Medicine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The medicine catalog (M14-05), saved through SaveMedicine. Recognised the way the catalog
 * itself spots duplicates: generic + brand + strength + form. Forms and routes are read as
 * prescriptions write them ("Tab.", "Cap", "PO").
 */
class MedicineImporter extends Importer
{
    public function __construct(private SaveMedicine $save) {}

    public function key(): string
    {
        return 'medicines';
    }

    public function label(): string
    {
        return __('Medicines');
    }

    public function description(): string
    {
        return __('The medicine list for prescriptions. "Tab.", "Cap" and the like are understood. Medicines already listed are skipped.');
    }

    public function permission(): string
    {
        return 'medicines.manage';
    }

    public function fields(): array
    {
        return [
            ImportField::text('generic_name', __('Generic name'), required: true, aliases: ['generic', 'name', 'medicine', 'drug', 'medicine name'], maxLength: 150),
            ImportField::choice('form', __('Form'), CommonFields::options(MedicineForm::class), required: true, aliases: ['dosage form', 'type'],
                resolve: fn (string $t) => MedicineForm::fromText($t)?->value),
            ImportField::text('brand_name', __('Brand'), aliases: ['brand', 'trade name'], maxLength: 150),
            ImportField::text('strength', __('Strength'), aliases: ['dose', 'mg', 'power'], maxLength: 50),
            ImportField::choice('route', __('Route'), CommonFields::options(MedicineRoute::class), aliases: ['how taken'],
                resolve: fn (string $t) => MedicineRoute::fromText($t)?->value),
            ImportField::text('manufacturer', __('Company'), aliases: ['company', 'manufacturer', 'maker', 'pharma'], maxLength: 150),
        ];
    }

    public function check(array $values): array
    {
        try {
            $this->save->validate($values);
        } catch (ValidationException $e) {
            return array_values(array_map('strval', collect($e->errors())->flatten()->all()));
        }

        return [];
    }

    public function identity(array $values): ?string
    {
        return Medicine::keyFor((string) $values['generic_name'], $values['brand_name'], $values['strength'], (string) $values['form']);
    }

    public function existing(array $values): ?Model
    {
        return Medicine::query()->where('dedupe_key', $this->identity($values))->first();
    }

    public function create(array $values): Model
    {
        return $this->save->handle(null, [...$values, 'is_active' => true]);
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof Medicine);
        if (CommonFields::usedIn(['prescription_items', 'prescription_template_items'], 'medicine_id', $record->id)) {
            return __(':name has been prescribed since the import.', ['name' => $record->label()]);
        }
        $record->is_active = false;
        $record->save();

        return null;
    }

    public function examples(): array
    {
        return [
            ['generic_name' => 'Amoxicillin', 'form' => 'Cap', 'strength' => '500 mg', 'route' => 'Oral'],
            ['generic_name' => 'Chlorhexidine gluconate', 'form' => 'Mouthwash', 'strength' => '0.2%', 'route' => 'Rinse'],
        ];
    }
}
