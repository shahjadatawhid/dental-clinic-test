<?php

namespace App\Enums;

/** When a waitlisted patient can come. Hours are inclusive start, exclusive end. */
enum TimeOfDay: string
{
    case Any = 'any';
    case Morning = 'morning';     // before 12:00
    case Afternoon = 'afternoon'; // 12:00–17:00
    case Evening = 'evening';     // from 17:00

    public function label(): string
    {
        return match ($this) {
            self::Any => __('Any time'),
            self::Morning => __('Morning'),
            self::Afternoon => __('Afternoon'),
            self::Evening => __('Evening'),
        };
    }

    public function includesHour(int $hour): bool
    {
        return match ($this) {
            self::Any => true,
            self::Morning => $hour < 12,
            self::Afternoon => $hour >= 12 && $hour < 17,
            self::Evening => $hour >= 17,
        };
    }
}
