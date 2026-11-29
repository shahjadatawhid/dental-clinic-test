<?php

namespace App\Actions\Appointments;

use App\Actions\Patients\RegisterPatient;
use App\Enums\AppointmentSource;
use App\Models\Appointment;
use Illuminate\Support\Facades\DB;

/**
 * A patient who came without a booking: (register them,) book from now with the chosen
 * doctor and check them in — all or nothing, so a failed booking leaves no half-made
 * patient or appointment behind.
 */
class RegisterWalkIn
{
    public function __construct(
        private BookAppointment $book,
        private CheckInAppointment $checkIn,
        private RegisterPatient $register,
    ) {}

    /**
     * @param  array<string, mixed>  $input  patient_id, or new_patient (full_name, phone, gender…);
     *                                       doctor_id, appointment_type_id, reason?, outside_hours_ok?
     */
    public function handle(array $input): Appointment
    {
        return DB::transaction(function () use ($input) {
            $patientId = $input['patient_id'] ?? null;
            if (! $patientId && isset($input['new_patient'])) {
                $patientId = $this->register->handle($input['new_patient'])->id;
            }

            $appointment = $this->book->handle([
                'patient_id' => $patientId,
                'doctor_id' => $input['doctor_id'] ?? null,
                'appointment_type_id' => $input['appointment_type_id'] ?? null,
                'starts_at' => now()->format('Y-m-d H:i'),
                'source' => AppointmentSource::WalkIn->value,
                'reason' => $input['reason'] ?? null,
                'outside_hours_ok' => $input['outside_hours_ok'] ?? false,
            ]);

            return $this->checkIn->handle($appointment);
        });
    }
}
