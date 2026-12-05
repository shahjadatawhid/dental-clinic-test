<?php

namespace App\Imports;

/**
 * What kind of value an import field holds, which decides how a cell is read.
 */
enum FieldType: string
{
    case Text = 'text';
    case Date = 'date';
    case Money = 'money';
    case Phone = 'phone';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    case Choice = 'choice';   // one of a fixed list (gender, blood group…)
    case Lookup = 'lookup';   // a record in the app (doctor, expense category…)

    /** Fields whose distinct file values are matched one by one in the wizard. */
    public function needsValueMapping(): bool
    {
        return $this === self::Choice || $this === self::Lookup;
    }
}
