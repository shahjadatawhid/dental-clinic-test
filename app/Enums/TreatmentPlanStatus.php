<?php

namespace App\Enums;

/**
 * proposed → accepted (patient agreed) or rejected → in progress (first item done) →
 * done (every item done or cancelled). Any open plan can be cancelled with a reason.
 */
enum TreatmentPlanStatus: string
{
    case Proposed = 'proposed';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Proposed => __('Proposed'),
            self::Accepted => __('Accepted'),
            self::Rejected => __('Rejected'),
            self::InProgress => __('In progress'),
            self::Done => __('Done'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Proposed => 'amber',
            self::Accepted => 'sky',
            self::InProgress => 'indigo',
            self::Done => 'green',
            self::Rejected, self::Cancelled => 'zinc',
        };
    }

    /** Still something to do (or decide). */
    public function isOpen(): bool
    {
        return in_array($this, [self::Proposed, self::Accepted, self::InProgress], true);
    }

    /** The patient agreed; work can be done against it. */
    public function isAgreed(): bool
    {
        return in_array($this, [self::Accepted, self::InProgress], true);
    }
}
