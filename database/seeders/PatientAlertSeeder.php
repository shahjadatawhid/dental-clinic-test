<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Enums\RoleName;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientAlert;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Medical alerts on some demo patients, so the red warnings on the profile, the queue and
 * the doctor's workspace can be shown. Half of them are on patients booked for today and
 * the coming days; one is resolved, to show the alert's history. Fictional, safe to run twice.
 */
class PatientAlertSeeder extends Seeder
{
    use GuardsAgainstProduction;

    /** type, title, severity, source, notes */
    private const ALERTS = [
        ['allergy', 'Penicillin', 'high', 'patient', 'Rash and swelling after amoxicillin in 2019.'],
        ['condition', 'Diabetes (type 2)', 'medium', 'patient', 'On metformin. Check sugar before surgery.'],
        ['medication', 'Blood thinner (warfarin)', 'high', 'document', 'Ask for the latest INR before any extraction.'],
        ['condition', 'High blood pressure', 'medium', 'doctor', 'BP 160/100 at the last visit.'],
        ['allergy', 'Latex', 'high', 'patient', 'Use nitrile gloves.'],
        ['pregnancy', 'Pregnant (second trimester)', 'medium', 'patient', 'Avoid X-rays unless needed; shield if taken.'],
        ['condition', 'Heart valve replacement', 'high', 'document', 'Antibiotic cover before invasive treatment, as advised by the cardiologist.'],
        ['allergy', 'Local anaesthetic with adrenaline', 'medium', 'patient', 'Felt palpitations; use plain mepivacaine.'],
        ['condition', 'Asthma', 'low', 'patient', 'Brings an inhaler; keep it at hand.'],
        ['medication', 'Bisphosphonates', 'high', 'document', 'Risk of jaw necrosis: avoid extractions where possible.'],
        ['allergy', 'Ibuprofen', 'medium', 'patient', 'Stomach bleeding in the past; use paracetamol.'],
        ['condition', 'Epilepsy', 'medium', 'patient', 'Last seizure 2022. Short appointments.'],
        ['other', 'Dental anxiety', 'low', 'doctor', 'Explain each step; agree on a stop signal.'],
        ['condition', 'Hepatitis B carrier', 'medium', 'document', 'Standard precautions.'],
    ];

    public function run(): void
    {
        $this->refuseInProduction();
        if (PatientAlert::query()->exists()) {
            return;
        }

        $doctor = User::query()->role(RoleName::Doctor->value)->value('id');

        // Patients coming today and soon, so the alert shows in the queue; then others.
        $soon = Appointment::query()->whereNotNull('patient_id')
            ->whereBetween('starts_at', [today(), today()->addDays(7)->endOfDay()])
            ->where('status', '!=', AppointmentStatus::Cancelled->value)
            ->orderBy('starts_at')->pluck('patient_id')->unique()->take(7);
        $others = Patient::query()->whereNull('merged_into_id')->where('is_active', true)
            ->whereNotIn('id', $soon)->inRandomOrder()->limit(count(self::ALERTS) - $soon->count())->pluck('id');
        $patients = $soon->concat($others)->values();

        $used = [];
        foreach (self::ALERTS as $i => [$type, $title, $severity, $source, $notes]) {
            $patientId = $type === 'pregnancy'   // only on a woman of the right age
                ? Patient::query()->where('gender', 'female')->whereBetween('date_of_birth', [today()->subYears(38), today()->subYears(22)])
                    ->whereNotIn('id', $used)->value('id')
                : $patients->first(fn ($id) => ! in_array($id, $used, true));
            if ($patientId === null) {
                continue;
            }
            $used[] = $patientId;
            $alert = new PatientAlert([
                'patient_id' => $patientId, 'type' => $type, 'title' => $title, 'severity' => $severity,
                'source' => $source, 'notes' => $notes, 'recorded_on' => today()->subDays(30 + $i * 11),
            ]);
            $alert->forceFill(['created_by' => $doctor, 'updated_by' => $doctor])->save();
        }

        // One that no longer applies: kept, with the reason.
        PatientAlert::query()->where('type', 'pregnancy')->first()?->forceFill([
            'resolved_at' => now()->subDays(3), 'resolved_by' => $doctor, 'resolve_reason' => 'Baby born; no longer pregnant',
        ])->save();
    }
}
