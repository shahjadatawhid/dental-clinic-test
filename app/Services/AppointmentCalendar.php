<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Chair;
use App\Models\Doctor;
use App\Support\Week;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Builds the calendar grid: columns (doctors, chairs or days), each with the doctor's
 * working periods (shaded as bookable) and the appointments to draw. Times are minutes
 * from midnight so the view can place blocks with simple arithmetic.
 *
 * @phpstan-type Column array{key: string, label: string, sub: string|null, color: string, date: string, doctor_id: int|null, periods: list<array{0: int, 1: int}>, appointments: Collection<int, Appointment>}
 * @phpstan-type Grid array{from: int, to: int, columns: list<Column>}
 */
class AppointmentCalendar
{
    /** Shown even on an empty day. */
    private const DEFAULT_FROM = 9 * 60;

    private const DEFAULT_TO = 21 * 60;

    public function __construct(private DoctorAvailability $hours) {}

    /**
     * One day, a column per doctor (who works or has bookings that day) or per chair.
     *
     * @param  list<int>|null  $onlyDoctorIds  limit to these doctors (a doctor's own view, or a filter)
     * @return Grid
     */
    public function day(CarbonInterface $date, string $by = 'doctor', ?array $onlyDoctorIds = null, bool $withCancelled = false): array
    {
        $day = CarbonImmutable::parse($date->toDateString());
        $appointments = $this->appointments($day, $day->addDay(), $onlyDoctorIds, $withCancelled);

        $columns = $by === 'chair'
            ? $this->chairColumns($day, $appointments)
            : $this->doctorColumns($day, $appointments, $onlyDoctorIds);

        return $this->withRange($columns);
    }

    /**
     * Saturday → Friday around the date, for one doctor.
     *
     * @return Grid
     */
    public function week(CarbonInterface $date, Doctor $doctor, bool $withCancelled = false): array
    {
        $day = CarbonImmutable::parse($date->toDateString());
        $saturday = $day->subDays((7 + $day->dayOfWeek - CarbonInterface::SATURDAY) % 7);
        $appointments = $this->appointments($saturday, $saturday->addDays(7), [$doctor->id], $withCancelled);

        $columns = [];
        foreach (range(0, 6) as $i) {
            $d = $saturday->addDays($i);
            $columns[] = [
                'key' => $d->toDateString(),
                'label' => Week::short($d->dayOfWeek).' '.$d->format('j M'),
                'sub' => null,
                'color' => $doctor->calendar_color,
                'date' => $d->toDateString(),
                'doctor_id' => $doctor->id,
                'periods' => $this->periods($doctor, $d),
                'appointments' => $appointments->filter(fn (Appointment $a) => $a->starts_at->isSameDay($d))->values(),
            ];
        }

        return $this->withRange($columns);
    }

    /** @return Collection<int, Appointment> */
    private function appointments(CarbonImmutable $from, CarbonImmutable $to, ?array $doctorIds, bool $withCancelled): Collection
    {
        return Appointment::query()
            ->with(['patient:id,full_name,patient_code', 'type:id,name,color', 'doctor:id,staff_id,calendar_color', 'doctor.staff:id,full_name', 'chair.room'])
            ->where('starts_at', '>=', $from)->where('starts_at', '<', $to)
            ->when($doctorIds !== null, fn ($q) => $q->whereIn('doctor_id', $doctorIds))
            ->when(! $withCancelled, fn ($q) => $q->where('status', '!=', AppointmentStatus::Cancelled->value))
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @param  list<int>|null  $onlyDoctorIds
     * @return list<Column>
     */
    private function doctorColumns(CarbonImmutable $day, Collection $appointments, ?array $onlyDoctorIds): array
    {
        $doctors = Doctor::query()->with('staff:id,full_name')
            ->when($onlyDoctorIds !== null, fn ($q) => $q->whereIn('id', $onlyDoctorIds), fn ($q) => $q->bookable())
            ->get()
            ->merge(Doctor::with('staff:id,full_name')->whereIn('id', $appointments->pluck('doctor_id')->unique())->get())
            ->unique('id');

        return $doctors
            ->map(fn (Doctor $d) => [
                'key' => 'doctor-'.$d->id,
                'label' => $d->staff->full_name ?? '?',
                'sub' => $d->specialty,
                'color' => $d->calendar_color,
                'date' => $day->toDateString(),
                'doctor_id' => $d->id,
                'periods' => $this->periods($d, $day),
                'appointments' => $appointments->where('doctor_id', $d->id)->values(),
            ])
            // Working that day, booked that day, or explicitly asked for.
            ->filter(fn (array $c) => $c['periods'] !== [] || $c['appointments']->isNotEmpty() || $onlyDoctorIds !== null)
            ->sortBy('label')
            ->values()->all();
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @return list<Column>
     */
    private function chairColumns(CarbonImmutable $day, Collection $appointments): array
    {
        $columns = Chair::usable()->with('room')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (Chair $c) => [
                'key' => 'chair-'.$c->id,
                'label' => $c->label,
                'sub' => null,
                'color' => '#64748b',
                'date' => $day->toDateString(),
                'doctor_id' => null,
                'periods' => [],
                'appointments' => $appointments->where('chair_id', $c->id)->values(),
            ])->all();

        $noChair = $appointments->whereNull('chair_id')->values();
        if ($noChair->isNotEmpty()) {
            $columns[] = [
                'key' => 'chair-none', 'label' => __('No chair'), 'sub' => null, 'color' => '#64748b',
                'date' => $day->toDateString(), 'doctor_id' => null, 'periods' => [], 'appointments' => $noChair,
            ];
        }

        return $columns;
    }

    /** @return list<array{0: int, 1: int}> working periods as minutes from midnight */
    private function periods(Doctor $doctor, CarbonImmutable $day): array
    {
        return array_map(
            fn (array $p) => [self::minutes($p['start']), self::minutes($p['end'])],
            $this->hours->workingPeriods($doctor, $day),
        );
    }

    public static function minutes(CarbonInterface $time): int
    {
        return $time->hour * 60 + $time->minute;
    }

    /**
     * Visible hours: whole hours covering every period and appointment (default 9–21).
     *
     * @param  list<Column>  $columns
     * @return Grid
     */
    private function withRange(array $columns): array
    {
        $from = self::DEFAULT_FROM;
        $to = self::DEFAULT_TO;

        foreach ($columns as $c) {
            foreach ($c['periods'] as [$start, $end]) {
                $from = min($from, $start);
                $to = max($to, $end);
            }
            foreach ($c['appointments'] as $a) {
                $from = min($from, self::minutes($a->starts_at));
                $to = max($to, $a->ends_at->isSameDay($a->starts_at) ? self::minutes($a->ends_at) : 24 * 60);
            }
        }

        return ['from' => intdiv($from, 60) * 60, 'to' => min(24 * 60, (int) ceil($to / 60) * 60), 'columns' => $columns];
    }
}
