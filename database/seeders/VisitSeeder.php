<?php

namespace Database\Seeders;

use App\Enums\AppointmentStatus;
use App\Enums\BillingStatus;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Procedure;
use App\Models\Treatment;
use App\Models\Visit;
use App\Support\Tooth;
use Illuminate\Database\Seeder;

/**
 * M05 demo data: a visit with fictional notes and 1–2 treatments for every completed or
 * in-treatment demo appointment that has none yet. Completed ones are closed. Safe to
 * run again.
 */
class VisitSeeder extends Seeder
{
    use GuardsAgainstProduction;

    /** [complaint, examination, diagnosis] — fictional */
    private const NOTES = [
        ['Pain in lower left tooth', 'Deep caries, tender on percussion', 'Irreversible pulpitis'],
        ['Bleeding gums while brushing', 'Plaque and calculus, gums inflamed', 'Chronic gingivitis'],
        ['Broken filling', 'Old filling fractured, no pain', 'Failed restoration'],
        ['Routine check-up', 'No caries, mild calculus', 'Healthy, needs scaling'],
        ['Sensitivity to cold', 'Cervical abrasion', 'Dentine hypersensitivity'],
        ['Wisdom tooth pain', 'Partially erupted, gum swollen', 'Pericoronitis'],
    ];

    public function run(): void
    {
        $this->refuseInProduction();

        $procedures = Procedure::active()->get();
        if ($procedures->isEmpty()) {
            return;
        }
        $teeth = Tooth::permanent();

        Appointment::query()
            ->whereIn('status', [AppointmentStatus::Completed->value, AppointmentStatus::InTreatment->value])
            ->whereNotNull('patient_id')
            ->whereDoesntHave('visit')
            ->orderBy('starts_at')
            ->each(function (Appointment $a) use ($procedures, $teeth) {
                [$complaint, $exam, $diagnosis] = self::NOTES[array_rand(self::NOTES)];
                $visit = Visit::create([
                    'appointment_id' => $a->id, 'patient_id' => $a->patient_id, 'doctor_id' => $a->doctor_id,
                    'visit_date' => $a->starts_at->toDateString(),
                    'chief_complaint' => $complaint, 'examination' => $exam, 'diagnosis' => $diagnosis,
                ]);

                foreach ($procedures->random(fake()->numberBetween(1, 2)) as $p) {
                    Treatment::create([
                        'visit_id' => $visit->id, 'patient_id' => $a->patient_id, 'doctor_id' => $a->doctor_id,
                        'procedure_id' => $p->id,
                        'tooth_number' => $p->is_tooth_specific ? $teeth[array_rand($teeth)] : null,
                        'catalog_price' => $p->default_price, 'price' => $p->default_price,
                    ]);
                }

                if ($a->status === AppointmentStatus::Completed) {
                    // Today's visits wait for reception's bill; older demo visits predate billing (M07).
                    $visit->forceFill([
                        'status' => VisitStatus::Closed,
                        'closed_at' => $a->completed_at ?? $a->ends_at,
                        'billing_status' => $a->starts_at->isToday() ? BillingStatus::Ready : null,
                    ])->save();
                }
            });
    }
}
