<?php

namespace App\Enums;

enum AlertType: string
{
    case Allergy = 'allergy';
    case Condition = 'condition';   // e.g. diabetes, heart disease, bleeding disorder
    case Medication = 'medication'; // e.g. blood thinners
    case Pregnancy = 'pregnancy';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Allergy => __('Allergy'),
            self::Condition => __('Condition'),
            self::Medication => __('Medication'),
            self::Pregnancy => __('Pregnancy'),
            self::Other => __('Other'),
        };
    }
}
