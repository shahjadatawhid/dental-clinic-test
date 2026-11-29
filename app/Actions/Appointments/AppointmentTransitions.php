<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Validation\ValidationException;

final class AppointmentTransitions
{
    /** Refuse a status change AppointmentStatus::next() does not allow, in plain words. */
    public static function assertCan(Appointment $appointment, AppointmentStatus $to): void
    {
        if (! $appointment->status->canChangeTo($to)) {
            throw ValidationException::withMessages(['status' => __('A :from appointment cannot be marked :to.', [
                'from' => mb_strtolower($appointment->status->label()),
                'to' => mb_strtolower($to->label()),
            ])]);
        }
    }
}
