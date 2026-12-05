<?php

namespace Database\Seeders;

use App\Actions\Procedures\SaveProcedure;
use App\Models\Procedure;
use Illuminate\Database\Seeder;

/**
 * M05 demo catalog: common dental procedures with MADE-UP prices, so screens can be
 * tried before the clinic's approved list arrives (P0-04 / Q13). Demo data only — the
 * real catalog is entered on the Procedures screen. Safe to run again.
 */
class ProcedureSeeder extends Seeder
{
    use GuardsAgainstProduction;

    /** code => [name, category, price, tooth-specific] — prices are fictional */
    public const CATALOG = [
        'CONS' => ['Consultation', 'consultation', 500, false],
        'FOLLOW' => ['Follow-up visit', 'consultation', 300, false],
        'XRAY-IOPA' => ['X-ray (IOPA)', 'diagnostic', 300, true],
        'XRAY-OPG' => ['X-ray (OPG)', 'diagnostic', 1000, false],
        'SCALE' => ['Scaling & polishing', 'preventive', 2000, false],
        'FLUOR' => ['Fluoride application', 'preventive', 800, false],
        'SEAL' => ['Pit & fissure sealant', 'preventive', 1000, true],
        'FILL-GIC' => ['Filling (GIC)', 'restorative', 1500, true],
        'FILL-COMP' => ['Filling (composite)', 'restorative', 2500, true],
        'RCT-ANT' => ['Root canal (front tooth)', 'endodontic', 6000, true],
        'RCT-POST' => ['Root canal (back tooth)', 'endodontic', 9000, true],
        'PULP' => ['Pulpotomy (child)', 'pediatric', 2500, true],
        'EXT-SIMPLE' => ['Extraction (simple)', 'surgery', 1000, true],
        'EXT-SURG' => ['Extraction (surgical / wisdom tooth)', 'surgery', 5000, true],
        'EXT-MILK' => ['Extraction (milk tooth)', 'pediatric', 600, true],
        'CROWN-PFM' => ['Crown (metal-ceramic)', 'prosthodontic', 7000, true],
        'CROWN-ZIR' => ['Crown (zirconia)', 'prosthodontic', 15000, true],
        'DENT-PART' => ['Partial denture', 'prosthodontic', 8000, false],
        'DENT-FULL' => ['Complete denture (one jaw)', 'prosthodontic', 15000, false],
        'PERIO-CUR' => ['Deep cleaning (per quadrant)', 'periodontic', 2500, false],
        'ORTHO-CONS' => ['Orthodontic consultation', 'orthodontic', 1000, false],
        'ORTHO-ADJ' => ['Braces adjustment', 'orthodontic', 1500, false],
        'WHITEN' => ['Teeth whitening', 'cosmetic', 12000, false],
        'MINOR-SURG' => ['Minor oral surgery', 'surgery', 6000, false],
    ];

    public function __construct(private SaveProcedure $save) {}

    public function run(): void
    {
        $this->refuseInProduction();

        foreach (self::CATALOG as $code => [$name, $category, $price, $tooth]) {
            if (Procedure::where('code', $code)->exists()) {
                continue;
            }
            $this->save->handle(null, [
                'code' => $code, 'name' => $name, 'category' => $category, 'default_price' => (string) $price,
                'is_tooth_specific' => $tooth, 'is_settlement_eligible' => true, 'is_active' => true,
            ]);
        }
    }
}
