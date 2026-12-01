<?php

use App\Actions\Inventory\StockCount;
use App\Enums\InventoryCategory;
use App\Models\InventoryItem;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Stock count (M12-04): type what is on the shelf; the differences are adjusted, all with
   one reason. Blank = not counted. */
new #[Title('Stock count')] class extends Component {
    #[Url]
    public string $category = '';

    public array $counted = [];

    public string $reason = '';

    public array $result = [];

    public function mount(): void
    {
        Gate::authorize('inventory.adjust');
        $this->reason = __('Stock count :date', ['date' => today()->format('j M Y')]);
    }

    public function save(StockCount $count): void
    {
        $this->resetErrorBag();
        try {
            $changed = $count->apply($this->counted, $this->reason);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $f => $m) {
                $this->addError($f, $m[0]);
            }

            return;
        }
        $this->result = array_map(fn ($c) => ['name' => $c['item']->name, 'from' => $c['item']->qty($c['from']), 'to' => $c['item']->qty($c['to'])], $changed);
        $this->counted = [];
    }

    public function with(): array
    {
        return [
            'items' => InventoryItem::query()->active()
                ->when(InventoryCategory::tryFrom($this->category), fn ($q, $c) => $q->where('category', $c->value))
                ->orderBy('category')->orderBy('name')->get(),
            'categories' => InventoryCategory::cases(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Stock count') }}</flux:heading>
        <flux:subheading>{{ __('Type what is on the shelf. Only differences are saved, as adjustments. Leave blank what you did not count.') }}</flux:subheading>
    </div>

    @if ($result !== [])
        <flux:callout variant="success" icon="check-circle" :heading="__(':n item(s) adjusted.', ['n' => count($result)])">
            <flux:callout.text>
                @foreach ($result as $r)
                    <div>{{ $r['name'] }}: {{ $r['from'] }} → {{ $r['to'] }}</div>
                @endforeach
            </flux:callout.text>
        </flux:callout>
    @endif

    <form wire:submit="save" class="flex flex-col gap-4">
        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="category" class="max-w-56">
                <flux:select.option value="">{{ __('All categories') }}</flux:select.option>
                @foreach ($categories as $c)
                    <flux:select.option :value="$c->value">{{ $c->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="reason" :label="__('Reason')" class="max-w-80" />
        </div>
        <flux:error name="reason" />
        <flux:error name="counted" />

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Item') }}</flux:table.column>
                <flux:table.column align="end">{{ __('System shows') }}</flux:table.column>
                <flux:table.column>{{ __('Counted') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Difference') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($items as $i)
                    @php
                        $raw = trim((string) ($counted[$i->id] ?? ''));
                        $diff = is_numeric($raw) ? round((float) $raw - (float) $i->qty_on_hand, 2) : null;
                    @endphp
                    <flux:table.row :key="'cnt'.$i->id">
                        <flux:table.cell variant="strong">{{ $i->name }} <span class="text-xs text-zinc-500">{{ $i->category->label() }}</span></flux:table.cell>
                        <flux:table.cell align="end">{{ $i->qty() }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:input wire:model.live.debounce.400ms="counted.{{ $i->id }}" size="sm" inputmode="decimal" class="max-w-28" />
                            <flux:error :name="'counted.'.$i->id" />
                        </flux:table.cell>
                        <flux:table.cell align="end" @class(['font-medium', 'text-green-700' => $diff > 0, 'text-red-600' => $diff < 0])>
                            {{ $diff === null ? '' : ($diff == 0 ? __('matches') : ($diff > 0 ? '+' : '').rtrim(rtrim(number_format($diff, 2, '.', ''), '0'), '.')) }}
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('No items.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        <flux:button type="submit" variant="primary" class="self-start">{{ __('Save count') }}</flux:button>
    </form>
</div>
