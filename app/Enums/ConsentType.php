<?php

namespace App\Enums;

enum ConsentType: string
{
    case Treatment = 'treatment';          // examination and routine treatment at the clinic
    case Procedure = 'procedure';          // a specific procedure: extraction, RCT, surgery…
    case Photos = 'photos';                // clinical photos for the record
    case Sharing = 'sharing';              // sharing records with a lab, specialist, insurer
    case Communication = 'communication';  // SMS / phone reminders

    public function label(): string
    {
        return match ($this) {
            self::Treatment => __('General treatment'),
            self::Procedure => __('Specific procedure'),
            self::Photos => __('Clinical photos'),
            self::Sharing => __('Sharing records'),
            self::Communication => __('SMS / phone reminders'),
        };
    }

    /** A specific procedure must say which. */
    public function needsDetails(): bool
    {
        return $this === self::Procedure;
    }
}
