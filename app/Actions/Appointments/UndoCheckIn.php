<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Checked in by mistake (wrong patient row): back to Confirmed. The queue number is not
 * reused that day, so printed tokens never collide.
 */
class UndoCheckIn
{
    public function handle(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            if ($appointment->status !== AppointmentStatus::Arrived) {
                throw ValidationException::withMessages(['status' => __('Only a checked-in patient who is still waiting can be un-checked.')]);
            }

            $old = $appointment->queue_no;
            $appointment->forceFill([
                'status' => AppointmentStatus::Confirmed,
                'checked_in_at' => null,
            ])->save();

            Audit::record('check_in_undone', $appointment, 'Check-in undone', ['queue_no' => $old]);

            return $appointment;
        });
    }
}
