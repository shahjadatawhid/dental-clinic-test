<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Patient;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The patient has arrived: status → Arrived, check-in time, and the next queue number
 * for today (1, 2, 3… restarting every day, shared by all doctors).
 *
 * A phone request (no patient record yet) must be linked to a patient first — pass
 * $patientId, e.g. right after registering them at the desk.
 */
class CheckInAppointment
{
    public function handle(Appointment $appointment, ?int $patientId = null): Appointment
    {
        return DB::transaction(fn () => $this->checkIn($appointment->id, $patientId));
    }

    private function checkIn(int $id, ?int $patientId): Appointment
    {
        $appointment = Appointment::query()->lockForUpdate()->findOrFail($id);

        if (! $appointment->starts_at->isToday()) {
            throw ValidationException::withMessages(['status' => __('Only today\'s appointments can be checked in.')]);
        }

        // A requested appointment is confirmed by the patient turning up.
        if ($appointment->status === AppointmentStatus::Requested) {
            $appointment->status = AppointmentStatus::Confirmed;
        }
        AppointmentTransitions::assertCan($appointment, AppointmentStatus::Arrived);

        if ($patientId !== null) {
            $patient = Patient::findOrFail($patientId);
            if ($patient->merged_into_id !== null) {
                throw ValidationException::withMessages(['patient_id' => __('This record was merged into another patient.')]);
            }
            $appointment->patient_id = $patient->id;
        }
        if ($appointment->patient_id === null) {
            throw ValidationException::withMessages(['patient_id' => __('Register or choose the patient before checking in.')]);
        }

        $today = today()->toDateString();
        $next = $this->nextQueueNumber($today);

        $appointment->forceFill([
            'status' => AppointmentStatus::Arrived,
            'checked_in_at' => now(),
            'queue_no' => $next,
            'queue_date' => $today,
        ])->save();

        Audit::record('checked_in', $appointment, "Checked in, queue no. {$next}");

        return $appointment;
    }

    /**
     * Bump today's counter in ONE statement: it creates the day's row or increments it,
     * taking an exclusive row lock held until this check-in commits, so simultaneous
     * check-ins take turns. (Insert-ignore + SELECT FOR UPDATE deadlocked: both desks got
     * a shared lock from the duplicate key and then waited for each other's upgrade.)
     */
    private function nextQueueNumber(string $day): int
    {
        DB::statement(
            'INSERT INTO queue_counters (queue_date, last_no) VALUES (?, 1)
             ON DUPLICATE KEY UPDATE last_no = last_no + 1',
            [$day],
        );

        // We hold the row lock, so this read sees our own increment.
        return (int) DB::table('queue_counters')->where('queue_date', $day)->value('last_no');
    }
}
