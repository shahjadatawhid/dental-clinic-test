<?php

namespace App\Actions\Appointments;

use App\Actions\Patients\RegisterPatient;
use App\Enums\AppointmentSource;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Services\AvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A patient who came without a booking: (register them,) book from now with the chosen
 * doctor and check them in — all or nothing, so a failed booking leaves no half-made
 * patient or appointment behind.
 *
 * If the doctor or their chair is busy right now (another patient is being seen), the
 * walk-in is booked for the doctor's next free time today and waits in the queue —
 * found in testing phase 4: before, a walk-in could not be added while the doctor was busy.
 */
class RegisterWalkIn
{
    public function __construct(
        private BookAppointment $book,
        private CheckInAppointment $checkIn,
        private RegisterPatient $register,
        private AvailabilityService $availability,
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

            $book = fn (string $startsAt, ?int $chairId) => $this->book->handle([
                'patient_id' => $patientId,
                'doctor_id' => $input['doctor_id'] ?? null,
                'appointment_type_id' => $input['appointment_type_id'] ?? null,
                'starts_at' => $startsAt,
                'chair_id' => $chairId,
                'source' => AppointmentSource::WalkIn->value,
                'reason' => $input['reason'] ?? null,
                'outside_hours_ok' => $input['outside_hours_ok'] ?? false,
            ]);

            try {
                $appointment = $book(now()->format('Y-m-d H:i'), null);
            } catch (ValidationException $e) {
                if (array_intersect(array_keys($e->errors()), ['starts_at', 'chair_id']) === []) {
                    throw $e;
                }
                $next = $this->nextFreeToday((int) $input['doctor_id'], (int) $input['appointment_type_id']);
                if ($next === null) {
                    throw ValidationException::withMessages(['doctor_id' => __(':doctor has no free time left today. Choose another doctor.', [
                        'doctor' => Doctor::with('staff:id,full_name')->find($input['doctor_id'])?->staff->full_name ?? __('The doctor'),
                    ])]);
                }
                $appointment = $book($next['start']->format('Y-m-d H:i'), $next['chair_id']);
            }

            return $this->checkIn->handle($appointment);
        });
    }

    /** @return array{start: CarbonImmutable, end: CarbonImmutable, chair_id: int|null}|null */
    private function nextFreeToday(int $doctorId, int $typeId): ?array
    {
        $doctor = Doctor::find($doctorId);
        $minutes = AppointmentType::find($typeId)?->default_minutes;

        return $doctor && $minutes ? ($this->availability->freeSlots($doctor, today(), $minutes, step: 5)[0] ?? null) : null;
    }
}
