<?php

use App\Actions\Inventory\SaveItem;
use App\Actions\Inventory\StockMovements;
use App\Enums\RoleName;
use App\Enums\StockMovementType;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $this->stock = app(StockMovements::class);
});

function stockItem(array $extra = []): InventoryItem
{
    return app(SaveItem::class)->handle(null, ['name' => 'Lidocaine 2% cartridge', 'category' => 'anaesthetic', 'unit' => 'cartridge', 'track_expiry' => true, ...$extra]);
}

function expiredBatch(InventoryItem $item, string $qty): StockBatch
{
    $batch = StockBatch::create(['inventory_item_id' => $item->id, 'expiry_on' => today()->subDay()->toDateString(), 'received_on' => today()->subYear()->toDateString()]);
    $batch->forceFill(['qty_on_hand' => $qty])->save();
    $item->forceFill(['qty_on_hand' => number_format((float) $item->fresh()->qty_on_hand + (float) $qty, 2, '.', '')])->save();

    return $batch;
}

describe('receiving', function () {
    it('adds a batch and the stock', function () {
        $item = stockItem();
        $m = $this->stock->receive($item, ['qty' => '50', 'batch_no' => 'L-221', 'expiry_on' => today()->addMonths(6)->toDateString(), 'unit_cost' => '35']);

        expect($m->type)->toBe(StockMovementType::Receive)
            ->and($m->qty)->toBe('50.00')
            ->and($m->balance_after)->toBe('50.00')
            ->and($m->batch->batch_no)->toBe('L-221')
            ->and($m->batch->qty_on_hand)->toBe('50.00')
            ->and($m->batch->unit_cost)->toBe('35.00')
            ->and($item->fresh()->qty_on_hand)->toBe('50.00');
    });

    it('needs an expiry date when the item tracks expiry, and a sensible quantity', function () {
        $item = stockItem();

        expect(fn () => $this->stock->receive($item, ['qty' => '10']))->toThrow(ValidationException::class, 'enter the expiry date')
            ->and(fn () => $this->stock->receive($item, ['qty' => '0', 'expiry_on' => '2030-01-01']))->toThrow(ValidationException::class, 'above zero')
            ->and(fn () => $this->stock->receive($item, ['qty' => 'ten', 'expiry_on' => '2030-01-01']))->toThrow(ValidationException::class, 'Enter a number')
            ->and(fn () => $this->stock->receive($item, ['qty' => '5', 'expiry_on' => '2030-01-01', 'received_on' => today()->addDay()->toDateString()]))->toThrow(ValidationException::class, 'future');

        $plain = stockItem(['name' => 'Cotton rolls', 'category' => 'consumable', 'unit' => 'pack', 'track_expiry' => false]);
        expect($this->stock->receive($plain, ['qty' => '20'])->balance_after)->toBe('20.00');
    });
});

describe('using', function () {
    it('takes from the batch that expires first, then the next', function () {
        $item = stockItem();
        $late = $this->stock->receive($item, ['qty' => '10', 'expiry_on' => today()->addMonths(8)->toDateString()])->batch;
        $soon = $this->stock->receive($item, ['qty' => '4', 'expiry_on' => today()->addMonth()->toDateString()])->batch;

        $moves = $this->stock->use($item, '6', 'Extraction, Room 2');

        expect($moves)->toHaveCount(2)
            ->and($moves[0]->stock_batch_id)->toBe($soon->id)
            ->and($moves[0]->qty)->toBe('-4.00')
            ->and($moves[1]->stock_batch_id)->toBe($late->id)
            ->and($moves[1]->qty)->toBe('-2.00')
            ->and($moves[1]->balance_after)->toBe('8.00')
            ->and($soon->fresh()->qty_on_hand)->toBe('0.00')
            ->and($late->fresh()->qty_on_hand)->toBe('8.00')
            ->and($item->fresh()->qty_on_hand)->toBe('8.00');
    });

    it('never goes below zero', function () {
        $item = stockItem();
        $this->stock->receive($item, ['qty' => '4', 'expiry_on' => today()->addYear()->toDateString()]);

        expect(fn () => $this->stock->use($item, '5'))->toThrow(ValidationException::class, 'Only 4 cartridge left')
            ->and($item->fresh()->qty_on_hand)->toBe('4.00')
            ->and(StockMovement::count())->toBe(1);

        $this->stock->use($item, '4');
        expect($item->fresh()->qty_on_hand)->toBe('0.00')
            ->and(fn () => $this->stock->use($item, '1'))->toThrow(ValidationException::class, 'Only 0 cartridge left');
    });

    it('does not hand out expired stock', function () {
        $item = stockItem();
        $old = expiredBatch($item, '5');
        $this->stock->receive($item, ['qty' => '2', 'expiry_on' => today()->addYear()->toDateString()]);

        expect(fn () => $this->stock->use($item, '3'))->toThrow(ValidationException::class, 'Only 2 cartridge left (the rest has expired)');
        $this->stock->use($item, '2');
        expect($old->fresh()->qty_on_hand)->toBe('5.00');
    });

    it('can say which visit it was used on', function () {
        $item = stockItem(['track_expiry' => false]);
        $this->stock->receive($item, ['qty' => '3']);
        $visit = Visit::factory()->create();

        expect($this->stock->use($item, '1', null, $visit->id)[0]->visit_id)->toBe($visit->id);
    });
});

describe('adjusting and expiring', function () {
    it('corrects the count with a reason, up or down', function () {
        $item = stockItem(['track_expiry' => false]);
        $this->stock->receive($item, ['qty' => '10']);

        expect(fn () => $this->stock->adjust($item, '-2', ''))->toThrow(ValidationException::class, 'Say why')
            ->and(fn () => $this->stock->adjust($item, '0', 'counted'))->toThrow(ValidationException::class, 'more or less')
            ->and(fn () => $this->stock->adjust($item, '-11', 'counted'))->toThrow(ValidationException::class, 'Only 10 cartridge left');

        $down = $this->stock->adjust($item, '-3', 'Counted 7 on the shelf');
        $up = $this->stock->adjust($item, '1', 'Found a box in Room 1');

        expect($down[0]->type)->toBe(StockMovementType::Adjust)
            ->and($down[0]->qty)->toBe('-3.00')
            ->and($up[0]->balance_after)->toBe('8.00')
            ->and($item->fresh()->qty_on_hand)->toBe('8.00')
            ->and((float) StockBatch::where('inventory_item_id', $item->id)->sum('qty_on_hand'))->toEqual(8.0);
    });

    it('adds to a new batch when there is none', function () {
        $item = stockItem(['track_expiry' => false]);

        expect($this->stock->adjust($item, '2', 'Opening count')[0]->balance_after)->toBe('2.00')
            ->and(StockBatch::where('inventory_item_id', $item->id)->count())->toBe(1);
    });

    it('writes off what is left of an expired batch', function () {
        $item = stockItem();
        $batch = expiredBatch($item, '5');

        $m = $this->stock->expire($batch);

        expect($m->type)->toBe(StockMovementType::Expire)
            ->and($m->qty)->toBe('-5.00')
            ->and($m->reason)->toStartWith('Expired')
            ->and($item->fresh()->qty_on_hand)->toBe('0.00')
            ->and(fn () => $this->stock->expire($batch))->toThrow(ValidationException::class, 'Nothing is left');
    });

    it('needs a reason to throw away a batch that has not expired', function () {
        $item = stockItem();
        $batch = $this->stock->receive($item, ['qty' => '3', 'expiry_on' => today()->addYear()->toDateString()])->batch;

        expect(fn () => $this->stock->expire($batch))->toThrow(ValidationException::class, 'not expired yet')
            ->and($this->stock->expire($batch, 'Dropped and broken')->reason)->toBe('Dropped and broken');
    });
});

it('is done by inventory staff only, on items in use', function () {
    $item = stockItem(['track_expiry' => false]);
    $item->forceFill(['is_active' => false])->save();

    expect(fn () => $this->stock->receive($item, ['qty' => '1']))->toThrow(ValidationException::class, 'not in use');

    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());
    expect(fn () => $this->stock->use($item, '1'))->toThrow(AuthorizationException::class);
});
