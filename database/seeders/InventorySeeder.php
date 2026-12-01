<?php

namespace Database\Seeders;

use App\Models\InventoryItem;
use Illuminate\Database\Seeder;

/**
 * M12 demo stock items: common dental supplies, generic names only, no stock yet (stock
 * comes in through receiving). Demo data — the clinic enters its own list. Safe to run again.
 */
class InventorySeeder extends Seeder
{
    use GuardsAgainstProduction;

    /** [name, sku, category, unit, reorder level, track expiry] */
    public const ITEMS = [
        ['Nitrile gloves (M)', 'GLV-M', 'ppe', 'box', 5, false],
        ['Nitrile gloves (L)', 'GLV-L', 'ppe', 'box', 3, false],
        ['Face masks (3-ply)', 'MSK-3', 'ppe', 'box', 4, false],
        ['Cotton rolls', 'CTN-RL', 'consumable', 'pack', 5, false],
        ['Saliva ejectors', 'SAL-EJ', 'consumable', 'pack', 3, false],
        ['Patient bibs', 'BIB', 'consumable', 'pack', 3, false],
        ['Composite resin (A2)', 'CMP-A2', 'material', 'tube', 2, true],
        ['Glass ionomer cement', 'GIC', 'material', 'pack', 2, true],
        ['Alginate impression material', 'ALG', 'material', 'pack', 2, true],
        ['Lidocaine 2% with adrenaline', 'LID-2', 'anaesthetic', 'cartridge', 50, true],
        ['Sterilization pouches', 'STR-PCH', 'sterilization', 'box', 2, false],
        ['Surface disinfectant', 'DIS-SRF', 'sterilization', 'bottle', 2, true],
    ];

    public function run(): void
    {
        $this->refuseInProduction();

        foreach (self::ITEMS as [$name, $sku, $category, $unit, $reorder, $expiry]) {
            InventoryItem::query()->firstOrCreate(['name' => $name], [
                'sku' => $sku, 'category' => $category, 'unit' => $unit, 'reorder_level' => (string) $reorder, 'track_expiry' => $expiry,
            ]);
        }
    }
}
