<?php

namespace App\Enums;

enum MedicineRoute: string
{
    case Oral = 'oral';
    case Topical = 'topical';       // on the gum / skin
    case Rinse = 'rinse';           // mouthwash: rinse and spit
    case Sublingual = 'sublingual';
    case Intramuscular = 'im';
    case Intravenous = 'iv';
    case Local = 'local';           // local anaesthetic infiltration / block
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Oral => __('By mouth'),
            self::Topical => __('Apply on gum/skin'),
            self::Rinse => __('Rinse'),
            self::Sublingual => __('Under the tongue'),
            self::Intramuscular => __('IM injection'),
            self::Intravenous => __('IV injection'),
            self::Local => __('Local (dental)'),
            self::Other => __('Other'),
        };
    }

    public static function fromText(?string $text): ?self
    {
        $t = strtolower(trim((string) $text));

        return match (true) {
            $t === '' => null,
            in_array($t, ['oral', 'po', 'by mouth', 'mouth'], true) => self::Oral,
            in_array($t, ['topical', 'local application', 'apply'], true) => self::Topical,
            in_array($t, ['rinse', 'gargle', 'mouthwash'], true) => self::Rinse,
            in_array($t, ['sublingual', 'sl'], true) => self::Sublingual,
            in_array($t, ['im', 'intramuscular'], true) => self::Intramuscular,
            in_array($t, ['iv', 'intravenous'], true) => self::Intravenous,
            in_array($t, ['local', 'infiltration', 'block'], true) => self::Local,
            default => self::tryFrom($t),
        };
    }
}
