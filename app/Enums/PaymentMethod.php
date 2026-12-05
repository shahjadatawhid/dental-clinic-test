<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case Bkash = 'bkash';
    case Nagad = 'nagad';
    case Card = 'card';
    case Bank = 'bank';

    public function label(): string
    {
        return match ($this) {
            self::Cash => __('Cash'),
            self::Bkash => 'bKash',
            self::Nagad => 'Nagad',
            self::Card => __('Card'),
            self::Bank => __('Bank transfer'),
        };
    }

    /** Digital payments keep their transaction reference (TrxID, slip, bank ref). */
    public function needsReference(): bool
    {
        return $this !== self::Cash;
    }
}
