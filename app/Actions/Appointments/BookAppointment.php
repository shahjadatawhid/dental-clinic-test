<?php

namespace App\Actions\Appointments;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\AvailabilityService;
use App\Support\Phone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Books an appointment: for a registered patient, or (phone request) just a name and
 * phone. The doctor and chair are protected against double-booking by SlotGuard in the
 * same transaction as the save.
 *
 * Refused: times in the past, a patient already booked at that time, a merged patient
 * record. A time outside the doctor's working hours needs `outside_hours_ok` (the
 * screen asks "book anyway?") — e.g. a doctor staying late for an emergency.
 */
class BookAppointment
{
    /** Bookings may start a little in the past (reception typing while the patient sits down). */
    public const PAST_GRACE_MINUTES = 15;

    public function __construct(private SlotGuard $guard, private AvailabilityService $availability) {}

    /**
     * @param  array<string, mixed>  $input  patient_id | requested_name + requested_phone, doctor_id,
     *                                       appointment_type_id, starts_at, minutes?, chair_id?, source?,
     *                                       reason?, status? (requested|confirmed), outside_hours_ok?
     */
    public function handle(array $input): Appointment
    {
        $input = AppointmentInput::clean($input);

        $data = Validator::make($input, [
            'patient_id' => ['nullable', 'integer', Rule::exists('patients', 'id')],
            'requested_name' => ['required_without:patient_id', 'nullable', 'string', 'min:2', 'max:255'],
            'requested_phone' => ['required_without:patient_id', 'nullable', 'regex:'.Phone::BD_MOBILE],
            'doctor_id' => ['required', 'integer', Rule::exists('doctors', 'id')],
            'appointment_type_id' => ['required', 'integer', Rule::exists('appointment_types', 'id')->where('is_active', true)],
            'starts_at' => ['required', 'date'],
            'minutes' => ['nullable', 'integer', 'min:5', 'max:480'],
            'chair_id' => ['nullable', 'integer', Rule::exists('chairs', 'id')],
            'source' => ['nullable', Rule::enum(AppointmentSource::class)],
            'reason' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', Rule::in([AppointmentStatus::Requested->value, AppointmentStatus::Confirmed->value])],
            'outside_hours_ok' => ['boolean'],
        ], AppointmentInput::messages())->validate();

        $patient = isset($data['patient_id']) ? Patient::findOrFail($data['patient_id']) : null;
        if ($patient?->merged_into_id !== null) {
            throw ValidationException::withMessages(['patient_id' => __('This record was merged into :code. Book for that patient instead.', [
                'code' => $patient->mergedInto?->patient_code,
            ])]);
        }

        $doctor = Doctor::with('staff:id,full_name,is_active')->findOrFail($data['doctor_id']);
        if (! $doctor->is_bookable || ! $doctor->staff->is_active) {
            throw ValidationException::withMessages(['doctor_id' => __('This doctor is not taking appointments.')]);
        }

        $type = AppointmentType::findOrFail($data['appointment_type_id']);
        $start = Carbon::parse($data['starts_at'])->seconds(0);
        $end = $start->copy()->addMinutes((int) ($data['minutes'] ?? $type->default_minutes));

        AppointmentInput::assertNotPast($start);
        AppointmentInput::assertWithinHours($this->availability, $doctor, $start, $end, (bool) ($data['outside_hours_ok'] ?? false));
        $chairId = AppointmentInput::chair($this->availability, $doctor, $start, $end, $data['chair_id'] ?? null);

        return DB::transaction(function () use ($data, $patient, $doctor, $type, $start, $end, $chairId) {
            $this->guard->claim($doctor->id, $chairId, $start, $end);

            if ($patient !== null) {
                AppointmentInput::assertPatientFree($patient, $start, $end);
            }

            $appointment = new Appointment([
                'patient_id' => $patient?->id,
                'requested_name' => $patient ? null : $data['requested_name'],
                'requested_phone' => $patient ? null : $data['requested_phone'],
                'doctor_id' => $doctor->id,
                'chair_id' => $chairId,
                'appointment_type_id' => $type->id,
                'starts_at' => $start,
                'ends_at' => $end,
                'source' => $data['source'] ?? AppointmentSource::Phone->value,
                'reason' => $data['reason'] ?? null,
            ]);
            $appointment->status = AppointmentStatus::from($data['status'] ?? AppointmentStatus::Confirmed->value);
            $appointment->save();

            return $appointment;
        });
    }
}
