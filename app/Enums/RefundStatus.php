<?php

namespace App\Enums;

/**
 * requested → approved (draft voucher written) → paid (voucher paid: money left);
 * or rejected (with a reason); or cancelled (its voucher was voided).
 * Requested, approved and paid refunds hold the money: it is no longer the patient's credit.
 */
enum RefundStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case Paid = 'paid';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Requested => __('Requested'),
            self::Approved => __('Approved'),
            self::Paid => __('Paid'),
            self::Rejected => __('Rejected'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Requested => 'amber',
            self::Approved => 'sky',
            self::Paid => 'green',
            self::Rejected, self::Cancelled => 'zinc',
        };
    }

    /** @return list<string> statuses that take the money out of the patient's credit */
    public static function holdingValues(): array
    {
        return [self::Requested->value, self::Approved->value, self::Paid->value];
    }
}
