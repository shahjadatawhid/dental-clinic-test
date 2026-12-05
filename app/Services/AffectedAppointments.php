<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Appointments that new leave, blocked time or a clinic holiday falls on. They are NOT
 * moved or cancelled automatically: the screen lists them so reception can call the
 * patients and reschedule.
 */
class AffectedAppointments
{
    /** Still to happen: not yet started, finished, cancelled or missed. */
    private const OPEN = [AppointmentStatus::Requested, AppointmentStatus::Confirmed, AppointmentStatus::Arrived];

    /** @return Collection<int, Appointment> one doctor's open appointments in [from, to) */
    public function forDoctor(int $doctorId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->open($from, $to)->where('doctor_id', $doctorId)->get();
    }

    /** @return Collection<int, Appointment> every doctor's open appointments in [from, to) */
    public function forClinic(CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->open($from, $to)->get();
    }

    /** "Mon 1 Dec 10:00 · Nusrat Jahan · Dr. Farhana Islam" */
    public static function describe(Appointment $appointment): string
    {
        return $appointment->starts_at->format('D j M H:i').' · '.$appointment->displayName()
            .' · '.($appointment->doctor->staff->full_name ?? '');
    }

    /** @return Builder<Appointment> */
    private function open(CarbonInterface $from, CarbonInterface $to)
    {
        return Appointment::query()
            ->with(['patient:id,full_name', 'doctor.staff:id,full_name'])
            ->whereIn('status', array_map(fn (AppointmentStatus $s) => $s->value, self::OPEN))
            ->overlapping($from, $to)
            ->orderBy('starts_at');
    }
}
