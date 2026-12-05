<?php

namespace App\Imports\Importers;

use App\Actions\Inventory\SaveItem;
use App\Actions\Inventory\StockMovements;
use App\Enums\InventoryCategory;
use App\Enums\StockMovementType;
use App\Imports\FieldType;
use App\Imports\Importer;
use App\Imports\ImportField;
use App\Models\InventoryItem;
use Illuminate\Database\Eloquent\Model;

/**
 * Stock items (M14-05), saved through SaveItem; an opening quantity on the row is received
 * as stock through StockMovements (so it needs inventory.adjust too), with its cost and
 * expiry. Recognised by code, else by name. An item already in the app is skipped,
 * opening quantity included — stock is never added twice by importing again.
 */
class StockItemImporter extends Importer
{
    public function __construct(private SaveItem $save, private StockMovements $stock) {}

    public function key(): string
    {
        return 'stock-items';
    }

    public function label(): string
    {
        return __('Stock items');
    }

    public function description(): string
    {
        return __('Items the clinic keeps in stock, with the quantity on hand now. Items already listed are skipped, so stock is never added twice.');
    }

    public function permission(): string
    {
        return 'inventory.manage';
    }

    public function fields(): array
    {
        return [
            ImportField::text('name', __('Item'), required: true, aliases: ['item name', 'product', 'material', 'description', 'name'], maxLength: 150),
            ImportField::choice('category', __('Category'), CommonFields::options(InventoryCategory::class), aliases: ['type', 'group'], help: __('Blank means "Other".')),
            ImportField::text('unit', __('Unit'), aliases: ['uom', 'unit of measure', 'pack'], maxLength: 20, help: __('Blank means "piece".')),
            ImportField::text('sku', __('Code'), aliases: ['item code', 'sku', 'product code'], maxLength: 30),
            ImportField::of(FieldType::Decimal, 'reorder_level', __('Reorder level'), aliases: ['minimum', 'min qty', 'reorder', 'alert level']),
            ImportField::of(FieldType::Boolean, 'track_expiry', __('Tracks expiry'), aliases: ['expiry tracked', 'has expiry']),
            ImportField::of(FieldType::Decimal, 'opening_qty', __('Quantity on hand'), aliases: ['qty', 'quantity', 'stock', 'balance', 'in stock', 'opening stock', 'closing stock']),
            ImportField::of(FieldType::Money, 'unit_cost', __('Unit cost'), aliases: ['cost', 'rate', 'price', 'unit price', 'purchase price']),
            ImportField::of(FieldType::Date, 'expiry_on', __('Expiry date'), aliases: ['expiry', 'exp date', 'expires']),
            ImportField::text('batch_no', __('Batch no'), aliases: ['batch', 'lot', 'lot no'], maxLength: 50),
        ];
    }

    public function check(array $values): array
    {
        $errors = [];
        $qty = (float) ($values['opening_qty'] ?? 0);
        if ($qty < 0) {
            $errors[] = __('The quantity on hand can\'t be below zero.');
        }
        if ($qty > 0 && ! (auth()->user()?->can('inventory.adjust') ?? false)) {
            $errors[] = __('Adding stock needs the right to record stock movements.');
        }
        if ($qty > 0 && ($values['track_expiry'] ?? false) && $values['expiry_on'] === null) {
            $errors[] = __('This item tracks expiry — the row needs an expiry date.');
        }

        return $errors;
    }

    public function identity(array $values): ?string
    {
        return $values['sku'] !== null ? 'sku:'.strtoupper(trim((string) $values['sku'])) : 'name:'.CommonFields::nameKey($values['name']);
    }

    public function existing(array $values): ?Model
    {
        if ($values['sku'] !== null) {
            $bySku = InventoryItem::query()->where('sku', strtoupper(trim((string) $values['sku'])))->first();
            if ($bySku !== null) {
                return $bySku;
            }
        }
        $key = CommonFields::nameKey($values['name']);

        return InventoryItem::query()->get(['id', 'name'])->first(fn (InventoryItem $i) => CommonFields::nameKey($i->name) === $key);
    }

    public function create(array $values): Model
    {
        $item = $this->save->handle(null, [
            'name' => $values['name'],
            'category' => $values['category'] ?? InventoryCategory::Other->value,
            'unit' => $values['unit'] ?? 'piece',
            'sku' => $values['sku'],
            'reorder_level' => (string) ($values['reorder_level'] ?? 0),
            'track_expiry' => (bool) ($values['track_expiry'] ?? false),
            'is_active' => true,
        ]);

        if ((float) ($values['opening_qty'] ?? 0) > 0) {
            $this->stock->receive($item, [
                'qty' => (string) $values['opening_qty'],
                'unit_cost' => $values['unit_cost'],
                'expiry_on' => $values['expiry_on'],
                'batch_no' => $values['batch_no'],
                'reason' => __('Opening stock (imported)'),
            ]);
        }

        return $item;
    }

    public function revert(Model $record, string $reason): ?string
    {
        assert($record instanceof InventoryItem);
        $moves = $record->movements()->get(['id', 'type']);
        if ($moves->count() > 1 || $moves->contains(fn ($m) => $m->type !== StockMovementType::Receive)) {
            return __(':name has been used, counted or bought since the import.', ['name' => $record->name]);
        }
        if ((float) $record->qty_on_hand > 0) {
            $this->stock->adjust($record, '-'.$record->qty_on_hand, __('Import undone: :reason', ['reason' => $reason]));
        }
        $record->refresh();
        $record->is_active = false;
        $record->save();

        return null;
    }

    public function examples(): array
    {
        return [
            ['name' => 'Nitrile gloves (M)', 'category' => 'ppe', 'unit' => 'box', 'opening_qty' => '20', 'unit_cost' => '450', 'reorder_level' => '10'],
            ['name' => 'Lidocaine 2% cartridge', 'category' => 'anaesthetic', 'unit' => 'cartridge', 'track_expiry' => 'yes', 'opening_qty' => '50', 'unit_cost' => '35', 'expiry_on' => '30/06/2027'],
        ];
    }
}
