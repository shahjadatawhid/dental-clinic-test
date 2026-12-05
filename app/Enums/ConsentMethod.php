<?php

namespace App\Enums;

enum ConsentMethod: string
{
    case Signed = 'signed';
    case Thumbprint = 'thumbprint';
    case Verbal = 'verbal'; // said so in front of staff; the recorder is the witness

    public function label(): string
    {
        return match ($this) {
            self::Signed => __('Signed form'),
            self::Thumbprint => __('Thumbprint'),
            self::Verbal => __('Verbal'),
        };
    }
}
