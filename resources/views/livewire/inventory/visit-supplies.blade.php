<?php

use App\Actions\Inventory\StockMovements;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\Visit;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/* Supplies used on a visit (M12-06, optional): pick an item and a quantity; it comes out
   of stock (oldest expiry first) and is listed against the visit. */
new class extends Component {
    public Visit $visit;

    public string $itemId = '';

    public string $qty = '1';

    public function add(StockMovements $stock): void
    {
        $this->resetErrorBag();
        $item = InventoryItem::query()->active()->find((int) $this->itemId);
        if ($item === null) {
            $this->addError('itemId', __('Choose the item.'));

            return;
        }
        try {
            $stock->useOnVisit($this->visit, $item, $this->qty);
        } catch (ValidationException $e) {
            $this->addError('qty', collect($e->errors())->flatten()->first());

            return;
        }
        $this->itemId = '';
        $this->qty = '1';
    }

    public function with(): array
    {
        return [
            'used' => StockMovement::with('item')->where('visit_id', $this->visit->id)->orderBy('id')->get()
                ->groupBy('inventory_item_id')->map(fn ($moves) => ['item' => $moves->first()->item, 'qty' => -$moves->sum(fn ($m) => (float) $m->qty)]),
            'items' => $this->visit->isOpen() ? InventoryItem::query()->active()->where('qty_on_hand', '>', 0)->orderBy('name')->get(['id', 'name', 'unit', 'qty_on_hand']) : collect(),
        ];
    }
}; ?>

<div class="flex flex-col gap-3">
    <flux:heading size="lg">{{ __('Supplies used') }}</flux:heading>

    @forelse ($used as $u)
        <div class="flex justify-between text-sm">
            <span>{{ $u['item']->name }}</span>
            <span class="font-medium">{{ $u['item']->qty($u['qty']) }}</span>
        </div>
    @empty
        <flux:text>{{ __('None recorded.') }}</flux:text>
    @endforelse

    @if ($visit->isOpen())
        <form wire:submit="add" class="flex flex-wrap items-start gap-2">
            <flux:select wire:model="itemId" size="sm" class="min-w-48 flex-1">
                <flux:select.option value="">{{ __('Choose item…') }}</flux:select.option>
                @foreach ($items as $it)
                    <flux:select.option :value="$it->id">{{ $it->name }} ({{ $it->qty() }})</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="qty" size="sm" inputmode="decimal" class="max-w-20" />
            <flux:button type="submit" size="sm">{{ __('Add') }}</flux:button>
        </form>
        <flux:error name="itemId" />
        <flux:error name="qty" />
    @endif
</div>
