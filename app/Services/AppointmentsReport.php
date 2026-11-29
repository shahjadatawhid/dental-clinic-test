<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use Carbon\CarbonInterface;

/**
 * Appointments in a date range, counted per doctor and per status, with the no-show rate:
 * no-shows ÷ (completed + no-shows), i.e. of the patients who were expected to come,
 * how many did not. Cancellations don't count either way.
 */
class AppointmentsReport
{
    public const MAX_DAYS = 366;

    /**
     * @return array{
     *   rows: list<array{doctor: Doctor, counts: array<string, int>, total: int, no_show_rate: int|null}>,
     *   totals: array<string, int>,
     *   total: int,
     *   no_show_rate: int|null,
     * }
     */
    public function between(CarbonInterface $from, CarbonInterface $to): array
    {
        $counts = Appointment::query()
            ->selectRaw('doctor_id, status, count(*) as n')
            ->where('starts_at', '>=', $from->copy()->startOfDay())
            ->where('starts_at', '<', $to->copy()->addDay()->startOfDay())
            ->groupBy('doctor_id', 'status')
            ->toBase() // plain rows: doctor_id, status (string), n
            ->get();

        $zero = collect(AppointmentStatus::cases())->mapWithKeys(fn ($s) => [$s->value => 0])->all();
        $doctors = Doctor::with('staff:id,full_name')->whereIn('id', $counts->pluck('doctor_id')->unique())->get()->keyBy('id');

        $rows = [];
        $totals = $zero;
        foreach ($counts->groupBy('doctor_id') as $doctorId => $group) {
            $row = $zero;
            foreach ($group as $c) {
                $row[$c->status] = (int) $c->n;
                $totals[$c->status] += (int) $c->n;
            }
            $rows[] = [
                'doctor' => $doctors[$doctorId],
                'counts' => $row,
                'total' => array_sum($row),
                'no_show_rate' => self::rate($row),
            ];
        }
        usort($rows, fn ($a, $b) => strcmp($a['doctor']->staff->full_name ?? '', $b['doctor']->staff->full_name ?? ''));

        return ['rows' => $rows, 'totals' => $totals, 'total' => array_sum($totals), 'no_show_rate' => self::rate($totals)];
    }

    /** @param  array<string, int>  $counts  % of due appointments the patient missed */
    private static function rate(array $counts): ?int
    {
        $due = $counts[AppointmentStatus::Completed->value] + $counts[AppointmentStatus::NoShow->value];

        return $due === 0 ? null : (int) round($counts[AppointmentStatus::NoShow->value] * 100 / $due);
    }
}
