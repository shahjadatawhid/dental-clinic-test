<?php

namespace App\Enums;

enum PayeeType: string
{
    case Supplier = 'supplier';
    case Lab = 'lab';
    case Doctor = 'doctor';
    case Utility = 'utility';
    case Staff = 'staff';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Supplier => __('Supplier'),
            self::Lab => __('Dental lab'),
            self::Doctor => __('Doctor'),
            self::Utility => __('Utility'),
            self::Staff => __('Staff'),
            self::Other => __('Other'),
        };
    }
}
