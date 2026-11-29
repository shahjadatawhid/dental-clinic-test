<?php

namespace App\Enums;

enum VisitStatus: string
{
    case Open = 'open';     // doctor is writing; treatments can be added
    case Closed = 'closed'; // finished and sent to billing; later edits are audited with a reason

    public function label(): string
    {
        return match ($this) {
            self::Open => __('Open'),
            self::Closed => __('Closed'),
        };
    }
}
