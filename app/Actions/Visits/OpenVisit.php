<?php

namespace App\Actions\Visits;

use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opens the clinical visit for an appointment (called by StartTreatment), or directly
 * for a patient seen without an appointment. One visit per appointment: calling it
 * again returns the same visit.
 */
class OpenVisit
{
    public function forAppointment(Appointment $appointment): Visit
    {
        if ($appointment->patient_id === null) {
            throw ValidationException::withMessages(['patient_id' => __('Register the patient before starting the visit.')]);
        }

        return DB::transaction(function () use ($appointment) {
            $existing = Visit::query()->where('appointment_id', $appointment->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            return Visit::create([
                'appointment_id' => $appointment->id,
                'patient_id' => $appointment->patient_id,
                'doctor_id' => $appointment->doctor_id,
                'visit_date' => $appointment->starts_at->toDateString(),
                // What reception wrote ("toothache") is the starting point; the doctor edits it.
                'chief_complaint' => $appointment->reason,
            ]);
        });
    }

    /** A visit without an appointment (e.g. the doctor sees someone directly). */
    public function direct(Patient $patient, Doctor $doctor, ?string $complaint = null): Visit
    {
        if ($patient->merged_into_id !== null) {
            throw ValidationException::withMessages(['patient_id' => __('This record was merged into another patient.')]);
        }

        return Visit::create([
            'patient_id' => $patient->id,
            'doctor_id' => $doctor->id,
            'visit_date' => today(),
            'chief_complaint' => $complaint,
        ]);
    }
}
