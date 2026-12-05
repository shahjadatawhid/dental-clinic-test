<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The patient is done with the doctor: In treatment → Completed. Billing (M07) picks up
 * from here.
 */
class CompleteAppointment
{
    public function handle(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            AppointmentTransitions::assertCan($appointment, AppointmentStatus::Completed);

            $appointment->forceFill(['status' => AppointmentStatus::Completed, 'completed_at' => now()])->save();
            Audit::record('completed', $appointment, 'Appointment completed', [
                'minutes_with_doctor' => $appointment->started_at ? (int) $appointment->started_at->diffInMinutes(now()) : null,
            ]);

            return $appointment;
        });
    }
}
