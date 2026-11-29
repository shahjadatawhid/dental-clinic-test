<?php

namespace App\Actions\Appointments;

use App\Models\Appointment;
use Illuminate\Validation\ValidationException;

/**
 * The doctor or chair is already booked for (part of) the requested time.
 * A ValidationException, so screens show it under the time field like any other error.
 */
class SlotTaken extends ValidationException
{
    public ?Appointment $clash = null;

    public static function for(string $message, Appointment $clash): self
    {
        $e = static::withMessages(['starts_at' => $message]);
        $e->clash = $clash;

        return $e;
    }
}
