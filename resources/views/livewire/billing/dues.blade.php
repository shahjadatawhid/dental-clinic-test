<?php

use App\Services\DuesReport;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * Dues with aging (M07-16): every patient who owes, split by how old the bills are.
 * For the front desk to follow up and the accountant to watch; export as CSV.
 */
new #[Title('Dues')] class extends Component {
    #[Url]
    public string $search = '';

    #[Url]
    public int $minAge = 0; // 0 | 31 | 61 | 91

    #[Url]
    public string $sort = 'amount'; // amount | oldest

    public function mount(): void
    {
        Gate::authorize('invoices.view');
    }

    public function with(DuesReport $report): array
    {
        $minAge = in_array($this->minAge, [0, 31, 61, 91], true) ? $this->minAge : 0;
        $sort = $this->sort === 'oldest' ? 'oldest' : 'amount';

        return [
            'report' => $report->asOf(today(), $this->search, $minAge, $sort),
            'buckets' => DuesReport::BUCKETS,
            'canExport' => Gate::allows('reports.export'),
            'canTakePayment' => Gate::allows('payments.create'),
            'canOpenPatient' => Gate::allows('patients.view'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Dues') }}</flux:heading>
            <flux:subheading>{{ __('Who owes, and for how long — by the date of each unpaid bill (opening balances included).') }}</flux:subheading>
        </div>
        @if ($canExport)
            <flux:button icon="arrow-down-tray" :href="route('billing.dues.export', ['search' => $search, 'minAge' => $minAge, 'sort' => $sort])">{{ __('Export CSV') }}</flux:button>
        @endif
    </div>

    <div class="grid gap-3 sm:grid-cols-5">
        <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
            <div class="text-xs text-zinc-500">{{ __('Total due') }} · {{ trans_choice(':count patient|:count patients', $report['patients'], ['count' => $report['patients']]) }}</div>
            <div class="text-xl font-semibold">{{ Money::format($report['total']) }}</div>
        </div>
        @foreach ($buckets as $key => $label)
            <div @class(['rounded-lg border p-3', 'border-zinc-200 dark:border-zinc-700' => $key !== 'older', 'border-red-300 dark:border-red-800' => $key === 'older'])>
                <div class="text-xs text-zinc-500">{{ __($label) }}</div>
                <div @class(['text-xl font-semibold', 'text-red-700 dark:text-red-400' => $key === 'older'])>{{ Money::format($report['totals'][$key]) }}</div>
            </div>
        @endforeach
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Name, ID or phone')" />
        <flux:select wire:model.live="minAge">
            <flux:select.option value="0">{{ __('Everyone who owes') }}</flux:select.option>
            <flux:select.option value="31">{{ __('Owing more than 30 days') }}</flux:select.option>
            <flux:select.option value="61">{{ __('Owing more than 60 days') }}</flux:select.option>
            <flux:select.option value="91">{{ __('Owing more than 90 days') }}</flux:select.option>
        </flux:select>
        <flux:select wire:model.live="sort">
            <flux:select.option value="amount">{{ __('Largest due first') }}</flux:select.option>
            <flux:select.option value="oldest">{{ __('Oldest due first') }}</flux:select.option>
        </flux:select>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Patient') }}</flux:table.column>
            <flux:table.column>{{ __('Phone') }}</flux:table.column>
            @foreach ($buckets as $label)
                <flux:table.column align="end">{{ __($label) }}</flux:table.column>
            @endforeach
            <flux:table.column align="end">{{ __('Due') }}</flux:table.column>
            <flux:table.column>{{ __('Since') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($report['rows'] as $row)
                @php $p = $row['patient']; @endphp
                <flux:table.row :key="'due'.$p->id">
                    <flux:table.cell variant="strong">
                        @if ($canOpenPatient)
                            <flux:link :href="route('patients.show', ['patient' => $p, 'tab' => 'billing'])" wire:navigate>{{ $p->full_name }}</flux:link>
                        @else
                            {{ $p->full_name }}
                        @endif
                        <div class="font-mono text-xs text-zinc-500">{{ $p->patient_code }}</div>
                    </flux:table.cell>
                    <flux:table.cell class="font-mono text-sm">{{ $p->phone }}</flux:table.cell>
                    @foreach (array_keys($buckets) as $key)
                        <flux:table.cell align="end" @class(['text-zinc-400' => $row['buckets'][$key] === '0.00', 'text-red-700 dark:text-red-400' => $key === 'older' && $row['buckets'][$key] !== '0.00'])>
                            {{ $row['buckets'][$key] === '0.00' ? '—' : Money::format($row['buckets'][$key]) }}
                        </flux:table.cell>
                    @endforeach
                    <flux:table.cell align="end" class="font-semibold">
                        {{ Money::format($row['due']) }}
                        @if ($row['opening'] !== '0.00')
                            <div class="text-xs font-normal text-amber-700 dark:text-amber-400">{{ __(':amount from old records', ['amount' => Money::format($row['opening'])]) }}</div>
                        @endif
                        @if ($row['credit'] !== '0.00')
                            <div class="text-xs font-normal text-green-700">{{ __('advance :amount', ['amount' => Money::format($row['credit'])]) }}</div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell class="text-sm">
                        {{ $row['oldest']->format('j M Y') }}
                        <div class="text-xs text-zinc-500">
                            {{ trans_choice(':count bill|:count bills', $row['bills'], ['count' => $row['bills']]) }}
                            · {{ $row['last_paid'] ? __('last paid :date', ['date' => $row['last_paid']->format('j M')]) : __('nothing paid yet') }}
                        </div>
                    </flux:table.cell>
                    <flux:table.cell align="end">
                        @if ($canTakePayment)
                            <flux:button size="xs" icon="banknotes" x-on:click="$wire.dispatch('take-payment', { patientId: {{ $p->id }} })">{{ __('Take payment') }}</flux:button>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="9" class="text-center text-zinc-500">{{ __('Nobody owes anything.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($canTakePayment)
        <livewire:billing.take-payment />
    @endif
</div>
