<?php

namespace App\Actions\Appointments;

use App\Models\Appointment;
use App\Models\Chair;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\AvailabilityService;
use App\Support\Phone;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Checks shared by BookAppointment and RescheduleAppointment.
 */
final class AppointmentInput
{
    /**
     * Blank strings → null, phone normalised, flag as boolean.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function clean(array $input): array
    {
        $input = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $input);

        if (array_key_exists('requested_phone', $input)) {
            $input['requested_phone'] = Phone::normalize($input['requested_phone']);
        }
        if (isset($input['requested_name'])) {
            $input['requested_name'] = preg_replace('/\s+/', ' ', $input['requested_name']);
        }
        $input['outside_hours_ok'] = filter_var($input['outside_hours_ok'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $input;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'requested_name.required_without' => __('Choose a patient, or enter the caller\'s name.'),
            'requested_phone.required_without' => __('Choose a patient, or enter the caller\'s phone.'),
            'requested_phone.regex' => __('Enter an 11-digit Bangladeshi mobile number, e.g. 01711000000.'),
            'appointment_type_id.exists' => __('Choose an active appointment type.'),
        ];
    }

    public static function assertNotPast(CarbonInterface $start): void
    {
        if ($start->lt(now()->subMinutes(BookAppointment::PAST_GRACE_MINUTES))) {
            throw ValidationException::withMessages(['starts_at' => __('This time has already passed.')]);
        }
    }

    /**
     * Outside the doctor's hours needs an explicit "book anyway". The error is on the
     * `outside_hours` key so the screen can show the question instead of a plain error.
     */
    public static function assertWithinHours(AvailabilityService $availability, Doctor $doctor, CarbonInterface $start, CarbonInterface $end, bool $confirmed): void
    {
        if ($confirmed || $availability->withinWorkingHours($doctor, $start, $end)) {
            return;
        }

        throw ValidationException::withMessages(['outside_hours' => __(':doctor is not working at :from–:to (day off, leave, holiday or outside their hours). Book anyway?', [
            'doctor' => $doctor->staff->full_name ?? __('The doctor'),
            'from' => $start->format('H:i'),
            'to' => $end->format('H:i'),
        ])]);
    }

    /** The chair asked for (must be usable), or the one AvailabilityService picks; null if the clinic has none. */
    public static function chair(AvailabilityService $availability, Doctor $doctor, CarbonInterface $start, CarbonInterface $end, mixed $chairId, ?int $ignoreAppointmentId = null): ?int
    {
        if ($chairId !== null) {
            if (! Chair::usable()->whereKey($chairId)->exists()) {
                throw ValidationException::withMessages(['chair_id' => __('This chair is not in use.')]);
            }

            return (int) $chairId;
        }

        $picked = $availability->chairFor($doctor, $start, $end, $ignoreAppointmentId);
        if ($picked === false) {
            throw ValidationException::withMessages(['chair_id' => __('No chair is free at this time.')]);
        }

        return $picked;
    }

    /** A patient can't be in two appointments at once (e.g. booked twice by two desks). */
    public static function assertPatientFree(Patient $patient, CarbonInterface $start, CarbonInterface $end, ?int $ignoreAppointmentId = null): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Check the patient inside the booking transaction.');
        }

        // Two desks booking the same patient with different doctors queue up here
        // (lock order everywhere: doctor, chair, [appointment], patient).
        Patient::query()->whereKey($patient->id)->lockForUpdate()->first();

        $clash = Appointment::with('doctor.staff:id,full_name')
            ->where('patient_id', $patient->id)
            ->holdingSlot()
            ->overlapping($start, $end)
            ->when($ignoreAppointmentId, fn ($q) => $q->whereKeyNot($ignoreAppointmentId))
            ->sharedLock()
            ->first();

        if ($clash) {
            throw ValidationException::withMessages(['patient_id' => __(':name already has an appointment :from–:to with :doctor.', [
                'name' => $patient->full_name,
                'from' => $clash->starts_at->format('H:i'),
                'to' => $clash->ends_at->format('H:i'),
                'doctor' => $clash->doctor->staff->full_name ?? __('another doctor'),
            ])]);
        }
    }
}
