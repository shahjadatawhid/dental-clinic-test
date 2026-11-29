<?php

namespace App\Enums;

enum ClosingStatus: string
{
    case Closed = 'closed';     // money for the day is locked
    case Reopened = 'reopened'; // a manager reopened it for corrections; close it again after

    public function label(): string
    {
        return match ($this) {
            self::Closed => __('Closed'),
            self::Reopened => __('Reopened'),
        };
    }
}
