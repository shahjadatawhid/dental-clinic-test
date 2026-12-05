<?php

namespace App\Enums;

enum ShareChannel: string
{
    case Print = 'print';
    case Link = 'link';

    public function label(): string
    {
        return match ($this) {
            self::Print => __('Printed'),
            self::Link => __('Shared link'),
        };
    }
}
