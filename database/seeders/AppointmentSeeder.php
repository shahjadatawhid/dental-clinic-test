<?php

namespace Database\Seeders;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Services\DoctorAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * M04 demo data: two weeks back and two weeks ahead of fictional appointments inside the
 * demo doctors' working hours (no double-booking: each doctor's day is filled in order,
 * in the chair of their routine). Past ones are completed / no-show / cancelled, future
 * ones confirmed / requested. Runs once (skips when appointments exist).
 */
class AppointmentSeeder extends Seeder
{
    use GuardsAgainstProduction;

    private const DAYS_BACK = 14;

    private const DAYS_AHEAD = 14;

    /** Share of free time that gets booked. */
    private const FILL = 0.6;

    public function __construct(private DoctorAvailability $hours) {}

    public function run(): void
    {
        $this->refuseInProduction();

        if (Appointment::exists()) {
            return;
        }
        if (AppointmentType::doesntExist()) {
            $this->call(AppointmentTypeSeeder::class);
        }

        $patients = Patient::active()->inRandomOrder()->limit(500)->pluck('id')->all();
        $types = AppointmentType::active()->get();
        $doctors = Doctor::bookable()->get();
        if ($patients === [] || $doctors->isEmpty()) {
            return;
        }

        $now = CarbonImmutable::now();
        $today = CarbonImmutable::today();

        for ($offset = -self::DAYS_BACK; $offset <= self::DAYS_AHEAD; $offset++) {
            $day = $today->addDays($offset);
            $busyPatients = []; // patient id => list of [start, end] that day

            foreach ($doctors as $doctor) {
                foreach ($this->hours->workingPeriods($doctor, $day) as $period) {
                    $t = CarbonImmutable::parse($period['start']);
                    $periodEnd = CarbonImmutable::parse($period['end']);

                    while ($t < $periodEnd) {
                        $type = $types->random();
                        $end = $t->addMinutes($type->default_minutes);
                        if ($end > $periodEnd) {
                            break;
                        }
                        if (! fake()->boolean((int) (self::FILL * 100))) {
                            $t = $t->addMinutes($doctor->slotMinutes());

                            continue;
                        }

                        $patientId = $this->freePatient($patients, $busyPatients, $t, $end);
                        $this->create($doctor, $period['chair_id'], $type, $patientId, $t, $end, $now);
                        $busyPatients[$patientId][] = [$t, $end];
                        $t = $end;
                    }
                }
            }
        }
    }

    /**
     * @param  list<int>  $patients
     * @param  array<int, list<array{0: CarbonImmutable, 1: CarbonImmutable}>>  $busy
     */
    private function freePatient(array $patients, array $busy, CarbonImmutable $start, CarbonImmutable $end): int
    {
        do {
            $id = $patients[array_rand($patients)];
            $clash = collect($busy[$id] ?? [])->contains(fn ($b) => $b[0] < $end && $b[1] > $start);
        } while ($clash);

        return $id;
    }

    private function create(Doctor $doctor, ?int $chairId, AppointmentType $type, int $patientId, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $now): void
    {
        $appointment = new Appointment([
            'patient_id' => $patientId,
            'doctor_id' => $doctor->id,
            'chair_id' => $chairId,
            'appointment_type_id' => $type->id,
            'starts_at' => $start,
            'ends_at' => $end,
            'source' => fake()->randomElement([AppointmentSource::Phone, AppointmentSource::Phone, AppointmentSource::InPerson, AppointmentSource::WalkIn]),
            'reason' => fake()->optional(0.5)->randomElement(['Toothache', 'Check-up', 'Bleeding gums', 'Broken filling', 'Cleaning', 'Follow-up after RCT', 'Loose tooth']),
        ]);

        $roll = fake()->numberBetween(1, 100);
        if ($end <= $now) {
            $status = $roll <= 85 ? AppointmentStatus::Completed : ($roll <= 91 ? AppointmentStatus::NoShow : AppointmentStatus::Cancelled);
        } elseif ($start <= $now) {
            $status = AppointmentStatus::InTreatment;
        } else {
            $status = $roll <= 85 ? AppointmentStatus::Confirmed : ($roll <= 93 ? AppointmentStatus::Requested : AppointmentStatus::Cancelled);
        }

        $appointment->status = $status;
        if (in_array($status, [AppointmentStatus::Completed, AppointmentStatus::InTreatment], true)) {
            $appointment->forceFill([
                'checked_in_at' => $start->subMinutes(fake()->numberBetween(2, 20)),
                'started_at' => $start->addMinutes(fake()->numberBetween(0, 10)),
                'completed_at' => $status === AppointmentStatus::Completed ? $end : null,
            ]);
        }
        if ($status === AppointmentStatus::Cancelled) {
            $appointment->forceFill([
                'cancelled_at' => $start->subDays(fake()->numberBetween(1, 3)),
                'cancelled_reason' => fake()->randomElement(['Patient is travelling', 'Feeling better', 'Exam at school', 'Rescheduling later']),
            ]);
        }

        $appointment->save();
    }
}
