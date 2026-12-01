<?php

use App\Services\HistoryReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Before go-live (M14-07): the clinic's imported income and expenses from its old records,
   kept apart from the live reports. */
new #[Title('Before go-live')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        Gate::authorize('reports.finance');
        $span = app(HistoryReport::class)->span();
        $this->from = $this->valid($this->from) ?? ($span[0] ?? today()->startOfYear()->toDateString());
        $this->to = $this->valid($this->to) ?? ($span[1] ?? today()->toDateString());
    }

    private function valid(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function with(): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());

        return [
            'problem' => $to->lt($from) ? __('The end date is before the start date.') : null,
            'r' => $to->lt($from) ? null : app(HistoryReport::class)->between($from, $to),
            'span' => app(HistoryReport::class)->span(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Before go-live') }}</flux:heading>
        <flux:subheading>{{ __('Income and expenses brought in from the clinic\'s old records. They are not receipts or vouchers and are not in the other reports.') }}</flux:subheading>
    </div>

    @if ($span === null)
        <flux:callout icon="information-circle" :heading="__('No history has been imported.')">
            <flux:callout.text>
                {{ __('Bring it in from Import data → Income before go-live / Expenses before go-live.') }}
                @can('imports.view')
                    <flux:link :href="route('imports.index')" wire:navigate>{{ __('Import data') }}</flux:link>
                @endcan
            </flux:callout.text>
        </flux:callout>
    @else
        <div class="grid gap-3 sm:grid-cols-2">
            <flux:input type="date" wire:model.live="from" :label="__('From')" />
            <flux:input type="date" wire:model.live="to" :label="__('To')" />
        </div>

        @if ($problem)
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
        @else
            <div class="grid gap-3 sm:grid-cols-3">
                <flux:card>
                    <div class="text-sm text-zinc-500">{{ __('Income') }}</div>
                    <div class="text-xl font-semibold">{{ Money::format($r['totals']['income']) }}</div>
                </flux:card>
                <flux:card>
                    <div class="text-sm text-zinc-500">{{ __('Expenses') }}</div>
                    <div class="text-xl font-semibold">{{ Money::format($r['totals']['expense']) }}</div>
                </flux:card>
                <flux:card>
                    <div class="text-sm text-zinc-500">{{ __('Income less expenses') }}</div>
                    <div @class(['text-xl font-semibold', 'text-red-600' => str_starts_with($r['totals']['net'], '-')])>{{ Money::format($r['totals']['net']) }}</div>
                </flux:card>
            </div>

            <div class="flex flex-col gap-2">
                <flux:heading size="lg">{{ __('By month') }}</flux:heading>
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Month') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Income') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Expenses') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Difference') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @forelse ($r['months'] as $m)
                            <flux:table.row :key="'m'.$m['month']">
                                <flux:table.cell variant="strong">{{ Carbon::parse($m['month'].'-01')->format('M Y') }}</flux:table.cell>
                                <flux:table.cell align="end">{{ Money::format($m['income']) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ Money::format($m['expense']) }}</flux:table.cell>
                                <flux:table.cell align="end" @class(['text-red-600' => str_starts_with($m['net'], '-')])>{{ Money::format($m['net']) }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('Nothing in these dates.') }}</flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </div>

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <flux:heading size="lg">{{ __('Income by doctor') }}</flux:heading>
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Rows') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Income') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($r['doctors'] as $d)
                                <flux:table.row :key="'d'.$loop->index">
                                    <flux:table.cell>{{ $d['name'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $d['rows'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ Money::format($d['income']) }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
                <div class="flex flex-col gap-2">
                    <flux:heading size="lg">{{ __('Expenses by category') }}</flux:heading>
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Category') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Rows') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Expenses') }}</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($r['categories'] as $c)
                                <flux:table.row :key="'c'.$loop->index">
                                    <flux:table.cell>{{ $c['name'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ $c['rows'] }}</flux:table.cell>
                                    <flux:table.cell align="end">{{ Money::format($c['expense']) }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            </div>
        @endif
    @endif
</div>
