<?php

namespace App\Enums;

/** A settlement statement: draft (recalculable) → approved (frozen) → paid; or void. */
enum SettlementStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Paid = 'paid';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Approved => __('Approved'),
            self::Paid => __('Paid'),
            self::Void => __('Void'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'zinc',
            self::Approved => 'blue',
            self::Paid => 'green',
            self::Void => 'red',
        };
    }
}
