<?php

use App\Services\AdjustmentsReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Discounts, refunds, write-offs and voids (M13-07), with reasons and who did them. */
new #[Title('Discounts, refunds & voids')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $show = 'voids'; // discounts | refunds | write_offs | voids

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

    public function with(AdjustmentsReport $report): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > AdjustmentsReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'r' => $problem ? null : $report->between($from, $to),
            'sections' => ['voids' => __('Voids'), 'discounts' => __('Discounts'), 'refunds' => __('Refunds'), 'write_offs' => __('Write-offs')],
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Discounts, refunds & voids') }}</flux:heading>
        <flux:subheading>{{ __('Everything that reduced or cancelled money, with the reason and the people involved.') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-2">
        <flux:input type="date" wire:model.live="from" :label="__('From')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-3 sm:grid-cols-4">
            @foreach ($sections as $key => $label)
                <button type="button" wire:click="$set('show', '{{ $key }}')" @class(['rounded-lg border p-3 text-start', 'border-indigo-500 ring-1 ring-indigo-500' => $show === $key, 'border-zinc-200 dark:border-zinc-700' => $show !== $key])>
                    <div class="text-sm text-zinc-500">{{ $label }} · {{ count($r[$key]) }}</div>
                    <div class="text-lg font-semibold">{{ Money::format($r['totals'][$key]) }}</div>
                </button>
            @endforeach
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('When') }}</flux:table.column>
                <flux:table.column>{{ __('What') }}</flux:table.column>
                <flux:table.column>{{ __('Patient / payee') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
                <flux:table.column>{{ __('Reason') }}</flux:table.column>
                <flux:table.column>{{ __('By') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($r[$show] as $i => $line)
                    <flux:table.row :key="$show.$i">
                        <flux:table.cell class="text-sm">{{ $line['date']->format('j M, H:i') }}</flux:table.cell>
                        <flux:table.cell>
                            @if ($line['url'])
                                <flux:link :href="$line['url']" class="font-mono text-sm">{{ $line['ref'] }}</flux:link>
                            @else
                                <span class="font-mono text-sm">{{ $line['ref'] }}</span>
                            @endif
                            @if ($line['status'])
                                <flux:badge size="sm">{{ $line['status'] }}</flux:badge>
                            @endif
                            @if ($line['note'])
                                <div class="text-xs text-zinc-500">{{ $line['note'] }}</div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $line['patient'] }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-medium">{{ Money::format($line['amount']) }}</flux:table.cell>
                        <flux:table.cell class="text-sm">{{ $line['reason'] }}</flux:table.cell>
                        <flux:table.cell class="text-sm">{{ $line['by'] }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('None in these dates.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>

        @if ($r['people'])
            <flux:card>
                <flux:heading class="mb-2">{{ __('By person') }}</flux:heading>
                <div class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                    @foreach ($r['people'] as $p)
                        <div class="flex flex-wrap justify-between gap-2">
                            <span class="font-medium">{{ $p['name'] }}</span>
                            <span class="text-zinc-600 dark:text-zinc-300">
                                {{ __(':n voids (:amount)', ['n' => $p['voids'], 'amount' => Money::format($p['void_total'])]) }}
                                · {{ __(':n discounts (:amount)', ['n' => $p['discounts'], 'amount' => Money::format($p['discount_total'])]) }}
                                · {{ __(':n refunds', ['n' => $p['refunds']]) }} · {{ __(':n write-offs', ['n' => $p['write_offs']]) }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </flux:card>
        @endif
    @endif
</div>
