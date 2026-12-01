<?php

namespace App\Imports;

/**
 * Records in the app that a file value can point at: a doctor, an expense category…
 * The wizard lists each distinct value from the file with a dropdown of options();
 * guess() pre-selects a match, and create() makes a new record when the importer allows it.
 */
interface Lookup
{
    /** @return array<int|string, string> id => label, for the dropdown */
    public function options(): array;

    /** The record this file value most likely means, or null. */
    public function guess(string $value): int|string|null;

    /** Whether "Create new" is offered for values with no match. */
    public function canCreate(): bool;

    /** Make a record named after the file value; returns its id. */
    public function create(string $value): int|string;
}
