<?php

namespace Database\Factories;

use App\Models\AppointmentType;
use App\Models\Patient;
use App\Models\WaitlistEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WaitlistEntry> */
class WaitlistEntryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'doctor_id' => null,
            'appointment_type_id' => AppointmentType::factory(),
            'preferred_from' => today(),
            'preferred_to' => today()->addDays(7),
            'preferred_time' => 'any',
        ];
    }
}
