<?php

namespace Tests\Support\Imports;

use App\Imports\FieldType;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * A small importer for testing the shared import machinery without depending on a real
 * module: it stores each row as a setting named after the code.
 */
class FakeImporter extends Importer
{
    public function key(): string
    {
        return 'fake';
    }

    public function label(): string
    {
        return 'Fake records';
    }

    public function description(): string
    {
        return 'For tests.';
    }

    public function permission(): string
    {
        return 'patients.create';
    }

    public function fields(): array
    {
        return [
            ImportField::text('name', 'Name', required: true, aliases: ['patient name', 'full name']),
            ImportField::text('code', 'Legacy code', aliases: ['patient id', 'id']),
            ImportField::of(FieldType::Phone, 'phone', 'Phone', aliases: ['mobile', 'mobile no']),
            ImportField::of(FieldType::Date, 'joined_on', 'Registered on', aliases: ['date']),
            ImportField::of(FieldType::Money, 'amount', 'Amount', aliases: ['earnings']),
            ImportField::choice('gender', 'Gender', ['male' => 'Male', 'female' => 'Female'], aliases: ['sex']),
            ImportField::lookup('colour', 'Colour', FakeLookup::class),
        ];
    }

    public function existing(array $values): ?Model
    {
        return $values['code'] === null ? null : Setting::query()->where('key', 'fake.'.$values['code'])->first();
    }

    public function identity(array $values): ?string
    {
        return $values['code'] === null ? null : (string) $values['code'];
    }

    public function create(array $values): Model
    {
        if ($values['name'] === 'Crash') {
            throw new \RuntimeException('The database went away.');
        }
        if ($values['name'] === 'Refused') {
            throw ValidationException::withMessages(['name' => 'The app refused this one.']);
        }

        return Setting::query()->create(['key' => 'fake.'.$values['code'], 'value' => $values]);
    }

    public function canUpdate(): bool
    {
        return true;
    }

    public function update(Model $record, array $values): bool
    {
        $stored = $record->value;
        if (($stored['phone'] ?? null) !== null || $values['phone'] === null) {
            return false;
        }
        $record->value = [...$stored, 'phone' => $values['phone']];
        $record->save();

        return true;
    }

    /** "Voids" a record by marking it; one named "In use" can't be undone. */
    public function revert(Model $record, string $reason): ?string
    {
        if (($record->value['name'] ?? null) === 'In use') {
            return 'Has visits since.';
        }
        $record->value = [...$record->value, 'void' => $reason];
        $record->save();

        return null;
    }

    public function check(array $values): array
    {
        return $values['name'] === 'Nobody' ? ['"Nobody" is not a name.'] : [];
    }
}
