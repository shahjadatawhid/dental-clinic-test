<?php

namespace App\Enums;

enum ReceiptStatus: string
{
    case Issued = 'issued';
    case Void = 'void'; // cancelled with a reason; the RV number stays used

    public function label(): string
    {
        return match ($this) {
            self::Issued => __('Issued'),
            self::Void => __('Void'),
        };
    }
}
