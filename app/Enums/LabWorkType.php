<?php

namespace App\Enums;

enum LabWorkType: string
{
    case Crown = 'crown';
    case Bridge = 'bridge';
    case Veneer = 'veneer';
    case InlayOnlay = 'inlay_onlay';
    case CompleteDenture = 'complete_denture';
    case PartialDenture = 'partial_denture';
    case NightGuard = 'night_guard';
    case Aligner = 'aligner';
    case Retainer = 'retainer';
    case ImplantCrown = 'implant_crown';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Crown => __('Crown'),
            self::Bridge => __('Bridge'),
            self::Veneer => __('Veneer'),
            self::InlayOnlay => __('Inlay / onlay'),
            self::CompleteDenture => __('Complete denture'),
            self::PartialDenture => __('Partial denture'),
            self::NightGuard => __('Night guard'),
            self::Aligner => __('Aligner'),
            self::Retainer => __('Retainer'),
            self::ImplantCrown => __('Implant crown'),
            self::Other => __('Other'),
        };
    }
}
