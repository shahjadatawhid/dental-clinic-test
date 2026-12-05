<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\PrescriptionStatus;
use App\Models\Appointment;
use App\Models\Prescription;
use App\Models\Visit;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who should come back (M13-04), for the front desk to call:
 *
 *  - Follow-ups: current prescriptions whose follow-up date is in the range. Each is
 *      came   — the patient had a later visit with the clinic,
 *      booked — they have an appointment booked after the prescription,
 *      missed — the date has passed and neither,
 *      due    — the date is today or later and nothing is booked.
 *  - No-shows: appointments in the range the patient didn't come to, and they have
 *    neither visited nor booked since.
 *
 * Only what is needed to call and book: name, code, phone, doctor, dates. No clinical detail.
 *
 * @phpstan-type FollowUp array{prescription: Prescription, status: 'came'|'booked'|'missed'|'due', next: Appointment|null, came_on: CarbonInterface|null}
 */
class FollowUpsReport
{
    public const MAX_DAYS = 366;

    public const STATUSES = ['missed', 'due', 'booked', 'came'];

    /** @return list<FollowUp> missed first, then due, booked, came; by follow-up date */
    public function followUps(CarbonInterface $from, CarbonInterface $to, ?int $doctorId = null): array
    {
        $prescriptions = Prescription::query()
            ->with(['patient:id,full_name,patient_code,phone', 'doctor.staff:id,full_name', 'visit:id,visit_date'])
            ->where('status', PrescriptionStatus::Issued->value)
            ->whereBetween('follow_up_on', [$from->toDateString(), $to->toDateString()])
            ->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
            ->orderBy('follow_up_on')->orderBy('id')
            ->get();
        if ($prescriptions->isEmpty()) {
            return [];
        }

        $patientIds = $prescriptions->pluck('patient_id')->unique()->all();
        $visits = Visit::query()->whereIn('patient_id', $patientIds)->get(['id', 'patient_id', 'visit_date'])->groupBy('patient_id');
        $booked = $this->bookedAfter($patientIds, $prescriptions->min('issued_at'));
        $today = today();

        $rows = [];
        foreach ($prescriptions as $rx) {
            $cameOn = $visits->get($rx->patient_id, collect())
                ->filter(fn (Visit $v) => $v->visit_date->gt($rx->visit->visit_date))
                ->min('visit_date');
            $next = $booked->get($rx->patient_id, collect())->first(fn (Appointment $a) => $a->starts_at->gt($rx->issued_at ?? $rx->created_at));
            $status = match (true) {
                $cameOn !== null => 'came',
                $next !== null => 'booked',
                $rx->follow_up_on->lt($today) => 'missed',
                default => 'due',
            };
            $rows[] = ['prescription' => $rx, 'status' => $status, 'next' => $next, 'came_on' => $cameOn ? Carbon::parse($cameOn) : null];
        }

        usort($rows, fn ($a, $b) => [array_search($a['status'], self::STATUSES, true), $a['prescription']->follow_up_on]
            <=> [array_search($b['status'], self::STATUSES, true), $b['prescription']->follow_up_on]);

        return $rows;
    }

    /** @return Collection<int, Appointment> no-shows in the range not followed by a visit or booking */
    public function noShows(CarbonInterface $from, CarbonInterface $to, ?int $doctorId = null): Collection
    {
        $missed = Appointment::query()
            ->with(['patient:id,full_name,patient_code,phone', 'doctor.staff:id,full_name', 'type:id,name'])
            ->where('status', AppointmentStatus::NoShow->value)
            ->whereNotNull('patient_id')
            ->where('starts_at', '>=', $from->copy()->startOfDay())
            ->where('starts_at', '<', $to->copy()->addDay()->startOfDay())
            ->when($doctorId, fn ($q) => $q->where('doctor_id', $doctorId))
            ->orderBy('starts_at')
            ->get();
        if ($missed->isEmpty()) {
            return $missed;
        }

        $patientIds = $missed->pluck('patient_id')->unique()->all();
        $since = $missed->min('starts_at');
        $later = Appointment::query()->whereIn('patient_id', $patientIds)->where('starts_at', '>', $since)
            ->whereIn('status', [...AppointmentStatus::slotHoldingValues(), AppointmentStatus::Completed->value])
            ->get(['id', 'patient_id', 'starts_at'])->groupBy('patient_id');
        $visits = Visit::query()->whereIn('patient_id', $patientIds)->where('visit_date', '>=', Carbon::parse($since)->toDateString())
            ->get(['id', 'patient_id', 'visit_date'])->groupBy('patient_id');

        // One line per patient: their latest missed appointment, if nothing came after it.
        return $missed->groupBy('patient_id')->map(fn (Collection $list) => $list->sortByDesc('starts_at')->first())
            ->reject(fn (Appointment $a) => $later->get($a->patient_id, collect())->contains(fn ($b) => $b->starts_at->gt($a->starts_at))
                || $visits->get($a->patient_id, collect())->contains(fn ($v) => $v->visit_date->gte($a->starts_at->copy()->startOfDay())))
            ->sortBy('starts_at')
            ->values();
    }

    /** @param  list<int>  $patientIds @return Collection<int, Collection<int, Appointment>> patient => booked appointments, soonest first */
    private function bookedAfter(array $patientIds, mixed $since): Collection
    {
        return Appointment::query()
            ->with('doctor.staff:id,full_name')
            ->whereIn('patient_id', $patientIds)
            ->whereIn('status', AppointmentStatus::slotHoldingValues())
            ->where('starts_at', '>', $since ?? now()->subYears(5))
            ->orderBy('starts_at')
            ->get()
            ->groupBy('patient_id');
    }
}
