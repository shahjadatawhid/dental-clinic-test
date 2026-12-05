<?php

namespace App\Enums;

enum TreatmentStatus: string
{
    case Done = 'done';
    case Voided = 'voided'; // entered by mistake: kept with a reason, not billed

    public function label(): string
    {
        return match ($this) {
            self::Done => __('Done'),
            self::Voided => __('Voided'),
        };
    }
}
