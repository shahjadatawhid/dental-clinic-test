<?php

namespace App\Imports;

/**
 * A cell read for a field: its clean value, or why it could not be read, or a note that
 * the staff asked for rows with this value to be skipped. A blank cell is a value of null
 * with no error; whether that is allowed is the field's call.
 */
final readonly class Parsed
{
    public function __construct(public mixed $value, public ?string $error = null, public bool $skip = false) {}

    public static function ok(mixed $value): self
    {
        return new self($value);
    }

    public static function fail(string $error): self
    {
        return new self(null, $error);
    }

    public static function skipRow(): self
    {
        return new self(null, skip: true);
    }

    public function failed(): bool
    {
        return $this->error !== null;
    }
}
