<?php

namespace App\Enums;

enum PlanItemStatus: string
{
    case Planned = 'planned';
    case Done = 'done';
    case Cancelled = 'cancelled'; // no longer needed; kept with a reason

    public function label(): string
    {
        return match ($this) {
            self::Planned => __('Planned'),
            self::Done => __('Done'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Planned => 'zinc',
            self::Done => 'green',
            self::Cancelled => 'red',
        };
    }
}
