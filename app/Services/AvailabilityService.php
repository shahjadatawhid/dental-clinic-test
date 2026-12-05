<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Chair;
use App\Models\Doctor;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Free appointment slots:
 *   doctor's working periods (DoctorAvailability: routine − holiday − leave/blocked)
 *   − the doctor's existing bookings
 *   − times when no chair is free (the routine's chair, or any usable chair)
 *   − times already past.
 *
 * Slots start on a grid (the doctor's usual slot length, from the start of each working
 * period) and last as long as the appointment type needs. Showing a slot is not a
 * promise: BookAppointment re-checks with SlotGuard inside its transaction.
 */
class AvailabilityService
{
    public function __construct(private DoctorAvailability $hours) {}

    /**
     * @param  int  $minutes  how long the appointment takes (appointment type)
     * @param  int|null  $step  grid between possible start times; default the doctor's slot length
     * @param  int|null  $ignoreAppointmentId  an appointment being moved (its own time counts as free)
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, chair_id: int|null}>
     */
    public function freeSlots(Doctor $doctor, CarbonInterface $date, int $minutes, ?int $step = null, ?int $ignoreAppointmentId = null): array
    {
        $step ??= $doctor->slotMinutes();
        $day = CarbonImmutable::parse($date->toDateString());
        $periods = $this->hours->workingPeriods($doctor, $day);
        if ($periods === [] || $minutes < 1 || $step < 1) {
            return [];
        }

        $doctorBusy = $this->busy(Appointment::where('doctor_id', $doctor->id)->onDate($day)->holdingSlot()
            ->when($ignoreAppointmentId, fn ($q) => $q->whereKeyNot($ignoreAppointmentId))->get());
        $chairBusy = Appointment::whereNotNull('chair_id')->onDate($day)->holdingSlot()
            ->when($ignoreAppointmentId, fn ($q) => $q->whereKeyNot($ignoreAppointmentId))->get()
            ->groupBy('chair_id')->map(fn (Collection $a) => $this->busy($a));
        $anyChair = Chair::usable()->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
        $now = CarbonImmutable::now();

        $slots = [];
        foreach ($periods as $period) {
            // The routine's chair if it names one, otherwise whichever usable chair is free.
            $chairs = $period['chair_id'] !== null ? [$period['chair_id']] : $anyChair;

            for ($start = $period['start']; $start->addMinutes($minutes) <= $period['end']; $start = $start->addMinutes($step)) {
                $end = $start->addMinutes($minutes);
                if ($start < $now || $this->clashes($doctorBusy, $start, $end)) {
                    continue;
                }

                $chair = $this->freeChair($chairs, $chairBusy, $start, $end);
                if ($chair === false) {
                    continue; // every chair is taken
                }
                $slots[] = ['start' => $start, 'end' => $end, 'chair_id' => $chair];
            }
        }

        return $slots;
    }

    /**
     * Other doctors' free slots that day, for when the preferred doctor has none.
     * Only suggested: the patient chooses; reception never switches doctors silently.
     *
     * @return Collection<int, array{doctor: Doctor, slots: non-empty-list<array{start: CarbonImmutable, end: CarbonImmutable, chair_id: int|null}>}>
     */
    public function otherDoctors(CarbonInterface $date, int $minutes, ?int $exceptDoctorId = null): Collection
    {
        return Doctor::bookable()->with('staff:id,full_name')
            ->when($exceptDoctorId, fn ($q) => $q->whereKeyNot($exceptDoctorId))
            ->get()
            ->map(fn (Doctor $d) => ['doctor' => $d, 'slots' => $this->freeSlots($d, $date, $minutes)])
            ->filter(fn (array $row) => $row['slots'] !== [])
            ->values();
    }

    /** Is [start, end) fully inside the doctor's working periods that day? */
    public function withinWorkingHours(Doctor $doctor, CarbonInterface $start, CarbonInterface $end): bool
    {
        foreach ($this->hours->workingPeriods($doctor, $start) as $period) {
            if ($start >= $period['start'] && $end <= $period['end']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The chair to use for [start, end): the one in the doctor's routine block covering
     * that time if it is free, otherwise the first free usable chair. Null when the
     * clinic has no chairs set up; false when every candidate chair is taken.
     *
     * @param  int|null  $ignoreAppointmentId  the appointment being moved
     */
    public function chairFor(Doctor $doctor, CarbonInterface $start, CarbonInterface $end, ?int $ignoreAppointmentId = null): int|null|false
    {
        $start = CarbonImmutable::parse($start);
        $end = CarbonImmutable::parse($end);

        $routineChair = null;
        foreach ($this->hours->workingPeriods($doctor, $start) as $period) {
            if ($start >= $period['start'] && $end <= $period['end']) {
                $routineChair = $period['chair_id'];
            }
        }

        $chairs = $routineChair !== null
            ? [$routineChair]
            : Chair::usable()->orderBy('sort_order')->orderBy('id')->pluck('id')->all();

        $busy = Appointment::whereIn('chair_id', $chairs)->holdingSlot()->overlapping($start, $end)
            ->when($ignoreAppointmentId, fn ($q) => $q->whereKeyNot($ignoreAppointmentId))
            ->get()->groupBy('chair_id')->map(fn (Collection $a) => $this->busy($a));

        return $this->freeChair($chairs, $busy, $start, $end);
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function busy(Collection $appointments): array
    {
        return $appointments
            ->map(fn (Appointment $a) => [CarbonImmutable::parse($a->starts_at), CarbonImmutable::parse($a->ends_at)])
            ->values()->all();
    }

    /** @param  list<array{0: CarbonImmutable, 1: CarbonImmutable}>  $busy */
    private function clashes(array $busy, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        foreach ($busy as [$from, $to]) {
            if ($from < $end && $to > $start) {
                return true;
            }
        }

        return false;
    }

    /**
     * First chair free for [start, end); null when the clinic has no chairs set up
     * (booking without a chair), false when every chair is taken.
     *
     * @param  list<int>  $chairs
     * @param  Collection<int|string, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>  $chairBusy
     */
    private function freeChair(array $chairs, Collection $chairBusy, CarbonImmutable $start, CarbonImmutable $end): int|null|false
    {
        if ($chairs === []) {
            return null;
        }

        foreach ($chairs as $chairId) {
            if (! $this->clashes($chairBusy->get($chairId, []), $start, $end)) {
                return $chairId;
            }
        }

        return false;
    }
}
