<?php

use App\Models\Patient;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

/* The patient's Lab tab (M11-06): every piece of lab work for them, newest first. */
new class extends Component {
    public Patient $patient;

    public ?string $flash = null;

    public function mount(Patient $patient): void
    {
        Gate::authorize('lab.view');
        $this->patient = $patient;
    }

    #[On('lab-order-saved')]
    public function saved(string $orderNo): void
    {
        $this->flash = __('Lab order :no saved.', ['no' => $orderNo]);
    }

    public function with(): array
    {
        return [
            'orders' => $this->patient->labOrders()
                ->with(['lab:id,name', 'doctor.staff:id,full_name', 'remakeOf:id,order_no', 'remake:id,remake_of_id,order_no'])
                ->latest('id')->get(),
            'canCreate' => Gate::allows('lab.create') && $this->patient->merged_into_id === null,
            'canCost' => Gate::allows('lab.view_cost'),
        ];
    }
}; ?>

<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="lg">{{ __('Lab work') }}</flux:heading>
        <div class="flex gap-2">
            <flux:button size="sm" variant="ghost" :href="route('lab.orders')" wire:navigate>{{ __('All lab orders') }}</flux:button>
            @if ($canCreate)
                <flux:button size="sm" icon="truck" x-on:click="$wire.dispatch('open-lab-order', { patientId: {{ $patient->id }} })">{{ __('Send to lab') }}</flux:button>
            @endif
        </div>
    </div>

    @if ($flash)
        <flux:callout variant="success" icon="check-circle" :heading="$flash" />
    @endif

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Order') }}</flux:table.column>
            <flux:table.column>{{ __('Work') }}</flux:table.column>
            <flux:table.column>{{ __('Lab') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column>{{ __('Dates') }}</flux:table.column>
            @if ($canCost)
                <flux:table.column align="end">{{ __('Lab charge') }}</flux:table.column>
            @endif
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($orders as $o)
                <flux:table.row :key="'plo'.$o->id">
                    <flux:table.cell>
                        <span class="font-mono">{{ $o->order_no }}</span>
                        <div class="text-xs text-zinc-500">{{ $o->doctor->staff->full_name ?? '' }}</div>
                    </flux:table.cell>
                    <flux:table.cell>
                        {{ $o->work_type->label() }}{{ $o->tooth_numbers ? ' · '.$o->tooth_numbers : '' }}{{ $o->shade ? ' · '.$o->shade : '' }}
                        @if ($o->remakeOf)
                            <div class="text-xs text-zinc-500">{{ __('remake of :no (:reason)', ['no' => $o->remakeOf->order_no, 'reason' => $o->remake_reason]) }}</div>
                        @endif
                        @if ($o->remake)
                            <div class="text-xs text-zinc-500">{{ __('remade as :no', ['no' => $o->remake->order_no]) }}</div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>{{ $o->lab->name }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge size="sm" :color="$o->status->color()">{{ $o->status->label() }}</flux:badge>
                        @if ($o->isOverdue())
                            <flux:badge size="sm" color="red">{{ __('Overdue') }}</flux:badge>
                        @endif
                        @if ($o->cancel_reason)
                            <div class="text-xs text-zinc-500">{{ $o->cancel_reason }}</div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell class="text-xs text-zinc-500">
                        {{ $o->sent_on ? __('sent :d', ['d' => $o->sent_on->format('j M Y')]) : __('not sent') }}
                        {{ $o->due_on ? '· '.__('due :d', ['d' => $o->due_on->format('j M')]) : '' }}
                        {{ $o->received_on ? '· '.__('back :d', ['d' => $o->received_on->format('j M')]) : '' }}
                        {{ $o->fitted_on ? '· '.__('fitted :d', ['d' => $o->fitted_on->format('j M')]) : '' }}
                    </flux:table.cell>
                    @if ($canCost)
                        <flux:table.cell align="end">{{ $o->cost !== null ? Money::format($o->cost).' · '.$o->payment_status : '—' }}</flux:table.cell>
                    @endif
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell :colspan="$canCost ? 6 : 5" class="text-center text-zinc-500">{{ __('No lab work for this patient.') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    @if ($canCreate)
        <livewire:lab.order-form />
    @endif
</div>
