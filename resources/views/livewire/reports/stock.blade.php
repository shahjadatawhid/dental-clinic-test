<?php

use App\Enums\InventoryCategory;
use App\Services\StockReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Stock report (M13-11): opening, in, out and closing stock per item for a period, value
   on hand and stock past its expiry. */
new #[Title('Stock report')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $category = '';

    public function mount(): void
    {
        Gate::authorize('inventory.view');
        $this->from = $this->valid($this->from) ?? today()->startOfMonth()->toDateString();
        $this->to = $this->valid($this->to) ?? today()->toDateString();
    }

    private function valid(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function with(): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > StockReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'r' => $problem ? null : app(StockReport::class)->between($from, $to, $this->category ?: null),
            'categories' => InventoryCategory::cases(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    @php
        $n = fn (float $q) => rtrim(rtrim(number_format($q, 2, '.', ','), '0'), '.');
    @endphp
    <div>
        <flux:heading size="xl" level="1">{{ __('Stock report') }}</flux:heading>
        <flux:subheading>{{ __('What each item started with, what came in and went out, and what is left.') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input type="date" wire:model.live="from" :label="__('From')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
        <flux:select wire:model.live="category" :label="__('Category')">
            <flux:select.option value="">{{ __('All categories') }}</flux:select.option>
            @foreach ($categories as $c)
                <flux:select.option :value="$c->value">{{ $c->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-3 sm:grid-cols-2">
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Value on hand today') }}</div>
                <div class="text-xl font-semibold">{{ Money::format($r['totals']['value']) }}</div>
                <div class="text-xs text-zinc-500">{{ __('Quantity × what each batch cost; batches without a cost are not counted.') }}</div>
            </flux:card>
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Items with expired stock') }}</div>
                <div @class(['text-xl font-semibold', 'text-red-600' => $r['totals']['expired_now_items'] > 0])>{{ $r['totals']['expired_now_items'] }}</div>
                @if ($r['totals']['expired_now_items'] > 0)
                    <flux:link :href="route('inventory.alerts')" wire:navigate class="text-sm">{{ __('See stock alerts') }}</flux:link>
                @endif
            </flux:card>
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Item') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Opening') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Received') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Used') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Adjusted') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Expired') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Closing') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Value today') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($r['items'] as $row)
                    <flux:table.row :key="'st'.$row['item']->id">
                        <flux:table.cell variant="strong">
                            {{ $row['item']->name }} <span class="text-xs font-normal text-zinc-500">{{ __($row['item']->unit) }}</span>
                            @if ($row['expired_now'] > 0)
                                <flux:badge size="sm" color="red">{{ __(':qty expired', ['qty' => $n($row['expired_now'])]) }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">{{ $n($row['opening']) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $row['received'] ? '+'.$n($row['received']) : '—' }}</flux:table.cell>
                        <flux:table.cell align="end">
                            {{ $row['used'] ? '−'.$n($row['used']) : '—' }}
                            @if ($row['on_visits'] > 0)
                                <div class="text-xs text-zinc-500">{{ __(':qty on visits', ['qty' => $n($row['on_visits'])]) }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">{{ $row['adjusted'] ? ($row['adjusted'] > 0 ? '+' : '−').$n(abs($row['adjusted'])) : '—' }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $row['expired'] ? '−'.$n($row['expired']) : '—' }}</flux:table.cell>
                        <flux:table.cell align="end" @class(['font-medium', 'text-red-600' => $row['item']->is_active && (float) $row['item']->reorder_level > 0 && $row['closing'] <= (float) $row['item']->reorder_level])>{{ $n($row['closing']) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($row['value']) }}@if ($row['uncosted'])<span class="text-zinc-500">*</span>@endif</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="8" class="text-center text-zinc-500">{{ __('No items.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
        <flux:text class="text-sm">{{ __('Opening + received − used ± adjusted − expired = closing. * some batches have no cost.') }}</flux:text>
    @endif
</div>
