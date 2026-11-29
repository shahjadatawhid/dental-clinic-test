<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Services\AvailabilityService;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Moves a requested/confirmed appointment to another time (and optionally another
 * doctor or chair). The same checks as booking apply; the appointment's own old time
 * never counts as a clash. Old and new times are kept in the audit log.
 */
class RescheduleAppointment
{
    /** Once the patient has arrived (or later), the appointment is no longer moved. */
    public const MOVABLE = [AppointmentStatus::Requested, AppointmentStatus::Confirmed];

    public function __construct(private SlotGuard $guard, private AvailabilityService $availability) {}

    /**
     * @param  array<string, mixed>  $input  starts_at, minutes? (default: keep length), doctor_id?, chair_id?,
     *                                       outside_hours_ok?, reason?
     */
    public function handle(Appointment $appointment, array $input): Appointment
    {
        $input = AppointmentInput::clean($input);

        $data = Validator::make($input, [
            'starts_at' => ['required', 'date'],
            'minutes' => ['nullable', 'integer', 'min:5', 'max:480'],
            'doctor_id' => ['nullable', 'integer', Rule::exists('doctors', 'id')],
            'chair_id' => ['nullable', 'integer', Rule::exists('chairs', 'id')],
            'outside_hours_ok' => ['boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ])->validate();

        $this->assertMovable($appointment);

        $doctor = Doctor::with('staff:id,full_name,is_active')->findOrFail($data['doctor_id'] ?? $appointment->doctor_id);
        if ($doctor->id !== $appointment->doctor_id && (! $doctor->is_bookable || ! $doctor->staff->is_active)) {
            throw ValidationException::withMessages(['doctor_id' => __('This doctor is not taking appointments.')]);
        }

        $start = Carbon::parse($data['starts_at'])->seconds(0);
        $end = $start->copy()->addMinutes((int) ($data['minutes'] ?? $appointment->minutes()));

        AppointmentInput::assertNotPast($start);
        AppointmentInput::assertWithinHours($this->availability, $doctor, $start, $end, (bool) ($data['outside_hours_ok'] ?? false));

        // Keep the chair when it is still free at the new time; otherwise pick again.
        $keepChair = $doctor->id === $appointment->doctor_id ? $appointment->chair_id : null;
        if ($keepChair !== null && ! isset($data['chair_id'])) {
            $taken = Appointment::where('chair_id', $keepChair)->holdingSlot()->overlapping($start, $end)->whereKeyNot($appointment->id)->exists();
            $keepChair = $taken ? null : $keepChair;
        }
        $chairId = AppointmentInput::chair($this->availability, $doctor, $start, $end, $data['chair_id'] ?? $keepChair, $appointment->id);

        return DB::transaction(function () use ($appointment, $doctor, $chairId, $start, $end, $data) {
            $this->guard->claim($doctor->id, $chairId, $start, $end, $appointment->id);

            $appointment = Appointment::query()->lockForUpdate()->findOrFail($appointment->id);
            $this->assertMovable($appointment); // someone may have checked them in meanwhile

            if ($appointment->patient !== null) {
                AppointmentInput::assertPatientFree($appointment->patient, $start, $end, $appointment->id);
            }

            $old = [
                'starts_at' => $appointment->starts_at->format('Y-m-d H:i'), 'ends_at' => $appointment->ends_at->format('H:i'),
                'doctor_id' => $appointment->doctor_id, 'chair_id' => $appointment->chair_id,
            ];

            $appointment->fill(['doctor_id' => $doctor->id, 'chair_id' => $chairId, 'starts_at' => $start, 'ends_at' => $end]);
            $appointment->save();

            Audit::record('rescheduled', $appointment, 'Appointment rescheduled', [
                'old' => $old,
                'new' => ['starts_at' => $start->format('Y-m-d H:i'), 'ends_at' => $end->format('H:i'), 'doctor_id' => $doctor->id, 'chair_id' => $chairId],
            ], reason: $data['reason'] ?? null);

            return $appointment;
        });
    }

    private function assertMovable(Appointment $appointment): void
    {
        if (! in_array($appointment->status, self::MOVABLE, true)) {
            throw ValidationException::withMessages(['starts_at' => __('A :status appointment can no longer be moved.', [
                'status' => mb_strtolower($appointment->status->label()),
            ])]);
        }
    }
}
