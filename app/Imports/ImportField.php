<?php

namespace App\Imports;

/**
 * One field an importer can fill, offered in the column-mapping dropdown.
 *
 *   ImportField::text('name', 'Name', required: true, aliases: ['patient name', 'full name'])
 *   ImportField::choice('gender', 'Gender', ['male' => 'Male', 'female' => 'Female'], aliases…)
 *   ImportField::lookup('doctor_id', 'Doctor', DoctorLookup::class)
 */
final readonly class ImportField
{
    /**
     * @param  list<string>  $aliases  other header names that mean this field
     * @param  array<string, string>  $options  Choice only: stored value => label
     * @param  class-string<Lookup>|null  $lookup  Lookup only
     */
    public function __construct(
        public string $key,
        public string $label,
        public FieldType $type,
        public bool $required = false,
        public array $aliases = [],
        public array $options = [],
        public ?string $lookup = null,
        public ?string $help = null,
        public int $maxLength = 255,
    ) {}

    /** @param list<string> $aliases */
    public static function text(string $key, string $label, bool $required = false, array $aliases = [], int $maxLength = 255, ?string $help = null): self
    {
        return new self($key, $label, FieldType::Text, $required, $aliases, maxLength: $maxLength, help: $help);
    }

    /** @param list<string> $aliases */
    public static function of(FieldType $type, string $key, string $label, bool $required = false, array $aliases = [], ?string $help = null): self
    {
        return new self($key, $label, $type, $required, $aliases, help: $help);
    }

    /**
     * @param  array<string, string>  $options
     * @param  list<string>  $aliases
     */
    public static function choice(string $key, string $label, array $options, bool $required = false, array $aliases = [], ?string $help = null): self
    {
        return new self($key, $label, FieldType::Choice, $required, $aliases, $options, help: $help);
    }

    /**
     * @param  class-string<Lookup>  $lookup
     * @param  list<string>  $aliases
     */
    public static function lookup(string $key, string $label, string $lookup, bool $required = false, array $aliases = [], ?string $help = null): self
    {
        return new self($key, $label, FieldType::Lookup, $required, $aliases, lookup: $lookup, help: $help);
    }
}
