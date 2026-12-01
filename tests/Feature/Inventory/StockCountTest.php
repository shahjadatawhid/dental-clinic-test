<?php

use App\Actions\Inventory\SaveItem;
use App\Actions\Inventory\StockCount;
use App\Actions\Inventory\StockMovements;
use App\Enums\RoleName;
use App\Enums\StockMovementType;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $save = app(SaveItem::class);
    $stock = app(StockMovements::class);
    $this->gloves = $save->handle(null, ['name' => 'Nitrile gloves (M)', 'category' => 'ppe', 'unit' => 'box']);
    $this->rolls = $save->handle(null, ['name' => 'Cotton rolls', 'category' => 'consumable', 'unit' => 'pack']);
    $this->masks = $save->handle(null, ['name' => 'Face masks', 'category' => 'ppe', 'unit' => 'box']);
    $stock->receive($this->gloves, ['qty' => '10']);
    $stock->receive($this->rolls, ['qty' => '20']);
    $stock->receive($this->masks, ['qty' => '5']);
    $this->count = app(StockCount::class);
});

it('adjusts only the differences, with one reason', function () {
    $changed = $this->count->apply([
        $this->gloves->id => '7',   // 3 missing
        $this->rolls->id => '20',   // matches
        $this->masks->id => '',     // not counted
    ], 'Monthly count, store room');

    expect($changed)->toHaveCount(1)
        ->and($changed[0]['item']->id)->toBe($this->gloves->id)
        ->and($changed[0]['from'])->toBe('10.00')
        ->and($changed[0]['to'])->toBe('7.00')
        ->and($this->gloves->fresh()->qty_on_hand)->toBe('7.00')
        ->and($this->rolls->fresh()->qty_on_hand)->toBe('20.00')
        ->and($this->masks->fresh()->qty_on_hand)->toBe('5.00');

    $m = StockMovement::where('type', StockMovementType::Adjust->value)->sole();
    expect($m->qty)->toBe('-3.00')->and($m->reason)->toBe('Monthly count, store room');
});

it('counts up, and counts expired stock too', function () {
    $old = StockBatch::create(['inventory_item_id' => $this->masks->id, 'expiry_on' => today()->subDay()->toDateString(), 'received_on' => today()->subYear()->toDateString()]);
    $old->forceFill(['qty_on_hand' => '2'])->save();
    $this->masks->forceFill(['qty_on_hand' => '7'])->save();

    $this->count->apply([$this->masks->id => '0', $this->rolls->id => '22'], 'Count');

    expect($this->masks->fresh()->qty_on_hand)->toBe('0.00')
        ->and($old->fresh()->qty_on_hand)->toBe('0.00')
        ->and($this->rolls->fresh()->qty_on_hand)->toBe('22.00');
});

it('saves nothing when one count is wrong', function () {
    expect(fn () => $this->count->apply([$this->gloves->id => '7', $this->rolls->id => '-1'], 'Count'))->toThrow(ValidationException::class, 'what is on the shelf')
        ->and(fn () => $this->count->apply([$this->gloves->id => '7'], ''))->toThrow(ValidationException::class, 'Say what this count was')
        ->and(fn () => $this->count->apply([$this->gloves->id => ''], 'Count'))->toThrow(ValidationException::class, 'at least one count')
        ->and($this->gloves->fresh()->qty_on_hand)->toBe('10.00');
});

it('is done by inventory staff only', function () {
    $this->actingAs(User::factory()->withRole(RoleName::Manager)->create());

    expect(fn () => $this->count->apply([$this->gloves->id => '1'], 'Count'))->toThrow(AuthorizationException::class);
    $this->get(route('inventory.count'))->assertForbidden();
});

it('shows differences as you type and saves them', function () {
    Volt::test('inventory.count')
        ->set('counted.'.$this->gloves->id, '8')
        ->assertSee('-2')
        ->set('counted.'.$this->rolls->id, '20')
        ->assertSee('matches')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('1 item(s) adjusted.')
        ->assertSee('Nitrile gloves (M): 10 box → 8 box');

    expect($this->gloves->fresh()->qty_on_hand)->toBe('8.00');
});
