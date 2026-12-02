<?php

namespace App\Imports;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * One kind of record a clinic can bring in from a spreadsheet: patients, doctors,
 * expense history… An importer only describes its fields and saves one clean row at a
 * time through the app's normal actions, so numbering, validation, audit and business
 * rules apply exactly as when staff enter the record by hand. Reading the file, mapping
 * columns and values, previewing, running in the background and undo are shared.
 *
 * Register a new importer in config/imports.php.
 */
abstract class Importer
{
    /** Short, stable key used in URLs and saved batches: 'patients'. */
    abstract public function key(): string;

    abstract public function label(): string;

    /** One line on the import page: what it brings in and how it recognises existing rows. */
    abstract public function description(): string;

    /** Permission needed besides imports.run, e.g. patients.create. */
    abstract public function permission(): string;

    /** @return list<ImportField> */
    abstract public function fields(): array;

    /**
     * The record this row already is (re-running a file must not duplicate), or null.
     *
     * @param  array<string, mixed>  $values  field key => parsed value (null when blank or unmapped)
     */
    abstract public function existing(array $values): ?Model;

    /**
     * A key that is the same for two rows meaning the same record (e.g. the legacy code),
     * so a file that lists someone twice creates them once. Null when rows can't be told apart.
     *
     * @param  array<string, mixed>  $values
     */
    public function identity(array $values): ?string
    {
        return null;
    }

    /**
     * Save a new record. Throw a ValidationException for a row the app refuses.
     *
     * @param  array<string, mixed>  $values
     */
    abstract public function create(array $values): Model;

    /**
     * Fill in what is blank on a record that already exists; never overwrite what staff
     * entered. Returns whether anything changed. By default nothing is updated.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(Model $record, array $values): bool
    {
        return false;
    }

    /** Whether "update blanks on existing records" is offered. */
    public function canUpdate(): bool
    {
        return false;
    }

    /**
     * Checks that need more than one field, after every cell was read.
     *
     * @param  array<string, mixed>  $values
     * @return list<string> error messages
     */
    public function check(array $values): array
    {
        return [];
    }

    /**
     * Rows that carry nothing to import and are left out quietly, e.g. a due of 0.00 —
     * even when other cells on them could not be read. Asked after the cells are read and
     * before required fields are checked; $failed names the fields whose cell could not be
     * read (a bad amount is an error, not "no amount").
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, true>  $failed
     */
    public function skips(array $values, array $failed = []): bool
    {
        return false;
    }

    /**
     * Undo one record this importer created: void or deactivate it (nothing is deleted).
     * Returns a reason when it must stay, e.g. "has visits since".
     */
    public function revert(Model $record, string $reason): ?string
    {
        return __('Records of this kind can\'t be undone automatically.');
    }

    /**
     * For money imports: which fields hold the date and the amount, so the reconciliation
     * can total the file by month. Null for imports without money.
     *
     * @return array{date: string, amount: string}|null
     */
    public function moneyFields(): ?array
    {
        return null;
    }

    /**
     * For money imports: the date and amount of a record this importer created.
     *
     * @return array{0: string, 1: string}|null [Y-m-d, "1500.00"]
     */
    public function moneyOf(Model $record): ?array
    {
        return null;
    }

    /**
     * Made-up rows for the sample file a clinic can download and fill in (M14-10): field
     * key => cell text, written the way staff would type it. Fields left out stay blank.
     *
     * @return list<array<string, string>>
     */
    public function examples(): array
    {
        return [];
    }

    public function allows(User $user): bool
    {
        return $user->can('imports.run') && $user->can($this->permission());
    }

    public function field(string $key): ?ImportField
    {
        foreach ($this->fields() as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    /** @return list<ImportField> */
    public function requiredFields(): array
    {
        return array_values(array_filter($this->fields(), fn (ImportField $f) => $f->required));
    }
}
