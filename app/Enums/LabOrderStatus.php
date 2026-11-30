<?php

namespace App\Enums;

/**
 * created → sent → received → fitted; or cancelled (with a reason). A remake is a new
 * order pointing back to the one that had to be redone.
 */
enum LabOrderStatus: string
{
    case Created = 'created';
    case Sent = 'sent';
    case Received = 'received';
    case Fitted = 'fitted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Created => __('Not sent yet'),
            self::Sent => __('At the lab'),
            self::Received => __('Back from the lab'),
            self::Fitted => __('Fitted'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Created => 'zinc',
            self::Sent => 'amber',
            self::Received => 'sky',
            self::Fitted => 'green',
            self::Cancelled => 'zinc',
        };
    }

    /** Still waiting for the lab (counts towards overdue). */
    public function isAtLab(): bool
    {
        return $this === self::Sent;
    }
}
