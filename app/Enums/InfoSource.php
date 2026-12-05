<?php

namespace App\Enums;

/** Where a piece of medical information came from. */
enum InfoSource: string
{
    case Patient = 'patient';       // the patient (or guardian) said so
    case Doctor = 'doctor';         // found on examination
    case Document = 'document';     // a prescription, report or letter
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Patient => __('Patient / guardian said'),
            self::Doctor => __('Doctor found'),
            self::Document => __('From a document'),
            self::Other => __('Other'),
        };
    }
}
