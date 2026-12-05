<?php

namespace App\Enums;

enum ProcedureCategory: string
{
    case Consultation = 'consultation';
    case Diagnostic = 'diagnostic';     // X-ray, OPG
    case Preventive = 'preventive';     // scaling, fluoride, sealant
    case Restorative = 'restorative';   // fillings
    case Endodontic = 'endodontic';     // root canal
    case Periodontic = 'periodontic';
    case Prosthodontic = 'prosthodontic'; // crowns, bridges, dentures
    case Orthodontic = 'orthodontic';
    case Surgery = 'surgery';           // extractions, minor surgery
    case Pediatric = 'pediatric';
    case Cosmetic = 'cosmetic';
    case Other = 'other';

    public function label(): string
    {
        return __(ucfirst($this->value));
    }
}
