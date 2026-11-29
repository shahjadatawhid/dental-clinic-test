<?php

use App\Enums\AppointmentStatus;
use App\Services\AppointmentsReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/* Appointments per doctor and status for a date range, with the no-show rate. */
new #[Title('Appointments report')] class extends Component {
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        Gate::authorize('reports.daily');
        $this->from = $this->valid($this->from) ?? today()->startOfMonth()->toDateString();
        $this->to = $this->valid($this->to) ?? today()->toDateString();
    }

    private function valid(string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }

    public function with(AppointmentsReport $report): array
    {
        $from = Carbon::parse($this->valid($this->from) ?? today()->toDateString());
        $to = Carbon::parse($this->valid($this->to) ?? today()->toDateString());
        $problem = match (true) {
            $to->lt($from) => __('The end date is before the start date.'),
            $from->diffInDays($to) > AppointmentsReport::MAX_DAYS => __('Choose at most a year.'),
            default => null,
        };

        return [
            'problem' => $problem,
            'result' => $problem ? null : $report->between($from, $to),
            'statuses' => AppointmentStatus::cases(),
        ];
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('Appointments report') }}</flux:heading>
        <flux:subheading>{{ __('Appointments per doctor and status. No-show rate = no-shows out of patients who were due (completed + no-show).') }}</flux:subheading>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <flux:input type="date" wire:model.live="from" :label="__('From')" />
        <flux:input type="date" wire:model.live="to" :label="__('To')" />
    </div>

    @if ($problem)
        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$problem" />
    @else
        <div class="grid gap-4 sm:grid-cols-3">
            <flux:card>
                <flux:text class="text-sm">{{ __('Appointments') }}</flux:text>
                <div class="mt-1 text-3xl font-semibold">{{ $result['total'] }}</div>
            </flux:card>
            <flux:card>
                <flux:text class="text-sm">{{ __('Completed') }}</flux:text>
                <div class="mt-1 text-3xl font-semibold text-green-700">{{ $result['totals']['completed'] }}</div>
            </flux:card>
            <flux:card>
                <flux:text class="text-sm">{{ __('No-show rate') }}</flux:text>
                <div class="mt-1 text-3xl font-semibold">{{ $result['no_show_rate'] === null ? '—' : $result['no_show_rate'].'%' }}</div>
            </flux:card>
        </div>

        <div class="overflow-x-auto">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Doctor') }}</flux:table.column>
                    @foreach ($statuses as $s)
                        <flux:table.column align="end">{{ $s->label() }}</flux:table.column>
                    @endforeach
                    <flux:table.column align="end">{{ __('Total') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('No-show rate') }}</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @forelse ($result['rows'] as $row)
                        <flux:table.row :key="$row['doctor']->id">
                            <flux:table.cell variant="strong">{{ $row['doctor']->staff->full_name }}</flux:table.cell>
                            @foreach ($statuses as $s)
                                <flux:table.cell align="end">{{ $row['counts'][$s->value] ?: '—' }}</flux:table.cell>
                            @endforeach
                            <flux:table.cell align="end" class="font-medium">{{ $row['total'] }}</flux:table.cell>
                            <flux:table.cell align="end">{{ $row['no_show_rate'] === null ? '—' : $row['no_show_rate'].'%' }}</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell :colspan="count($statuses) + 3" class="text-center text-zinc-500">{{ __('No appointments in this period.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    @endif
</div>
