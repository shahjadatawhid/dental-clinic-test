<?php

namespace App\Enums;

/** draft → approved → paid; or void (with a reason) at any point before or after paying. */
enum PaymentVoucherStatus: string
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
            self::Draft => 'amber',
            self::Approved => 'sky',
            self::Paid => 'green',
            self::Void => 'zinc',
        };
    }
}
