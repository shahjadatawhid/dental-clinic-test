<?php

use App\Models\Lab;
use App\Services\LabReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Lab report (M13-10): turnaround per lab in a period, overdue work now, and lab bills due
   (bills only for lab.view_cost). */
new #[Title('Lab report')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $lab = '';

    public function mount(): void
    {
        Gate::authorize('lab.view');
        $this->from = $this->valid($this->from) ?? today()->subMonths(2)->startOfMonth()->toDateString();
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
            $from->diffInDays($to) > LabReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'r' => $problem ? null : app(LabReport::class)->between($from, $to, $this->lab !== '' ? (int) $this->lab : null),
            'labs' => Lab::query()->orderBy('name')->get(['id', 'name']),
            'canSeeCost' => Gate::allows('lab.view_cost'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Lab report') }}</flux:heading>
        <flux:subheading>{{ __('How long each lab takes, what is late, and what the clinic still owes the labs.') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input type="date" wire:model.live="from" :label="__('Came back from')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
        <flux:select wire:model.live="lab" :label="__('Lab')">
            <flux:select.option value="">{{ __('All labs') }}</flux:select.option>
            @foreach ($labs as $l)
                <flux:select.option :value="$l->id">{{ $l->name }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div @class(['grid gap-3', 'sm:grid-cols-4' => $canSeeCost, 'sm:grid-cols-3' => ! $canSeeCost])>
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Came back') }}</div>
                <div class="text-xl font-semibold">{{ $r['totals']['back'] }}</div>
                <div class="text-sm text-zinc-500">{{ $r['totals']['avg_days'] !== null ? __(':n days on average', ['n' => $r['totals']['avg_days']]) : '—' }}</div>
            </flux:card>
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Came back late') }}</div>
                <div @class(['text-xl font-semibold', 'text-red-600' => $r['totals']['late'] > 0])>{{ $r['totals']['late'] }}</div>
            </flux:card>
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Overdue now') }}</div>
                <div @class(['text-xl font-semibold', 'text-red-600' => $r['totals']['overdue_now'] > 0])>{{ $r['totals']['overdue_now'] }}</div>
            </flux:card>
            @if ($canSeeCost)
                <flux:card>
                    <div class="text-sm text-zinc-500">{{ __('Owed to labs now') }}</div>
                    <div class="text-xl font-semibold">{{ Money::format($r['totals']['due']) }}</div>
                </flux:card>
            @endif
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Lab') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Sent') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Came back') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Avg days') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Longest') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Late') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Overdue now') }}</flux:table.column>
                @if ($canSeeCost)
                    <flux:table.column align="end">{{ __('Charged') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Paid') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Due') }}</flux:table.column>
                @endif
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($r['labs'] as $row)
                    <flux:table.row :key="'lab'.$row['lab']->id">
                        <flux:table.cell variant="strong">{{ $row['lab']->name }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $row['sent'] }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $row['back'] }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $row['avg_days'] ?? '—' }}</flux:table.cell>
                        <flux:table.cell align="end">{{ $row['max_days'] ?? '—' }}</flux:table.cell>
                        <flux:table.cell align="end" @class(['text-red-600' => $row['late'] > 0])>{{ $row['late'] }}</flux:table.cell>
                        <flux:table.cell align="end" @class(['text-red-600' => $row['overdue_now'] > 0])>{{ $row['overdue_now'] }}</flux:table.cell>
                        @if ($canSeeCost)
                            <flux:table.cell align="end">{{ Money::format($row['charged']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ Money::format($row['paid']) }}</flux:table.cell>
                            <flux:table.cell align="end" class="font-medium">
                                {{ Money::format($row['due']) }}
                                @if ($row['oldest_unpaid'])
                                    <div class="text-xs font-normal text-zinc-500">{{ __('since :date', ['date' => $row['oldest_unpaid']->format('j M Y')]) }}</div>
                                @endif
                            </flux:table.cell>
                        @endif
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell :colspan="$canSeeCost ? 10 : 7" class="text-center text-zinc-500">{{ __('No lab work in this period.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
        @if ($canSeeCost)
            <flux:text class="text-sm">{{ __('Bills are what is owed today, whatever the dates above. Pay them from') }} <flux:link :href="route('lab.bills')" wire:navigate>{{ __('Lab bills due') }}</flux:link>.</flux:text>
        @endif
    @endif
</div>
