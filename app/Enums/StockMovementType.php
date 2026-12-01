<?php

namespace App\Enums;

enum StockMovementType: string
{
    case Receive = 'receive'; // + from a purchase or a delivery
    case Use = 'use';         // − used in the clinic (maybe on a visit)
    case Adjust = 'adjust';   // ± stock count correction, damage, loss
    case Expire = 'expire';   // − thrown away past its expiry
    case Return = 'return';   // − sent back to the supplier

    public function label(): string
    {
        return match ($this) {
            self::Receive => __('Received'),
            self::Use => __('Used'),
            self::Adjust => __('Adjusted'),
            self::Expire => __('Expired'),
            self::Return => __('Returned'),
        };
    }
}
