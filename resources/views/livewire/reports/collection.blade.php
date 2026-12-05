<?php

use App\Enums\PaymentMethod;
use App\Models\User;
use App\Services\CollectionReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Money collected per day and per payment method, for a date range. */
new #[Title('Collection report')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public ?int $by = null;

    public function mount(): void
    {
        Gate::authorize('reports.daily');
        $this->from = $this->validDate($this->from) ?? today()->startOfMonth()->toDateString();
        $this->to = $this->validDate($this->to) ?? today()->toDateString();
    }

    private function validDate(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function with(CollectionReport $report): array
    {
        $from = Carbon::parse($this->validDate($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->validDate($this->to) ?? today()->toDateString());
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > CollectionReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'result' => $problem ? null : $report->between($from, $to, $this->by),
            'methods' => PaymentMethod::cases(),
            'staff' => User::query()->whereIn('id', \App\Models\Receipt::query()->distinct()->pluck('received_by'))->orderBy('name')->get(['id', 'name']),
            'canExport' => Gate::allows('reports.export'),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Collection report') }}</flux:heading>
            <flux:subheading>{{ __('Money received per day and payment method. Voided receipts are not counted.') }}</flux:subheading>
        </div>
        @if ($canExport && $result)
            <flux:button icon="arrow-down-tray" :href="route('reports.collection.export', ['from' => $from, 'to' => $to])">{{ __('Export to Excel') }}</flux:button>
        @endif
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input type="date" wire:model.live="from" :label="__('From')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
        <flux:select wire:model.live="by" :label="__('Received by')">
            <flux:select.option value="">{{ __('Everyone') }}</flux:select.option>
            @foreach ($staff as $u)
                <flux:select.option :value="$u->id">{{ $u->name }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-4 sm:grid-cols-3">
            <flux:card>
                <flux:text class="text-sm">{{ __('Total collected') }}</flux:text>
                <div class="mt-1 text-3xl font-semibold">{{ Money::format($result['grand_total']) }}</div>
                <flux:text class="text-sm">{{ trans_choice(':count receipt|:count receipts', $result['receipt_count'], ['count' => $result['receipt_count']]) }}</flux:text>
            </flux:card>
            <flux:card class="sm:col-span-2">
                <flux:text class="text-sm">{{ __('By method') }}</flux:text>
                <div class="mt-2 flex flex-wrap gap-x-6 gap-y-1">
                    @foreach ($methods as $m)
                        <span><span class="text-zinc-500">{{ $m->label() }}</span> <span class="font-medium">{{ Money::format($result['totals'][$m->value]) }}</span></span>
                    @endforeach
                </div>
            </flux:card>
        </div>

        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Day') }}</flux:table.column>
                    @foreach ($methods as $m)
                        <flux:table.column align="end">{{ $m->label() }}</flux:table.column>
                    @endforeach
                    <flux:table.column align="end">{{ __('Total') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Receipts') }}</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($result['days'] as $d)
                        <flux:table.row :key="$d['date']">
                            <flux:table.cell>{{ \Illuminate\Support\Carbon::parse($d['date'])->format('D j M Y') }}</flux:table.cell>
                            @foreach ($methods as $m)
                                <flux:table.cell align="end">{{ $d['by_method'][$m->value] === '0.00' ? '—' : Money::format($d['by_method'][$m->value]) }}</flux:table.cell>
                            @endforeach
                            <flux:table.cell align="end" class="font-medium">{{ Money::format($d['total']) }}</flux:table.cell>
                            <flux:table.cell align="end">{{ $d['receipts'] }}</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell :colspan="count($methods) + 3" class="text-center text-zinc-500">{{ __('No money was collected in this period.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    @endif
</div>
