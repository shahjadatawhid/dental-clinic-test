<?php

namespace Database\Seeders;

use App\Models\Medicine;
use Illuminate\Database\Seeder;

/**
 * M06 demo catalog: medicines commonly used in dental practice, by generic name only
 * (no brands or manufacturers). Demo data — the clinic imports its own list with
 * "Import CSV". Safe to run again.
 */
class MedicineSeeder extends Seeder
{
    use GuardsAgainstProduction;

    /** [generic, strength, form, route] */
    public const CATALOG = [
        ['Amoxicillin', '250 mg', 'capsule', 'oral'],
        ['Amoxicillin', '500 mg', 'capsule', 'oral'],
        ['Amoxicillin', '125 mg/5 ml', 'suspension', 'oral'],
        ['Amoxicillin + Clavulanic acid', '625 mg', 'tablet', 'oral'],
        ['Metronidazole', '400 mg', 'tablet', 'oral'],
        ['Metronidazole', '200 mg/5 ml', 'suspension', 'oral'],
        ['Azithromycin', '500 mg', 'tablet', 'oral'],
        ['Clindamycin', '300 mg', 'capsule', 'oral'],
        ['Cefuroxime', '500 mg', 'tablet', 'oral'],
        ['Paracetamol', '500 mg', 'tablet', 'oral'],
        ['Paracetamol', '120 mg/5 ml', 'suspension', 'oral'],
        ['Ibuprofen', '400 mg', 'tablet', 'oral'],
        ['Ibuprofen', '100 mg/5 ml', 'suspension', 'oral'],
        ['Naproxen', '500 mg', 'tablet', 'oral'],
        ['Ketorolac', '10 mg', 'tablet', 'oral'],
        ['Aceclofenac', '100 mg', 'tablet', 'oral'],
        ['Omeprazole', '20 mg', 'capsule', 'oral'],
        ['Esomeprazole', '20 mg', 'tablet', 'oral'],
        ['Chlorhexidine gluconate', '0.2%', 'mouthwash', 'rinse'],
        ['Povidone-iodine', '1%', 'mouthwash', 'rinse'],
        ['Benzydamine', '0.15%', 'mouthwash', 'rinse'],
        ['Lidocaine', '2%', 'gel', 'topical'],
        ['Benzocaine', '20%', 'gel', 'topical'],
        ['Triamcinolone acetonide (oral paste)', '0.1%', 'paste', 'topical'],
        ['Choline salicylate', '8.7%', 'gel', 'topical'],
        ['Clotrimazole', '1%', 'ointment', 'topical'],
        ['Nystatin', '100000 IU/ml', 'suspension', 'oral'],
        ['Fluconazole', '150 mg', 'capsule', 'oral'],
        ['Acyclovir', '400 mg', 'tablet', 'oral'],
        ['Sodium fluoride', '0.05%', 'mouthwash', 'rinse'],
        ['Potassium nitrate', '5%', 'paste', 'topical'],
        ['Vitamin B complex', null, 'tablet', 'oral'],
        ['Tranexamic acid', '500 mg', 'tablet', 'oral'],
        ['Lidocaine + Adrenaline', '2% + 1:80000', 'injection', 'local'],
        ['Articaine + Adrenaline', '4% + 1:100000', 'injection', 'local'],
    ];

    public function run(): void
    {
        $this->refuseInProduction();

        foreach (self::CATALOG as [$generic, $strength, $form, $route]) {
            $key = Medicine::keyFor($generic, null, $strength, $form);
            if (! Medicine::query()->where('dedupe_key', $key)->exists()) {
                Medicine::create(['generic_name' => $generic, 'strength' => $strength, 'form' => $form, 'route' => $route]);
            }
        }
    }
}
