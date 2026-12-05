<?php

use App\Enums\PaymentMethod;
use App\Services\CashFlowReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Income vs expenses (M13-06): money in, money out and what is left, per day or month. */
new #[Title('Income vs expenses')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $by = 'month'; // day | month

    public function mount(): void
    {
        Gate::authorize('reports.finance');
        $this->from = $this->valid($this->from) ?? today()->subMonths(5)->startOfMonth()->toDateString();
        $this->to = $this->valid($this->to) ?? today()->toDateString();
    }

    private function valid(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function with(CashFlowReport $report): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());
        $by = $this->by === 'day' ? 'day' : 'month';
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > CashFlowReport::MAX_DAYS => __('Choose at most a year.'),
            $by === 'day' && $from->diffInDays($to) > 62 => __('Show by day for up to two months; use months for longer.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'r' => $problem ? null : $report->between($from, $to, $by),
            'methods' => collect(PaymentMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()]),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Income vs expenses') }}</flux:heading>
        <flux:subheading>{{ __('Money that came in (receipts) and went out (paid vouchers, refunds included), and what is left.') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input type="date" wire:model.live="from" :label="__('From')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
        <flux:radio.group wire:model.live="by" variant="segmented" :label="__('Per')">
            <flux:radio value="month" :label="__('Month')" />
            <flux:radio value="day" :label="__('Day')" />
        </flux:radio.group>
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-3 sm:grid-cols-3">
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Came in') }}</div><div class="text-xl font-semibold">{{ Money::format($r['in']) }}</div>
                <div class="mt-1 flex flex-wrap gap-1">@foreach ($r['in_by_method'] as $m => $a)<flux:badge size="sm">{{ $methods[$m] }}: {{ Money::format($a) }}</flux:badge> @endforeach</div>
            </flux:card>
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Went out') }}</div><div class="text-xl font-semibold">{{ Money::format($r['out']) }}</div>
                <div class="mt-1 flex flex-wrap gap-1">@foreach ($r['out_by_method'] as $m => $a)<flux:badge size="sm">{{ $methods[$m] }}: {{ Money::format($a) }}</flux:badge> @endforeach</div>
            </flux:card>
            <flux:card>
                <div class="text-sm text-zinc-500">{{ __('Left') }}</div>
                <div @class(['text-xl font-semibold', 'text-red-600' => \App\Support\Money::toPaisa($r['net']) < 0, 'text-green-700' => \App\Support\Money::toPaisa($r['net']) > 0])>{{ Money::format($r['net']) }}</div>
            </flux:card>
        </div>

        <div class="grid gap-6 lg:grid-cols-3">
            <div class="lg:col-span-2">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ $by === 'day' ? __('Day') : __('Month') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Came in') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Went out') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Left') }}</flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($r['lines'] as $line)
                            <flux:table.row :key="$line['start']">
                                <flux:table.cell>{{ $line['label'] }}</flux:table.cell>
                                <flux:table.cell align="end">{{ Money::format($line['in']) }}</flux:table.cell>
                                <flux:table.cell align="end">{{ Money::format($line['out']) }}</flux:table.cell>
                                <flux:table.cell align="end" @class(['font-medium', 'text-red-600' => Money::toPaisa($line['net']) < 0])>{{ Money::format($line['net']) }}</flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
            <flux:card>
                <div class="mb-2 text-sm text-zinc-500">{{ __('Went out on') }}</div>
                @forelse ($r['out_by_category'] as $row)
                    <div class="flex justify-between text-sm"><span>{{ $row['name'] }}</span><span class="tabular-nums">{{ Money::format($row['total']) }}</span></div>
                @empty
                    <flux:text class="text-sm">{{ __('Nothing paid out.') }}</flux:text>
                @endforelse
            </flux:card>
        </div>
    @endif
</div>
