<?php

namespace App\Enums;

enum AlertSeverity: string
{
    case High = 'high';     // could cause serious harm (anaphylaxis, bleeding)
    case Medium = 'medium';
    case Low = 'low';

    public function label(): string
    {
        return match ($this) {
            self::High => __('High'),
            self::Medium => __('Medium'),
            self::Low => __('Low'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::High => 'red',
            self::Medium => 'amber',
            self::Low => 'zinc',
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::High => 0,
            self::Medium => 1,
            self::Low => 2,
        };
    }
}
