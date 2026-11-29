<?php

namespace App\Actions\Appointments;

use App\Actions\Visits\OpenVisit;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The doctor calls the patient in: Arrived → In treatment, and the clinical visit opens
 * (one per appointment, in the same transaction). A doctor sees one patient at a time,
 * so the previous one must be finished first.
 */
class StartTreatment
{
    public function __construct(private OpenVisit $openVisit) {}

    public function handle(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            // Lock order as everywhere: doctor, then appointment.
            Doctor::query()->lockForUpdate()->findOrFail($appointment->doctor_id);
            $appointment = Appointment::query()->with('patient')->lockForUpdate()->findOrFail($appointment->id);
            AppointmentTransitions::assertCan($appointment, AppointmentStatus::InTreatment);

            $current = Appointment::query()->with('patient')
                ->where('doctor_id', $appointment->doctor_id)
                ->where('status', AppointmentStatus::InTreatment->value)
                ->first();
            if ($current) {
                throw ValidationException::withMessages(['status' => __('Finish :name first.', ['name' => $current->displayName()])]);
            }

            $appointment->forceFill(['status' => AppointmentStatus::InTreatment, 'started_at' => now()])->save();
            $this->openVisit->forAppointment($appointment);
            Audit::record('treatment_started', $appointment, 'Treatment started');

            return $appointment;
        });
    }
}
