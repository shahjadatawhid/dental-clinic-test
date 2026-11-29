<?php

use App\Actions\Procedures\SaveProcedure;
use App\Enums\ProcedureCategory;
use App\Models\Procedure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * The procedure catalog: treatments and their prices. Price changes need a reason and
 * are kept in the price history; procedures are deactivated, never deleted.
 */
new #[Title('Procedures')] class extends Component {
    #[Url]
    public string $search = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $status = 'active';

    public ?int $editingId = null;

    public array $form = [];

    public ?int $historyId = null;

    public string $notice = '';

    public function mount(): void
    {
        Gate::authorize('procedures.view');
    }

    public function create(): void
    {
        Gate::authorize('procedures.manage');
        $this->editingId = null;
        $this->form = ['code' => '', 'name' => '', 'category' => 'consultation', 'default_price' => '', 'is_tooth_specific' => false,
            'is_settlement_eligible' => true, 'is_active' => true, 'notes' => '', 'price_reason' => ''];
        $this->resetErrorBag();
        $this->modal('procedure')->show();
    }

    public function edit(int $id): void
    {
        Gate::authorize('procedures.manage');
        $p = Procedure::findOrFail($id);
        $this->editingId = $p->id;
        $this->form = [
            ...$p->only(['code', 'name', 'is_tooth_specific', 'is_settlement_eligible', 'is_active']),
            'category' => $p->category->value,
            'default_price' => $p->default_price,
            'notes' => $p->notes ?? '',
            'price_reason' => '',
        ];
        $this->resetErrorBag();
        $this->modal('procedure')->show();
    }

    public function save(SaveProcedure $action): void
    {
        Gate::authorize('procedures.manage');
        $this->resetErrorBag();

        try {
            $p = $action->handle($this->editingId ? Procedure::findOrFail($this->editingId) : null, $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError("form.{$field}", $messages[0]);
            }

            return;
        }

        $this->modal('procedure')->close();
        $this->notice = __(':name saved.', ['name' => $p->name]);
    }

    public function showHistory(int $id): void
    {
        Gate::authorize('procedures.view');
        $this->historyId = $id;
        $this->modal('price-history')->show();
    }

    public function with(): array
    {
        $term = trim($this->search);
        $editing = $this->editingId ? Procedure::find($this->editingId) : null;

        return [
            'procedures' => Procedure::query()
                ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%")))
                ->when(ProcedureCategory::tryFrom($this->category), fn ($q, $c) => $q->where('category', $c))
                ->when($this->status !== 'all', fn ($q) => $q->where('is_active', $this->status === 'active'))
                ->orderBy('category')->orderBy('name')
                ->get(),
            'categories' => ProcedureCategory::cases(),
            'canManage' => Gate::allows('procedures.manage'),
            'priceChanged' => $editing && \App\Support\Money::normalize((string) ($this->form['default_price'] ?? '')) !== $editing->default_price,
            'history' => $this->historyId ? Procedure::with('prices.creator:id,name')->find($this->historyId) : null,
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Procedures') }}</flux:heading>
            <flux:subheading>{{ __('Treatments and their prices (BDT). A price change keeps the old price in the history.') }}</flux:subheading>
        </div>
        @if ($canManage)
            <flux:button variant="primary" icon="plus" wire:click="create">{{ __('Add procedure') }}</flux:button>
        @endif
    </div>

    @if ($notice !== '')
        <flux:callout variant="success" icon="check-circle" :heading="$notice" />
    @endif

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Name or code')" />
        <flux:select wire:model.live="category">
            <flux:select.option value="">{{ __('All categories') }}</flux:select.option>
            @foreach ($categories as $c)
                <flux:select.option :value="$c->value">{{ $c->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="status">
            <flux:select.option value="active">{{ __('In use') }}</flux:select.option>
            <flux:select.option value="inactive">{{ __('Not in use') }}</flux:select.option>
            <flux:select.option value="all">{{ __('All') }}</flux:select.option>
        </flux:select>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Code') }}</flux:table.column>
            <flux:table.column>{{ __('Procedure') }}</flux:table.column>
            <flux:table.column>{{ __('Category') }}</flux:table.column>
            <flux:table.column align="end">{{ __('Price') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($procedures as $p)
                <flux:table.row :key="$p->id">
                    <flux:table.cell class="font-mono text-sm">{{ $p->code }}</flux:table.cell>
                    <flux:table.cell variant="strong">
                        {{ $p->name }}
                        @if ($p->is_tooth_specific) <flux:badge size="sm" color="sky">{{ __('per tooth') }}</flux:badge> @endif
                        @unless ($p->is_active) <flux:badge size="sm" color="zinc">{{ __('Not in use') }}</flux:badge> @endunless
                    </flux:table.cell>
                    <flux:table.cell>{{ $p->category->label() }}</flux:table.cell>
                    <flux:table.cell align="end" class="font-medium">{{ \App\Support\Money::format($p->default_price) }}</flux:table.cell>
                    <flux:table.cell align="end">
                        <flux:button size="xs" variant="ghost" wire:click="showHistory({{ $p->id }})">{{ __('Price history') }}</flux:button>
                        @if ($canManage)
                            <flux:button size="xs" variant="ghost" icon="pencil-square" wire:click="edit({{ $p->id }})">{{ __('Edit') }}</flux:button>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5" class="text-center text-zinc-500">{{ __('No procedures found.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($canManage)
    <flux:modal name="procedure" class="w-full max-w-lg">
        <form wire:submit="save" class="flex flex-col gap-4">
            <flux:heading size="lg">{{ $editingId ? __('Edit procedure') : __('Add procedure') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input wire:model="form.code" :label="__('Code')" placeholder="RCT-ANT" />
                <flux:input wire:model="form.name" :label="__('Name')" class="sm:col-span-2" />
                <flux:select wire:model="form.category" :label="__('Category')">
                    @foreach ($categories as $c)
                        <flux:select.option :value="$c->value">{{ $c->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model.live.blur="form.default_price" :label="__('Price (৳)')" inputmode="decimal" />
            </div>
            @if ($priceChanged)
                <flux:input wire:model="form.price_reason" :label="__('Why is the price changing?')" :description="__('Takes effect today. The old price stays in the history.')" />
            @endif
            <flux:checkbox wire:model="form.is_tooth_specific" :label="__('Done per tooth (asks for the tooth number)')" />
            <flux:checkbox wire:model="form.is_settlement_eligible" :label="__('Counts for doctor settlement')" />
            <flux:checkbox wire:model="form.is_active" :label="__('In use')" :description="__('Untick instead of deleting; past treatments keep it.')" />
            <flux:textarea wire:model="form.notes" rows="2" :label="__('Notes')" />
            <flux:button type="submit" variant="primary" class="self-start">{{ __('Save') }}</flux:button>
        </form>
    </flux:modal>
    @endif

    <flux:modal name="price-history" class="w-full max-w-md">
        @if ($history)
            <div class="flex flex-col gap-3">
                <flux:heading size="lg">{{ $history->name }}</flux:heading>
                @foreach ($history->prices as $price)
                    <div class="flex justify-between border-b border-zinc-100 pb-2 text-sm last:border-0 dark:border-zinc-800" wire:key="ph{{ $price->id }}">
                        <div>
                            <div class="font-medium">{{ \App\Support\Money::format($price->price) }}</div>
                            <div class="text-xs text-zinc-500">{{ $price->reason }}</div>
                        </div>
                        <div class="text-right text-xs text-zinc-500">
                            {{ __('from :date', ['date' => $price->effective_from->format('j M Y')]) }}
                            <div>{{ $price->creator?->name }}</div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </flux:modal>
</div>
