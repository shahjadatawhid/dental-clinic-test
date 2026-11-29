<?php

namespace App\Enums;

/**
 * draft (being written in the visit) → issued (numbered, in the patient's history) →
 * cancelled (with a reason) or replaced (a corrected one points back to it).
 */
enum PrescriptionStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Cancelled = 'cancelled';
    case Replaced = 'replaced';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Issued => __('Issued'),
            self::Cancelled => __('Cancelled'),
            self::Replaced => __('Replaced'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'amber',
            self::Issued => 'green',
            self::Cancelled, self::Replaced => 'zinc',
        };
    }

    /** What the patient should follow now. */
    public function isCurrent(): bool
    {
        return $this === self::Issued;
    }
}
