<?php

use App\Services\IncomeReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Income (M13-05): billed and collected per doctor and procedure, money by method. */
new #[Title('Income report')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $by = 'doctor'; // doctor | procedure

    public function mount(): void
    {
        Gate::authorize('reports.finance');
        $this->from = $this->valid($this->from) ?? today()->startOfMonth()->toDateString();
        $this->to = $this->valid($this->to) ?? today()->toDateString();
    }

    private function valid(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function with(IncomeReport $report): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > IncomeReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'r' => $problem ? null : $report->between($from, $to),
            'methods' => IncomeReport::methodLabels(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Income report') }}</flux:heading>
        <flux:subheading>{{ __('What was billed for treatment and what was collected on it, per doctor and per procedure.') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input type="date" wire:model.live="from" :label="__('From')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
        <flux:radio.group wire:model.live="by" variant="segmented" :label="__('Show by')">
            <flux:radio value="doctor" :label="__('Doctor')" />
            <flux:radio value="procedure" :label="__('Procedure')" />
        </flux:radio.group>
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <flux:card><div class="text-sm text-zinc-500">{{ __('Billed (after discounts)') }}</div><div class="text-xl font-semibold">{{ Money::format($r['billed']) }}</div><div class="text-xs text-zinc-500">{{ __('discounts :amount', ['amount' => Money::format($r['discounts'])]) }}</div></flux:card>
            <flux:card><div class="text-sm text-zinc-500">{{ __('Collected on treatment') }}</div><div class="text-xl font-semibold">{{ Money::format($r['collected']) }}</div></flux:card>
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Money received') }}</div><div class="text-xl font-semibold">{{ Money::format($r['received']) }}</div>
                <div class="mt-1 flex flex-wrap gap-1">
                    @foreach ($r['by_method'] as $m => $amount)
                        <flux:badge size="sm">{{ $methods[$m] }}: {{ Money::format($amount) }}</flux:badge>
                    @endforeach
                </div>
            </flux:card>
            <flux:card class="text-sm">
                <div class="flex justify-between"><span class="text-zinc-500">{{ __('Advances not on a bill') }}</span><span>{{ Money::format($r['advances']) }}</span></div>
                <div class="flex justify-between"><span class="text-zinc-500">{{ __('Collected on old dues') }}</span><span>{{ Money::format($r['opening_collected']) }}</span></div>
                <div class="flex justify-between"><span class="text-zinc-500">{{ __('Refunded') }}</span><span>−{{ Money::format($r['refunds']) }}</span></div>
                <div class="flex justify-between"><span class="text-zinc-500">{{ __('Written off') }}</span><span>{{ Money::format($r['written_off']) }}</span></div>
            </flux:card>
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ $by === 'procedure' ? __('Procedure') : __('Doctor') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Lines billed') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Billed') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Collected') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($r[$by === 'procedure' ? 'by_procedure' : 'by_doctor'] as $row)
                    <flux:table.row :key="$row['key']">
                        <flux:table.cell variant="strong">{{ $row['label'] }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $row['lines'] }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($row['billed']) }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-medium">{{ Money::format($row['collected']) }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="4" class="text-center text-zinc-500">{{ __('No treatment billed or collected in these dates.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
        <flux:text class="text-xs">{{ __('Collected is counted when money is put on a bill — the day it is received, or the day an advance is used — and shared over the bill\'s lines by their amounts.') }}</flux:text>
    @endif
</div>
