<?php

use App\Actions\Inventory\SaveItem;
use App\Actions\Inventory\StockMovements;
use App\Enums\RoleName;
use App\Enums\VisitStatus;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Volt;

beforeEach(function () {
    $this->artisan('app:sync-permissions');
    $this->actingAs(User::factory()->withRole(RoleName::InventoryStaff)->create());
    $this->gloves = app(SaveItem::class)->handle(null, ['name' => 'Nitrile gloves (M)', 'category' => 'ppe', 'unit' => 'pair']);
    app(StockMovements::class)->receive($this->gloves, ['qty' => '50']);
    $this->visit = Visit::factory()->create();
    $this->actingAs(User::factory()->withRole(RoleName::Doctor)->create());
});

function suppliesUsed(Visit $visit): float
{
    return -(float) StockMovement::where('visit_id', $visit->id)->sum('qty');
}

it('lets the doctor take supplies on an open visit', function () {
    $moves = app(StockMovements::class)->useOnVisit($this->visit, $this->gloves, '2');

    expect($moves[0]->visit_id)->toBe($this->visit->id)
        ->and($moves[0]->reason)->toStartWith('Visit ')
        ->and($this->gloves->fresh()->qty_on_hand)->toBe('48.00')
        ->and(suppliesUsed($this->visit))->toEqual(2.0)
        ->and(fn () => app(StockMovements::class)->useOnVisit($this->visit, $this->gloves, '49'))->toThrow(ValidationException::class, 'Only 48 pair left');
});

it('refuses closed visits and people who do not treat', function () {
    $this->visit->forceFill(['status' => VisitStatus::Closed])->save();
    expect(fn () => app(StockMovements::class)->useOnVisit($this->visit->fresh(), $this->gloves, '1'))->toThrow(ValidationException::class, 'closed');

    $this->actingAs(User::factory()->withRole(RoleName::Receptionist)->create());
    expect(fn () => app(StockMovements::class)->useOnVisit($this->visit, $this->gloves, '1'))->toThrow(AuthorizationException::class);
});

it('adds supplies from the visit panel and lists them', function () {
    Volt::test('inventory.visit-supplies', ['visit' => $this->visit])
        ->assertSee('None recorded.')
        ->set('itemId', (string) $this->gloves->id)
        ->set('qty', '2')
        ->call('add')
        ->assertHasNoErrors()
        ->set('itemId', (string) $this->gloves->id)
        ->set('qty', '1')
        ->call('add')
        ->assertSee('3 pair')
        ->call('add')
        ->assertHasErrors('itemId');

    expect(InventoryItem::find($this->gloves->id)->qty_on_hand)->toBe('47.00');
});

it('shows the panel on the visit page', function () {
    $this->get(route('visits.show', $this->visit))->assertOk()->assertSee('Supplies used');
});
