<?php

namespace App\Enums;

/**
 * Draft → Issued (numbered, items locked) → Partially paid → Paid; or Void.
 * Paid states follow from the cached balance (BalanceService); only draft/issue/void
 * are set by people.
 */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Issued => __('Unpaid'),
            self::PartiallyPaid => __('Partly paid'),
            self::Paid => __('Paid'),
            self::Void => __('Void'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'zinc',
            self::Issued => 'red',
            self::PartiallyPaid => 'amber',
            self::Paid => 'green',
            self::Void => 'zinc',
        };
    }

    /** Counts towards what the patient owes (issued and not void). */
    public function isOwed(): bool
    {
        return in_array($this, [self::Issued, self::PartiallyPaid, self::Paid], true);
    }

    /** @return list<string> */
    public static function owedValues(): array
    {
        return [self::Issued->value, self::PartiallyPaid->value, self::Paid->value];
    }
}
