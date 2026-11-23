<?php

namespace App\Enums;

/** How the booking reached the clinic. */
enum AppointmentSource: string
{
    case Phone = 'phone';
    case InPerson = 'in_person'; // booked at the front desk for a later time
    case WalkIn = 'walk_in';     // came without a booking, seen today
    case Portal = 'portal';      // patient booked online (later phase)

    public function label(): string
    {
        return match ($this) {
            self::Phone => __('Phone'),
            self::InPerson => __('At the desk'),
            self::WalkIn => __('Walk-in'),
            self::Portal => __('Online'),
        };
    }
}
