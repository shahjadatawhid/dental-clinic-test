<?php

use App\Actions\Inventory\SaveItem;
use App\Enums\InventoryCategory;
use App\Enums\RoleName;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $this->save = app(SaveItem::class);
});

function gloves(array $extra = []): InventoryItem
{
    return test()->save->handle(null, ['name' => 'Nitrile gloves (M)', 'sku' => 'glv-m', 'category' => 'ppe', 'unit' => 'box', 'reorder_level' => '5', ...$extra]);
}

describe('items', function () {
    it('adds an item with no stock yet', function () {
        $g = gloves();

        expect($g->sku)->toBe('GLV-M')
            ->and($g->category)->toBe(InventoryCategory::Ppe)
            ->and($g->qty_on_hand)->toBe('0.00')
            ->and($g->reorder_level)->toBe('5.00')
            ->and($g->qty())->toBe('0 box')
            ->and($g->isLow())->toBeTrue();
    });

    it('keeps names and codes unique', function () {
        gloves();

        expect(fn () => gloves(['sku' => 'X']))->toThrow(ValidationException::class, 'already in the list')
            ->and(fn () => gloves(['name' => 'Other', 'sku' => 'GLV-M']))->toThrow(ValidationException::class, 'Another item has this code')
            ->and(fn () => gloves(['name' => 'Bad code', 'sku' => 'G L V']))->toThrow(ValidationException::class, 'letters, numbers and dashes');
    });

    it('needs a name, a category and a unit', function () {
        expect(fn () => $this->save->handle(null, ['name' => '', 'category' => 'ppe', 'unit' => 'box']))->toThrow(ValidationException::class)
            ->and(fn () => $this->save->handle(null, ['name' => 'X', 'category' => 'snacks', 'unit' => 'box']))->toThrow(ValidationException::class)
            ->and(fn () => $this->save->handle(null, ['name' => 'X', 'category' => 'ppe', 'unit' => '']))->toThrow(ValidationException::class, 'how it is counted');
    });

    it('does not stop tracking expiry while dated batches are in stock', function () {
        $item = $this->save->handle(null, ['name' => 'Lidocaine 2% cartridge', 'category' => 'anaesthetic', 'unit' => 'cartridge', 'track_expiry' => true]);
        $batch = StockBatch::create(['inventory_item_id' => $item->id, 'expiry_on' => '2027-03-01', 'received_on' => '2026-12-01']);
        $batch->forceFill(['qty_on_hand' => '50'])->save();

        expect(fn () => $this->save->handle($item, ['name' => $item->name, 'category' => 'anaesthetic', 'unit' => 'cartridge', 'track_expiry' => false]))
            ->toThrow(ValidationException::class, 'use them up first');
    });

    it('finds items running low', function () {
        $g = gloves();
        $g->forceFill(['qty_on_hand' => '12'])->save();
        $masks = gloves(['name' => 'Face masks', 'sku' => 'MSK']);

        expect(InventoryItem::low()->pluck('name')->all())->toBe(['Face masks']);
    });

    it('is managed by inventory staff only', function () {
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        expect(fn () => gloves())->toThrow(AuthorizationException::class);
    });
});

describe('the stock page', function () {
    it('adds, lists and filters items', function () {
        Volt::test('inventory.items')
            ->assertSee('No items.')
            ->call('create')
            ->set('form.name', 'Nitrile gloves (M)')
            ->set('form.category', 'ppe')
            ->set('form.unit', 'box')
            ->set('form.reorder_level', '5')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Nitrile gloves (M) saved.')
            ->assertSee('0 box')
            ->assertSee('Running low (1)')
            ->set('category', 'material')->assertViewHas('items', fn ($p) => $p->total() === 0);
    });

    it('receives, uses and adjusts stock from the stock modal', function () {
        $g = gloves();

        Volt::test('inventory.items')
            ->call('openStock', $g->id)
            ->set('move.qty', '10')
            ->set('move.batch_no', 'B-7')
            ->call('record')
            ->assertHasNoErrors()
            ->assertSee('10 box on hand.')
            ->assertSee('B-7')
            ->call('setMode', 'use')
            ->set('move.qty', '12')
            ->call('record')
            ->assertHasErrors('move.qty')
            ->assertSee('Only 10 box left')
            ->set('move.qty', '3')
            ->set('move.reason', 'Room 2')
            ->call('record')
            ->assertHasNoErrors()
            ->assertSee('7 box on hand.')
            ->call('setMode', 'adjust')
            ->set('move.qty', '-1')
            ->call('record')
            ->assertHasErrors('move.reason')
            ->set('move.reason', 'Counted 6')
            ->call('record')
            ->assertHasNoErrors()
            ->assertSee('6 box on hand.')
            ->assertSee('Counted 6');

        expect($g->fresh()->qty_on_hand)->toBe('6.00');
    });

    it('writes off an expired batch from the modal', function () {
        $g = gloves(['name' => 'Etchant gel', 'sku' => 'ETC', 'track_expiry' => true]);
        $b = StockBatch::create(['inventory_item_id' => $g->id, 'expiry_on' => today()->subDays(2)->toDateString(), 'received_on' => today()->subYear()->toDateString()]);
        $b->forceFill(['qty_on_hand' => '2'])->save();
        $g->forceFill(['qty_on_hand' => '2'])->save();

        Volt::test('inventory.items')
            ->call('openStock', $g->id)
            ->assertSee('expired')
            ->call('writeOff', $b->id)
            ->assertSee('Batch written off.');

        expect($g->fresh()->qty_on_hand)->toBe('0.00');
    });

    it('lets the manager look but not change', function () {
        gloves();
        $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

        $this->get(route('inventory.items'))->assertOk()->assertSee('Nitrile gloves (M)')->assertDontSee('Add item');

        $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
        $this->get(route('inventory.items'))->assertForbidden();
    });
});
