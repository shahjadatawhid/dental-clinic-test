<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The patient did not come. Only once the appointment time has started; can be undone
 * (No-show → Confirmed) if marked by mistake or the patient turns up late.
 */
class MarkNoShow
{
    public function handle(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            AppointmentTransitions::assertCan($appointment, AppointmentStatus::NoShow);

            if ($appointment->starts_at->isFuture()) {
                throw ValidationException::withMessages(['status' => __('The appointment has not started yet.')]);
            }

            $appointment->forceFill(['status' => AppointmentStatus::NoShow])->save();
            Audit::record('no_show', $appointment, 'Marked as no-show');

            return $appointment;
        });
    }
}
