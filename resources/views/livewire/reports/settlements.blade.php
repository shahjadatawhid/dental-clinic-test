<?php

use App\Models\Doctor;
use App\Services\SettlementReport;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Settlement summary (M13-08): what each doctor earned and how much of it is paid, by the
   statements whose period ends in the dates chosen. */
new #[Title('Settlement summary')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $doctor = '';

    public function mount(): void
    {
        Gate::authorize('settlements.view');
        $this->from = $this->valid($this->from) ?? today()->startOfYear()->toDateString();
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
            $from->diffInDays($to) > SettlementReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'r' => $problem ? null : app(SettlementReport::class)->between($from, $to, ctype_digit($this->doctor) ? (int) $this->doctor : null),
            'doctors' => Doctor::query()->with('staff:id,full_name')->get()->sortBy(fn (Doctor $d) => $d->name),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Settlement summary') }}</flux:heading>
        <flux:subheading>{{ __('What each doctor earned from their statements, and how much is paid. Void statements are left out.') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input type="date" wire:model.live="from" :label="__('Periods ending from')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
        <flux:select wire:model.live="doctor" :label="__('Doctor')">
            <flux:select.option value="">{{ __('All doctors') }}</flux:select.option>
            @foreach ($doctors as $d)
                <flux:select.option :value="$d->id">{{ $d->name }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-3 sm:grid-cols-4">
            @foreach (['payable' => 'Payable', 'paid' => 'Paid', 'unpaid' => 'Approved, not paid yet', 'draft' => 'Still in draft'] as $k => $label)
                <flux:card>
                    <div class="text-sm text-zinc-500">{{ __($label) }}</div>
                    <div @class(['text-xl font-semibold', 'text-amber-600' => $k === 'unpaid' && $r['totals'][$k] !== '0.00'])>{{ Money::format($r['totals'][$k]) }}</div>
                </flux:card>
            @endforeach
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Statements') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Income') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Share') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Own costs') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Adjustments') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Payable') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Paid') }}</flux:table.column>
                <flux:table.column align="end">{{ __('Unpaid') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($r['doctors'] as $row)
                    <flux:table.row :key="'d'.$row['doctor']->id">
                        <flux:table.cell variant="strong">
                            <flux:link :href="route('settlements.statements', ['doctor' => $row['doctor']->id])" wire:navigate>{{ $row['doctor']->name }}</flux:link>
                        </flux:table.cell>
                        <flux:table.cell align="end">{{ $row['statements'] }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($row['income']) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($row['share']) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($row['doctor_costs']) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($row['adjustments']) }}</flux:table.cell>
                        <flux:table.cell align="end" class="font-medium">{{ Money::format($row['payable']) }}</flux:table.cell>
                        <flux:table.cell align="end">{{ Money::format($row['paid']) }}</flux:table.cell>
                        <flux:table.cell align="end" @class(['text-amber-600' => $row['unpaid'] !== '0.00'])>
                            {{ Money::format($row['unpaid']) }}
                            @if ($row['draft'] !== '0.00')
                                <div class="text-xs text-zinc-500">{{ __(':amount in draft', ['amount' => Money::format($row['draft'])]) }}</div>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="9" class="text-center text-zinc-500">{{ __('No statements in these dates.') }}</flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
        <flux:text class="text-sm text-zinc-500">{{ __('The clinic kept :amount of these doctors\' income, before paying costs.', ['amount' => Money::format($r['totals']['clinic_part'])]) }}</flux:text>
    @endif
</div>
