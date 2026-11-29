<?php

namespace App\Enums;

enum MedicineForm: string
{
    case Tablet = 'tablet';
    case Capsule = 'capsule';
    case Syrup = 'syrup';
    case Suspension = 'suspension';
    case Mouthwash = 'mouthwash';
    case Gel = 'gel';
    case Ointment = 'ointment';
    case Paste = 'paste';
    case Drops = 'drops';
    case Injection = 'injection';
    case Spray = 'spray';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Tablet => __('Tablet'),
            self::Capsule => __('Capsule'),
            self::Syrup => __('Syrup'),
            self::Suspension => __('Suspension'),
            self::Mouthwash => __('Mouthwash'),
            self::Gel => __('Gel'),
            self::Ointment => __('Ointment'),
            self::Paste => __('Paste'),
            self::Drops => __('Drops'),
            self::Injection => __('Injection'),
            self::Spray => __('Spray'),
            self::Other => __('Other'),
        };
    }

    /** As written on a prescription: "Tab.", "Cap.", "Syp."… */
    public function abbreviation(): string
    {
        return match ($this) {
            self::Tablet => 'Tab.',
            self::Capsule => 'Cap.',
            self::Syrup => 'Syp.',
            self::Suspension => 'Susp.',
            self::Mouthwash => 'M/W',
            self::Gel => 'Gel',
            self::Ointment => 'Oint.',
            self::Paste => 'Paste',
            self::Drops => 'Drops',
            self::Injection => 'Inj.',
            self::Spray => 'Spray',
            self::Other => '',
        };
    }

    /** "Tab", "tablet", "TAB." → Tablet; for CSV import. */
    public static function fromText(?string $text): ?self
    {
        $t = strtolower(trim((string) $text, " .\t"));
        if ($t === '') {
            return null;
        }
        foreach (self::cases() as $case) {
            if ($t === $case->value || $t === strtolower(trim($case->abbreviation(), '.')) || $t === strtolower($case->label())) {
                return $case;
            }
        }

        return match ($t) {
            'tabs', 'tablets' => self::Tablet,
            'caps', 'capsules' => self::Capsule,
            'syr', 'syrp' => self::Syrup,
            'mouth wash' => self::Mouthwash,
            'oint', 'cream' => self::Ointment,
            'inj', 'injections' => self::Injection,
            'drop' => self::Drops,
            default => null,
        };
    }
}
