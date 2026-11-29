<?php

namespace App\Enums;

/** Where a closed visit stands with billing. */
enum BillingStatus: string
{
    case Ready = 'ready';   // closed with treatments: reception should make the bill
    case None = 'none';     // closed with nothing to charge
    case Billed = 'billed'; // invoice issued (M07)

    public function label(): string
    {
        return match ($this) {
            self::Ready => __('Ready for billing'),
            self::None => __('Nothing to bill'),
            self::Billed => __('Billed'),
        };
    }
}
