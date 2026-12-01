<?php

use App\Actions\Inventory\SaveItem;
use App\Enums\InventoryCategory;
use App\Models\InventoryItem;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/* Stock items (M12-01): what the clinic keeps, how much is on hand, what is running low. */
new #[Title('Stock')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $category = '';

    #[Url]
    public bool $lowOnly = false;

    public ?int $editingId = null;

    public array $form = [];

    public string $notice = '';

    public const UNITS = ['piece', 'box', 'pack', 'bottle', 'tube', 'cartridge', 'ml', 'g', 'pair', 'roll'];

    public function mount(): void
    {
        Gate::authorize('inventory.view');
    }

    public function updating(string $p): void
    {
        if (in_array($p, ['search', 'category', 'lowOnly'], true)) {
            $this->resetPage();
        }
    }

    public function create(): void
    {
        Gate::authorize('inventory.manage');
        $this->editingId = null;
        $this->form = ['sku' => '', 'name' => '', 'category' => 'consumable', 'unit' => 'piece', 'reorder_level' => '', 'track_expiry' => false, 'notes' => '', 'is_active' => true];
        $this->resetErrorBag();
        $this->modal('item')->show();
    }

    public function edit(int $id): void
    {
        Gate::authorize('inventory.manage');
        $i = InventoryItem::findOrFail($id);
        $this->editingId = $i->id;
        $this->form = ['sku' => (string) $i->sku, 'name' => $i->name, 'category' => $i->category->value, 'unit' => $i->unit,
            'reorder_level' => rtrim(rtrim((string) $i->reorder_level, '0'), '.'), 'track_expiry' => $i->track_expiry, 'notes' => (string) $i->notes, 'is_active' => $i->is_active];
        $this->resetErrorBag();
        $this->modal('item')->show();
    }

    public function save(SaveItem $action): void
    {
        $this->resetErrorBag();
        try {
            $i = $action->handle($this->editingId ? InventoryItem::findOrFail($this->editingId) : null, $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError("form.{$f}", $m[0]);
            }

            return;
        }
        $this->modal('item')->close();
        $this->notice = __(':name saved.', ['name' => $i->name]);
    }

    public function with(): array
    {
        $term = trim($this->search);

        return [
            'items' => InventoryItem::query()
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.$term.'%')->orWhere('sku', 'like', '%'.$term.'%')))
                ->when(InventoryCategory::tryFrom($this->category), fn ($q, $c) => $q->where('category', $c->value))
                ->when($this->lowOnly, fn ($q) => $q->low())
                ->orderByDesc('is_active')->orderBy('name')
                ->paginate(50),
            'lowCount' => InventoryItem::query()->active()->low()->count(),
            'categories' => InventoryCategory::cases(),
            'units' => self::UNITS,
            'canManage' => Gate::allows('inventory.manage'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Stock') }}</flux:heading>
            <flux:subheading>{{ __('Supplies the clinic keeps. Stock changes only by receiving, using or adjusting it.') }}</flux:subheading>
        </div>
        @if ($canManage)
            <flux:button variant="primary" icon="plus" wire:click="create">{{ __('Add item') }}</flux:button>
        @endif
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    <div class="flex flex-wrap items-end gap-3">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Name or code')" class="max-w-64" />
        <flux:select wire:model.live="category" class="max-w-56">
            <flux:select.option value="">{{ __('All categories') }}</flux:select.option>
            @foreach ($categories as $c)
                <flux:select.option :value="$c->value">{{ $c->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:checkbox wire:model.live="lowOnly" :label="__('Running low (:n)', ['n' => $lowCount])" />
    </div>

    <flux:table :paginate="$items">
        <flux:table.columns>
            <flux:table.column>{{ __('Item') }}</flux:table.column>
            <flux:table.column>{{ __('Category') }}</flux:table.column>
            <flux:table.column align="end">{{ __('On hand') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Reorder at') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($items as $i)
                <flux:table.row :key="'inv'.$i->id">
                    <flux:table.cell variant="strong">
                        {{ $i->name }}
                        @if ($i->sku)
                            <span class="font-mono text-xs text-zinc-500">{{ $i->sku }}</span>
                        @endif
                        @if ($i->track_expiry)
                            <flux:badge size="sm" color="zinc">{{ __('expiry tracked') }}</flux:badge>
                        @endif
                        @unless ($i->is_active)
                            <flux:badge size="sm" color="zinc">{{ __('Not in use') }}</flux:badge>
                        @endunless
                    </flux:table.cell>
                    <flux:table.cell>{{ $i->category->label() }}</flux:table.cell>
                    <flux:table.cell align="end" @class(['font-medium', 'text-red-600' => $i->isLow()])>{{ $i->qty() }}</flux:table.cell>
                    <flux:table.cell align="end" class="text-zinc-500">{{ (float) $i->reorder_level > 0 ? $i->qty($i->reorder_level) : '—' }}</flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($canManage)
                            <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="edit({{ $i->id }})" :aria-label="__('Edit')" />
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('No items.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($canManage)
        <flux:modal name="item" class="w-full max-w-lg">
            <form wire:submit="save" class="flex flex-col gap-4">
                <flux:heading size="lg">{{ $editingId ? __('Edit item') : __('Add item') }}</flux:heading>
                <div class="grid gap-3 sm:grid-cols-3">
                    <div class="sm:col-span-2"><flux:input wire:model="form.name" :label="__('Name')" :placeholder="__('e.g. Nitrile gloves (M)')" /></div>
                    <flux:input wire:model="form.sku" :label="__('Code')" :placeholder="__('optional')" />
                    <flux:select wire:model="form.category" :label="__('Category')">
                        @foreach ($categories as $c)
                            <flux:select.option :value="$c->value">{{ $c->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="form.unit" :label="__('Counted in')">
                        @foreach ($units as $u)
                            <flux:select.option :value="$u">{{ __($u) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="form.reorder_level" :label="__('Reorder at')" inputmode="decimal" placeholder="0" />
                </div>
                <flux:checkbox wire:model="form.track_expiry" :label="__('Track expiry dates (batches)')" />
                <flux:input wire:model="form.notes" :label="__('Notes')" :placeholder="__('e.g. usual supplier, storage')" />
                <flux:checkbox wire:model="form.is_active" :label="__('In use')" />
                @foreach (['name', 'sku', 'category', 'unit', 'reorder_level', 'track_expiry', 'notes'] as $f)
                    <flux:error :name="'form.'.$f" />
                @endforeach
                <flux:button type="submit" variant="primary" class="self-start">{{ __('Save') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</div>
