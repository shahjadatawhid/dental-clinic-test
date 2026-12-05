<?php

use App\Enums\PaymentMethod;
use App\Models\ExpenseCategory;
use App\Models\Payee;
use App\Services\ExpenseReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Money paid out (M08-05): paid vouchers by date, category, payee and method, with totals. */
new #[Title('Expenses')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $category = '';

    #[Url]
    public string $payee = '';

    #[Url]
    public string $method = '';

    #[Url]
    public string $search = '';

    #[Url]
    public string $groupBy = 'category'; // category | payee

    public function mount(): void
    {
        Gate::authorize('expenses.view');
        $this->from = $this->valid($this->from) ?? today()->startOfMonth()->toDateString();
        $this->to = $this->valid($this->to) ?? today()->toDateString();
    }

    private function valid(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return ['category_id' => (int) $this->category ?: null, 'payee_id' => (int) $this->payee ?: null, 'method' => $this->method ?: null, 'search' => $this->search];
    }

    public function with(ExpenseReport $report): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > ExpenseReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'result' => $problem ? null : $report->between($from, $to, $this->filters()),
            'categories' => ExpenseCategory::query()->with('parent')->get()->sortBy(fn ($c) => [$c->parent?->sort_order ?? $c->sort_order, $c->parent_id === null ? 0 : 1, $c->name])->values(),
            'payees' => Payee::query()->orderBy('name')->get(['id', 'name']),
            'methods' => PaymentMethod::cases(),
            'canExport' => Gate::allows('expenses.export'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Expenses') }}</flux:heading>
            <flux:subheading>{{ __('Money paid out — paid vouchers, by the day the money left.') }}</flux:subheading>
        </div>
        @if ($canExport && $result)
            <flux:button icon="arrow-down-tray" :href="route('expenses.export', ['from' => $from, 'to' => $to, ...array_filter($this->filters())])">{{ __('Export CSV') }}</flux:button>
        @endif
    </div>

    <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <flux:input type="date" wire:model.live="from" :label="__('From')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
        <flux:select wire:model.live="category" :label="__('Category')">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach ($categories as $c)
                <flux:select.option :value="$c->id">{{ $c->fullName() }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="payee" :label="__('Payee')">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach ($payees as $p)
                <flux:select.option :value="$p->id">{{ $p->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="method" :label="__('Paid by')">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            @foreach ($methods as $m)
                <flux:select.option :value="$m->value">{{ $m->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:input wire:model.live.debounce.300ms="search" :label="__('Search')" :placeholder="__('What for, payee, PV no.')" />
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-4 lg:grid-cols-3">
            <flux:card class="flex flex-col gap-1">
                <div class="text-sm text-zinc-500">{{ __('Total paid out') }} · {{ trans_choice(':count voucher|:count vouchers', $result['count'], ['count' => $result['count']]) }}</div>
                <div class="text-2xl font-semibold">{{ Money::format($result['total']) }}</div>
                <div class="mt-2 flex flex-wrap gap-2 text-xs">
                    @foreach ($result['by_method'] as $m => $sum)
                        <flux:badge size="sm">{{ \App\Enums\PaymentMethod::from($m)->label() }}: {{ Money::format($sum) }}</flux:badge>
                    @endforeach
                </div>
            </flux:card>
            <flux:card class="lg:col-span-2">
                <div class="mb-2 flex items-center justify-between">
                    <span class="text-sm text-zinc-500">{{ $groupBy === 'payee' ? __('By payee') : __('By category') }}</span>
                    <flux:radio.group wire:model.live="groupBy" variant="segmented" size="sm">
                        <flux:radio value="category" :label="__('Category')" />
                        <flux:radio value="payee" :label="__('Payee')" />
                    </flux:radio.group>
                </div>
                <div class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                    @forelse ($result[$groupBy === 'payee' ? 'by_payee' : 'by_category'] as $row)
                        <div class="flex justify-between"><span>{{ $row['name'] }}{{ isset($row['count']) ? ' ('.$row['count'].')' : '' }}</span><span class="font-medium tabular-nums">{{ Money::format($row['total']) }}</span></div>
                    @empty
                        <flux:text class="text-sm">{{ __('Nothing paid out in these dates.') }}</flux:text>
                    @endforelse
                </div>
            </flux:card>
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Date') }}</flux:table.column>
                <flux:table.column>{{ __('Voucher') }}</flux:table.column>
                <flux:table.column>{{ __('Paid to') }}</flux:table.column>
                <flux:table.column>{{ __('For') }}</flux:table.column>
                <flux:table.column>{{ __('Paid by') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Amount') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($result['vouchers'] as $pv)
                    <flux:table.row :key="'ex'.$pv->id">
                        <flux:table.cell>{{ $pv->voucher_date->format('j M') }}</flux:table.cell>
                        <flux:table.cell><flux:link :href="route('expenses.voucher', $pv)" wire:navigate class="font-mono">{{ $pv->voucher_no }}</flux:link></flux:table.cell>
                        <flux:table.cell>{{ $pv->payee_name }}</flux:table.cell>
                        <flux:table.cell class="text-sm">
                            {{ $pv->category->fullName() }}
                            <div class="text-xs text-zinc-500">{{ $pv->description }}</div>
                        </flux:table.cell>
                        <flux:table.cell class="text-sm">{{ $pv->method->label() }}{{ $pv->reference ? ' · '.$pv->reference : '' }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-medium">{{ Money::format($pv->amount) }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="6" class="text-center text-zinc-500">{{ __('Nothing paid out in these dates.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    @endif
</div>
