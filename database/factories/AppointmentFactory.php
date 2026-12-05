<?php

namespace Database\Factories;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentType;
use App\Models\Doctor;
use App\Models\Patient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * Fictional appointments. Writes rows directly (no double-booking guard): tests that
 * need the guard book through the M04 actions.
 *
 * @extends Factory<Appointment>
 */
class AppointmentFactory extends Factory
{
    public function definition(): array
    {
        $starts = Carbon::parse(today()->toDateString().' 10:00');

        return [
            'patient_id' => Patient::factory(),
            'doctor_id' => Doctor::factory(),
            'chair_id' => null,
            'appointment_type_id' => AppointmentType::factory(),
            'starts_at' => $starts,
            'ends_at' => $starts->copy()->addMinutes(30),
            'source' => AppointmentSource::Phone,
            'reason' => fake()->optional(0.5)->randomElement(['Toothache', 'Check-up', 'Bleeding gums', 'Broken filling', 'Cleaning']),
        ];
    }

    /** At a given time for a number of minutes. */
    public function at(string $startsAt, int $minutes = 30): static
    {
        return $this->state(fn () => [
            'starts_at' => Carbon::parse($startsAt),
            'ends_at' => Carbon::parse($startsAt)->addMinutes($minutes),
        ]);
    }

    public function status(AppointmentStatus $status): static
    {
        return $this->afterMaking(fn (Appointment $a) => $a->status = $status);
    }

    /** A phone request from someone not registered yet. */
    public function requestFromNewPerson(): static
    {
        return $this->state(fn () => [
            'patient_id' => null,
            'requested_name' => fake_bd()->name(),
            'requested_phone' => fake_bd()->phone(),
        ])->status(AppointmentStatus::Requested);
    }
}
