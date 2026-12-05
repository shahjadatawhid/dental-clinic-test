<?php

namespace App\Enums;

enum InventoryCategory: string
{
    case Consumable = 'consumable';     // cotton rolls, suction tips, bibs
    case Material = 'material';         // filling, impression, cements
    case Anaesthetic = 'anaesthetic';
    case Medicine = 'medicine';
    case Instrument = 'instrument';
    case Ppe = 'ppe';                   // gloves, masks, gowns
    case Sterilization = 'sterilization';
    case Office = 'office';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Consumable => __('Consumables'),
            self::Material => __('Dental materials'),
            self::Anaesthetic => __('Anaesthetic'),
            self::Medicine => __('Medicine'),
            self::Instrument => __('Instruments'),
            self::Ppe => __('Gloves & masks (PPE)'),
            self::Sterilization => __('Sterilization'),
            self::Office => __('Office'),
            self::Other => __('Other'),
        };
    }
}
