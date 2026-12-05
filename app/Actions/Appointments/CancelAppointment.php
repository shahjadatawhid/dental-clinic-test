<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cancels an appointment with a reason; the slot becomes free again. The appointment is
 * kept (never deleted) so the history shows it was booked and why it was cancelled.
 */
class CancelAppointment
{
    public function handle(Appointment $appointment, ?string $reason): Appointment
    {
        $reason = trim((string) $reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['cancelled_reason' => __('Please give a reason for cancelling.')]);
        }

        return DB::transaction(function () use ($appointment, $reason) {
            $appointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            AppointmentTransitions::assertCan($appointment, AppointmentStatus::Cancelled);

            $appointment->forceFill([
                'status' => AppointmentStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_reason' => mb_substr($reason, 0, 500),
            ])->save();

            Audit::record('cancelled', $appointment, 'Appointment cancelled', reason: $reason);

            return $appointment;
        });
    }
}
