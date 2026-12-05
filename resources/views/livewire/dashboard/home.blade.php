<?php

use App\Enums\AppointmentStatus;
use App\Enums\InvoiceStatus;
use App\Models\Appointment;
use App\Models\DailyClosing;
use App\Models\Doctor;
use App\Models\Invoice;
use App\Models\Visit;
use App\Services\DaySummary;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * The home page. Each block appears only for people who may see what it shows:
 * the front desk sees today's appointments and queue, doctors their own day, billing staff
 * what is waiting to be billed and today's collection, and so on.
 */
new #[Title('Dashboard')] class extends Component {
    public function with(DaySummary $days): array
    {
        $today = today();
        $data = ['greeting' => $this->greeting()];

        if (Gate::allows('appointments.view')) {
            $appts = Appointment::onDate($today)->get(['id', 'status', 'starts_at']);
            $data['frontDesk'] = [
                'expected' => $appts->whereIn('status', [AppointmentStatus::Requested, AppointmentStatus::Confirmed])->count(),
                'late' => $appts->whereIn('status', [AppointmentStatus::Requested, AppointmentStatus::Confirmed])->filter(fn ($a) => $a->starts_at->isPast())->count(),
                'waiting' => $appts->where('status', AppointmentStatus::Arrived)->count(),
                'withDoctor' => $appts->where('status', AppointmentStatus::InTreatment)->count(),
                'done' => $appts->where('status', AppointmentStatus::Completed)->count(),
                'noShow' => $appts->where('status', AppointmentStatus::NoShow)->count(),
            ];
        }

        if (Gate::allows('appointments.view_own') && ($doctor = Doctor::whereHas('staff', fn ($q) => $q->where('user_id', auth()->id()))->first())) {
            $mine = Appointment::with('patient:id,full_name,gender,date_of_birth,age_years,age_recorded_on,registered_on')
                ->where('doctor_id', $doctor->id)->onDate($today)->orderBy('queue_no')->orderBy('starts_at')->get();
            $data['doctor'] = [
                'current' => $mine->firstWhere('status', AppointmentStatus::InTreatment),
                'waiting' => $mine->where('status', AppointmentStatus::Arrived)->values(),
                'later' => $mine->whereIn('status', [AppointmentStatus::Requested, AppointmentStatus::Confirmed])->count(),
                'seen' => $mine->where('status', AppointmentStatus::Completed)->count(),
            ];
        }

        if (Gate::allows('invoices.view')) {
            $ready = Visit::readyForBilling()->withSum('doneTreatments as total', 'price')->get(['id']);
            $owed = Invoice::whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::PartiallyPaid->value])->pluck('balance');
            $data['billing'] = [
                'readyCount' => $ready->count(),
                'readyAmount' => Money::add('0.00', ...$ready->pluck('total')->map(fn ($t) => (string) ($t ?? '0'))->all()),
                'dueTotal' => Money::add('0.00', ...$owed->map(fn ($b) => (string) $b)->all()),
                'dueBills' => $owed->count(),
            ];
        }

        if (Gate::allows('payments.view')) {
            $data['collection'] = $days->for($today);
        }

        if (Gate::allows('closing.view')) {
            $yesterday = $today->copy()->subDay();
            $data['closing'] = [
                'todayClosed' => DailyClosing::isDayClosed($today),
                // Yesterday had money but was never closed: a gentle reminder.
                'yesterdayOpen' => ! DailyClosing::isDayClosed($yesterday) && $days->for($yesterday)['receipt_count'] > 0,
            ];
        }

        if (Gate::allows('lab.view')) {
            $data['lab'] = [
                'overdue' => \App\Models\LabOrder::query()->overdue()->count(),
                'dueToday' => \App\Models\LabOrder::query()->where('status', \App\Enums\LabOrderStatus::Sent->value)->whereDate('due_on', $today->toDateString())->count(),
                'toFit' => \App\Models\LabOrder::query()->where('status', \App\Enums\LabOrderStatus::Received->value)->count(),
            ];
        }

        if (Gate::allows('inventory.view')) {
            $stock = app(\App\Services\StockAlerts::class)->counts($today);
            if (array_sum($stock) > 0) {
                $data['stock'] = $stock;
            }
        }

        return $data;
    }

    private function greeting(): string
    {
        $hour = now()->hour;
        $part = $hour < 12 ? __('Good morning') : ($hour < 17 ? __('Good afternoon') : __('Good evening'));

        return $part.', '.auth()->user()->name;
    }
}; ?>

<div class="flex flex-col gap-6 p-6">
    <div>
        <flux:heading size="xl" level="1">{{ $greeting }}</flux:heading>
        <flux:subheading>{{ now()->translatedFormat('l, j F Y') }} · {{ setting('clinic.name') }}</flux:subheading>
    </div>

    @isset($stock)
        @if ($stock['expired'] > 0 || $stock['expiring'] > 0 || $stock['low'] > 0)
            <flux:callout :variant="$stock['expired'] > 0 ? 'danger' : 'warning'" icon="archive-box" :heading="__('Stock needs attention')">
                <flux:callout.text>
                    {{ collect([
                        $stock['expired'] > 0 ? trans_choice(':count batch expired|:count batches expired', $stock['expired'], ['count' => $stock['expired']]) : null,
                        $stock['expiring'] > 0 ? trans_choice(':count batch expiring soon|:count batches expiring soon', $stock['expiring'], ['count' => $stock['expiring']]) : null,
                        $stock['low'] > 0 ? trans_choice(':count item running low|:count items running low', $stock['low'], ['count' => $stock['low']]) : null,
                    ])->filter()->implode(' · ') }}
                </flux:callout.text>
                <x-slot name="actions">
                    <flux:button size="sm" :href="route('inventory.alerts')" wire:navigate>{{ __('See stock alerts') }}</flux:button>
                </x-slot>
            </flux:callout>
        @endif
    @endisset

    @isset($lab)
        @if ($lab['overdue'] > 0)
            <flux:callout variant="danger" icon="truck" :heading="trans_choice(':count lab order is overdue — not back from the lab by its due date.|:count lab orders are overdue — not back from the lab by their due date.', $lab['overdue'], ['count' => $lab['overdue']])">
                <x-slot name="actions">
                    <flux:button size="sm" :href="route('lab.orders', ['status' => 'overdue'])" wire:navigate>{{ __('See overdue orders') }}</flux:button>
                </x-slot>
            </flux:callout>
        @endif
        @if ($lab['dueToday'] > 0 || $lab['toFit'] > 0)
            <flux:text class="text-sm">
                <flux:link :href="route('lab.orders')" wire:navigate>{{ __('Lab') }}</flux:link>:
                {{ trans_choice(':count due back today|:count due back today', $lab['dueToday'], ['count' => $lab['dueToday']]) }}
                · {{ trans_choice(':count back from the lab, waiting to be fitted|:count back from the lab, waiting to be fitted', $lab['toFit'], ['count' => $lab['toFit']]) }}
            </flux:text>
        @endif
    @endisset

    @isset($closing)
        @if ($closing['yesterdayOpen'])
            <flux:callout variant="warning" icon="exclamation-triangle" :heading="__('Yesterday’s money has not been counted and closed yet.')">
                <x-slot name="actions">
                    <flux:button size="sm" :href="route('closing.index', ['date' => today()->subDay()->toDateString()])" wire:navigate>{{ __('Close yesterday') }}</flux:button>
                </x-slot>
            </flux:callout>
        @endif
    @endisset

    @isset($doctor)
        <section class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Your patients today') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-3">
                <flux:card>
                    <flux:text class="text-sm">{{ __('With you now') }}</flux:text>
                    <div class="mt-1 text-lg font-semibold">{{ $doctor['current']?->patient?->summary() ?? __('Nobody') }}</div>
                </flux:card>
                <flux:card>
                    <flux:text class="text-sm">{{ __('Waiting') }}</flux:text>
                    <div class="mt-1 text-3xl font-semibold">{{ $doctor['waiting']->count() }}</div>
                    @if ($doctor['waiting']->isNotEmpty())
                        <flux:text class="text-sm">{{ __('Next: :name', ['name' => $doctor['waiting']->first()->patient?->summary()]) }}</flux:text>
                    @endif
                </flux:card>
                <flux:card>
                    <flux:text class="text-sm">{{ __('Later today / seen') }}</flux:text>
                    <div class="mt-1 text-3xl font-semibold">{{ $doctor['later'] }} / {{ $doctor['seen'] }}</div>
                </flux:card>
            </div>
            <flux:button variant="primary" icon="queue-list" class="self-start" :href="route('appointments.my-queue')" wire:navigate>{{ __('Open my queue') }}</flux:button>
        </section>
    @endisset

    @isset($frontDesk)
        <section class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Today at the front desk') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-3 lg:grid-cols-6">
                @foreach ([
                    ['Expected', $frontDesk['expected'], null],
                    ['Late', $frontDesk['late'], $frontDesk['late'] > 0 ? 'text-amber-600' : null],
                    ['Waiting', $frontDesk['waiting'], null],
                    ['With a doctor', $frontDesk['withDoctor'], null],
                    ['Done', $frontDesk['done'], 'text-green-700'],
                    ['No-show', $frontDesk['noShow'], $frontDesk['noShow'] > 0 ? 'text-red-600' : null],
                ] as [$label, $count, $class])
                    <flux:card class="p-4">
                        <flux:text class="text-sm">{{ __($label) }}</flux:text>
                        <div @class(['mt-1 text-3xl font-semibold', $class])>{{ $count }}</div>
                    </flux:card>
                @endforeach
            </div>
            <div class="flex gap-2">
                <flux:button variant="primary" icon="queue-list" :href="route('appointments.queue')" wire:navigate>{{ __('Today\'s queue') }}</flux:button>
                <flux:button icon="calendar" :href="route('appointments.calendar')" wire:navigate>{{ __('Appointments') }}</flux:button>
            </div>
        </section>
    @endisset

    @if (isset($billing) || isset($collection))
        <section class="flex flex-col gap-3">
            <flux:heading size="lg">{{ __('Money') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-3">
                @isset($collection)
                    <flux:card>
                        <flux:text class="text-sm">{{ __('Collected today') }}</flux:text>
                        <div class="mt-1 text-3xl font-semibold">{{ Money::format(Money::add(...array_values($collection['received']))) }}</div>
                        <flux:text class="text-sm">
                            {{ collect($collection['received'])->filter(fn ($a) => $a !== '0.00')->map(fn ($a, $m) => \App\Enums\PaymentMethod::from($m)->label().' '.Money::format($a))->implode(' · ') ?: __('Nothing yet') }}
                        </flux:text>
                    </flux:card>
                @endisset
                @isset($billing)
                    <flux:card>
                        <flux:text class="text-sm">{{ __('Ready for billing') }}</flux:text>
                        <div class="mt-1 text-3xl font-semibold">{{ $billing['readyCount'] }}</div>
                        <flux:text class="text-sm">{{ Money::format($billing['readyAmount']) }}</flux:text>
                    </flux:card>
                    <flux:card>
                        <flux:text class="text-sm">{{ __('Still owed by patients') }}</flux:text>
                        <div class="mt-1 text-3xl font-semibold">{{ Money::format($billing['dueTotal']) }}</div>
                        <flux:text class="text-sm">{{ trans_choice(':count unpaid bill|:count unpaid bills', $billing['dueBills'], ['count' => $billing['dueBills']]) }}</flux:text>
                    </flux:card>
                @endisset
            </div>
            <div class="flex gap-2">
                @isset($billing)
                    <flux:button icon="banknotes" :href="route('billing.invoices')" wire:navigate>{{ __('Bills') }}</flux:button>
                @endisset
                @isset($closing)
                    <flux:button icon="lock-closed" :href="route('closing.index')" wire:navigate>
                        {{ $closing['todayClosed'] ? __('Today is closed') : __('Daily closing') }}
                    </flux:button>
                @endisset
            </div>
        </section>
    @endif

    @if (! isset($doctor) && ! isset($frontDesk) && ! isset($billing) && ! isset($collection) && ! isset($lab) && ! isset($stock))
        <flux:callout icon="information-circle" :heading="__('Use the menu on the left to get to your work.')" />
    @endif
</div>
